<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderStatusEnum;
use App\Enums\OrderTypeEnum;
use App\Enums\SubscriptionStatusEnum;
use App\Models\Address;
use App\Models\CustomerPaymentMethod;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\Subscription;
use App\Models\SubscriptionItem;
use App\Models\User;
use App\Services\Subscriptions\SubscriptionEngineService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StripePaymentAndSubscriptionEngineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_confirming_subscription_card_payment_commits_stock_and_creates_active_subscription(): void
    {
        $user = User::factory()->create(['email' => 'stripe-sub@example.com']);
        $user->assignRole('customer');
        $token = $user->createToken('test')->plainTextToken;

        $coffeeVariant = ProductVariant::with('recipes.inventoryItem')
            ->where('sku', 'ALT-CHIA-250G-WHL')
            ->firstOrFail();

        $recipe = $coffeeVariant->recipes->first();
        $initialStockOnHand = $recipe ? (float) $recipe->inventoryItem->stock_on_hand : null;

        $this->withToken($token)
            ->postJson('/api/v1/cart/items', [
                'product_variant_id' => $coffeeVariant->id,
                'quantity' => 1,
                'is_subscription' => true,
                'subscription_interval_days' => 14,
            ])
            ->assertCreated();

        $placeRes = $this->withToken($token)
            ->postJson('/api/v1/checkout/place-order', $this->checkoutCardPayload())
            ->assertStatus(201);

        $trackingToken = (string) $placeRes->json('public_tracking_token');
        $intentId = (string) $placeRes->json('payment.intent_id');

        $confirmRes = $this->withToken($token)
            ->postJson('/api/v1/checkout/confirm-card-payment', [
                'public_tracking_token' => $trackingToken,
                'payment_intent_id' => $intentId,
                'card_brand' => 'mastercard',
                'card_last_four' => '8888',
                'exp_month' => 11,
                'exp_year' => (int) now()->year + 3,
            ])
            ->assertOk()
            ->assertJsonPath('subscription_activated', true)
            ->assertJsonPath('order.status', OrderStatusEnum::PaymentConfirmed->value);

        $subscriptionId = (int) $confirmRes->json('subscription_id');
        $this->assertGreaterThan(0, $subscriptionId);

        /** @var Subscription $subscription */
        $subscription = Subscription::with(['items', 'paymentMethod', 'preferredShippingAddress'])->findOrFail($subscriptionId);
        $this->assertEquals(SubscriptionStatusEnum::Active, $subscription->status);
        $this->assertEquals(14, $subscription->interval_days);
        $this->assertEquals(1, $subscription->completed_cycles_count);
        $this->assertEquals(1, $subscription->discount_starts_at_cycle);
        $this->assertEquals('mastercard', $subscription->paymentMethod->card_brand);
        $this->assertEquals('8888', $subscription->paymentMethod->card_last_four);
        $this->assertCount(1, $subscription->items);

        if ($recipe) {
            $freshItem = $recipe->inventoryItem->fresh();
            $this->assertEquals(
                $initialStockOnHand - (float) $recipe->quantity_required,
                (float) $freshItem->stock_on_hand
            );
            $this->assertEquals(0.0, (float) $freshItem->stock_reserved);
        }
    }

    public function test_amazon_rule_charges_regular_price_on_cycle_1_and_applies_discount_on_cycle_2_renewal(): void
    {
        $user = User::factory()->create(['email' => 'amazon-engine@example.com']);
        $user->assignRole('customer');
        $token = $user->createToken('test')->plainTextToken;

        $address = $this->createAddressForUser($user);
        $card = $this->createCardForUser($user, 'pm_sim_valid_card');
        $coffeeVariant = ProductVariant::where('sku', 'ALT-CHIA-250G-WHL')->firstOrFail();
        $basePrice = (float) $coffeeVariant->base_price_mxn;

        // Cancelación previa con 0 entregas completadas
        Subscription::create([
            'user_id' => $user->id,
            'status' => SubscriptionStatusEnum::Cancelled,
            'interval_days' => 30,
            'next_billing_date' => now()->addDays(30)->toDateString(),
            'preferred_shipping_address_id' => $address->id,
            'payment_gateway' => 'stripe',
            'customer_payment_method_id' => $card->id,
            'completed_cycles_count' => 0,
            'discount_starts_at_cycle' => 1,
            'cancelled_at' => now()->subDays(2),
        ]);

        // Nueva compra por suscripción -> 1.ª entrega sin descuento
        $this->withToken($token)
            ->postJson('/api/v1/cart/items', [
                'product_variant_id' => $coffeeVariant->id,
                'quantity' => 1,
                'is_subscription' => true,
                'subscription_interval_days' => 30,
            ])
            ->assertCreated();

        $placeRes = $this->withToken($token)
            ->postJson('/api/v1/checkout/place-order', $this->checkoutCardPayload())
            ->assertStatus(201);

        $this->assertEquals($basePrice, (float) $placeRes->json('order.financials.subtotal_mxn'));

        $confirmRes = $this->withToken($token)
            ->postJson('/api/v1/checkout/confirm-card-payment', [
                'public_tracking_token' => $placeRes->json('public_tracking_token'),
                'payment_intent_id' => $placeRes->json('payment.intent_id'),
                'saved_payment_method_id' => $card->id,
            ])
            ->assertOk();

        $subId = (int) $confirmRes->json('subscription_id');
        /** @var Subscription $subscription */
        $subscription = Subscription::findOrFail($subId);
        $this->assertEquals(1, $subscription->completed_cycles_count);
        $this->assertEquals(2, $subscription->discount_starts_at_cycle);

        // Vencer fecha de cobro y correr motor recurrente para ciclo #2
        $subscription->update(['next_billing_date' => now()->toDateString()]);

        $summary = app(SubscriptionEngineService::class)->processDueSubscriptions();

        $this->assertEquals(1, $summary['processed']);
        $this->assertEquals(1, $summary['succeeded']);
        $this->assertTrue($summary['results'][0]['discount_applied']);

        $renewalOrder = Order::findOrFail($summary['results'][0]['order_id']);
        $this->assertEquals(OrderTypeEnum::SubscriptionRecurring, $renewalOrder->order_type);
        $this->assertEquals(OrderStatusEnum::PaymentConfirmed, $renewalOrder->status);
        $this->assertEquals(round($basePrice * 0.90, 2), (float) $renewalOrder->subtotal_mxn);

        $freshSub = $subscription->fresh();
        $this->assertEquals(2, $freshSub->completed_cycles_count);
        $this->assertEquals(now()->addDays(30)->toDateString(), $freshSub->next_billing_date->toDateString());
    }

    public function test_recurring_payment_failures_release_stock_and_mark_past_due_after_three_attempts(): void
    {
        $user = User::factory()->create(['email' => 'past-due@example.com']);
        $user->assignRole('customer');

        $address = $this->createAddressForUser($user);
        $failingCard = $this->createCardForUser($user, 'pm_fail_declined');
        $coffeeVariant = ProductVariant::with('recipes.inventoryItem')
            ->where('sku', 'ALT-CHIA-250G-WHL')
            ->firstOrFail();

        $recipe = $coffeeVariant->recipes->first();
        $initialStockOnHand = $recipe ? (float) $recipe->inventoryItem->stock_on_hand : null;

        $subscription = Subscription::create([
            'user_id' => $user->id,
            'status' => SubscriptionStatusEnum::Active,
            'interval_days' => 14,
            'next_billing_date' => now()->toDateString(),
            'preferred_shipping_address_id' => $address->id,
            'payment_gateway' => 'stripe',
            'customer_payment_method_id' => $failingCard->id,
            'failed_attempts_count' => 0,
            'completed_cycles_count' => 1,
            'discount_starts_at_cycle' => 1,
        ]);

        SubscriptionItem::create([
            'subscription_id' => $subscription->id,
            'product_variant_id' => $coffeeVariant->id,
            'quantity' => 1,
            'unit_price_locked_mxn' => $coffeeVariant->base_price_mxn,
            'discount_percent' => 10.00,
        ]);

        /** @var SubscriptionEngineService $engine */
        $engine = app(SubscriptionEngineService::class);

        $attempt1 = $engine->renewSubscription($subscription->fresh());
        $this->assertEquals('failed', $attempt1['status']);
        $this->assertEquals(1, $attempt1['attempts']);
        $this->assertEquals(SubscriptionStatusEnum::Active->value, $attempt1['subscription_status']);

        $attempt2 = $engine->renewSubscription($subscription->fresh());
        $this->assertEquals('failed', $attempt2['status']);
        $this->assertEquals(2, $attempt2['attempts']);
        $this->assertEquals(SubscriptionStatusEnum::Active->value, $attempt2['subscription_status']);

        $attempt3 = $engine->renewSubscription($subscription->fresh());
        $this->assertEquals('failed', $attempt3['status']);
        $this->assertEquals(3, $attempt3['attempts']);
        $this->assertEquals(SubscriptionStatusEnum::PastDue->value, $attempt3['subscription_status']);

        $this->assertEquals(
            3,
            Order::where('subscription_id', $subscription->id)
                ->where('status', OrderStatusEnum::Cancelled)
                ->count()
        );

        if ($recipe) {
            $freshItem = $recipe->inventoryItem->fresh();
            $this->assertEquals($initialStockOnHand, (float) $freshItem->stock_on_hand);
            $this->assertEquals(0.0, (float) $freshItem->stock_reserved);
        }
    }

    public function test_confirm_endpoint_and_webhook_are_idempotent_without_duplicate_subscription(): void
    {
        $user = User::factory()->create(['email' => 'idempotent-sub@example.com']);
        $user->assignRole('customer');
        $token = $user->createToken('test')->plainTextToken;

        $coffeeVariant = ProductVariant::with('recipes.inventoryItem')
            ->where('sku', 'ALT-CHIA-250G-WHL')
            ->firstOrFail();

        $recipe = $coffeeVariant->recipes->first();
        $initialStockOnHand = $recipe ? (float) $recipe->inventoryItem->stock_on_hand : null;

        $this->withToken($token)
            ->postJson('/api/v1/cart/items', [
                'product_variant_id' => $coffeeVariant->id,
                'quantity' => 1,
                'is_subscription' => true,
                'subscription_interval_days' => 21,
            ])
            ->assertCreated();

        $placeRes = $this->withToken($token)
            ->postJson('/api/v1/checkout/place-order', $this->checkoutCardPayload())
            ->assertStatus(201);

        $trackingToken = (string) $placeRes->json('public_tracking_token');
        $intentId = (string) $placeRes->json('payment.intent_id');

        $this->withToken($token)
            ->postJson('/api/v1/checkout/confirm-card-payment', [
                'public_tracking_token' => $trackingToken,
                'payment_intent_id' => $intentId,
            ])
            ->assertOk();

        // Webhook posterior para el mismo payment_intent_id no debe duplicar ni descontar doble stock
        $this->postJson('/api/v1/webhooks/stripe', [
            'id' => 'evt_sub_idempotent_1',
            'type' => 'payment_intent.succeeded',
            'data' => [
                'object' => [
                    'id' => $intentId,
                    'latest_charge' => 'ch_test_idempotent_1',
                    'status' => 'succeeded',
                ],
            ],
        ])->assertOk();

        $this->assertEquals(1, Subscription::where('user_id', $user->id)->count());

        if ($recipe) {
            $freshItem = $recipe->inventoryItem->fresh();
            $this->assertEquals(
                $initialStockOnHand - (float) $recipe->quantity_required,
                (float) $freshItem->stock_on_hand
            );
        }
    }

    public function test_cash_voucher_oxxo_is_rejected_for_regular_checkout(): void
    {
        $guestToken = 'guest-no-oxxo-token';
        $coffeeVariant = ProductVariant::where('sku', 'ALT-CHIA-250G-WHL')->firstOrFail();

        $this->withHeader('X-Guest-Cart-Token', $guestToken)
            ->postJson('/api/v1/cart/items', [
                'product_variant_id' => $coffeeVariant->id,
                'quantity' => 1,
            ])
            ->assertCreated();

        $payload = array_merge($this->checkoutCardPayload(), [
            'payment_method_type' => 'cash_voucher',
            'guest_name' => 'Invitado Sin OXXO',
            'guest_email' => 'sinoxxo@example.com',
            'guest_phone' => '9611234567',
        ]);

        $this->withHeader('X-Guest-Cart-Token', $guestToken)
            ->postJson('/api/v1/checkout/place-order', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payment_method_type']);
    }

    public function test_spei_order_handles_partial_funding_and_confirms_on_succeeded_webhook(): void
    {
        $guestToken = 'guest-spei-partial-token';
        $coffeeVariant = ProductVariant::with('recipes.inventoryItem')
            ->where('sku', 'ALT-CHIA-250G-WHL')
            ->firstOrFail();

        $recipe = $coffeeVariant->recipes->first();
        $initialStockOnHand = $recipe ? (float) $recipe->inventoryItem->stock_on_hand : null;

        $this->withHeader('X-Guest-Cart-Token', $guestToken)
            ->postJson('/api/v1/cart/items', [
                'product_variant_id' => $coffeeVariant->id,
                'quantity' => 1,
            ])
            ->assertCreated();

        $payload = array_merge($this->checkoutCardPayload(), [
            'payment_method_type' => 'spei_transfer',
            'guest_name' => 'Cliente SPEI',
            'guest_email' => 'spei@example.com',
            'guest_phone' => '9611234567',
        ]);

        $placeRes = $this->withHeader('X-Guest-Cart-Token', $guestToken)
            ->postJson('/api/v1/checkout/place-order', $payload)
            ->assertStatus(201);

        $orderId = (int) $placeRes->json('order.id');
        $intentId = (string) $placeRes->json('payment.intent_id');
        $this->assertNotEmpty($placeRes->json('payment.spei_clabe'));

        // 1. Depósito parcial SPEI -> mantiene pending_payment y registra nota visible
        $this->postJson('/api/v1/webhooks/stripe', [
            'id' => 'evt_spei_partial_1',
            'type' => 'payment_intent.partially_funded',
            'data' => [
                'object' => [
                    'id' => $intentId,
                    'amount_received' => 10000,
                ],
            ],
        ])->assertOk();

        $orderAfterPartial = Order::with('statusHistories')->findOrFail($orderId);
        $this->assertEquals(OrderStatusEnum::PendingPayment, $orderAfterPartial->status);
        $this->assertTrue(
            $orderAfterPartial->statusHistories->contains(
                fn ($h) => str_contains((string) $h->comment, 'Depósito parcial recibido vía SPEI')
            )
        );

        // 2. Depósito completo confirmado vía webhook -> payment_confirmed y descuento FEFO
        $this->postJson('/api/v1/webhooks/stripe', [
            'id' => 'evt_spei_succeeded_1',
            'type' => 'payment_intent.succeeded',
            'data' => [
                'object' => [
                    'id' => $intentId,
                    'latest_charge' => 'ch_spei_full_1',
                    'status' => 'succeeded',
                ],
            ],
        ])->assertOk();

        $orderConfirmed = Order::findOrFail($orderId);
        $this->assertEquals(OrderStatusEnum::PaymentConfirmed, $orderConfirmed->status);
        $this->assertNotNull($orderConfirmed->paid_at);

        if ($recipe) {
            $freshItem = $recipe->inventoryItem->fresh();
            $this->assertEquals(
                $initialStockOnHand - (float) $recipe->quantity_required,
                (float) $freshItem->stock_on_hand
            );
            $this->assertEquals(0.0, (float) $freshItem->stock_reserved);
        }
    }

    public function test_canceled_payment_intent_webhook_releases_stock_and_cancels_order(): void
    {
        $guestToken = 'guest-spei-cancel-token';
        $coffeeVariant = ProductVariant::with('recipes.inventoryItem')
            ->where('sku', 'ALT-CHIA-250G-WHL')
            ->firstOrFail();

        $recipe = $coffeeVariant->recipes->first();
        $initialStockOnHand = $recipe ? (float) $recipe->inventoryItem->stock_on_hand : null;

        $this->withHeader('X-Guest-Cart-Token', $guestToken)
            ->postJson('/api/v1/cart/items', [
                'product_variant_id' => $coffeeVariant->id,
                'quantity' => 1,
            ])
            ->assertCreated();

        $payload = array_merge($this->checkoutCardPayload(), [
            'payment_method_type' => 'spei_transfer',
            'guest_name' => 'Cliente Cancelado',
            'guest_email' => 'cancelado@example.com',
            'guest_phone' => '9611234567',
        ]);

        $placeRes = $this->withHeader('X-Guest-Cart-Token', $guestToken)
            ->postJson('/api/v1/checkout/place-order', $payload)
            ->assertStatus(201);

        $orderId = (int) $placeRes->json('order.id');
        $intentId = (string) $placeRes->json('payment.intent_id');

        $this->postJson('/api/v1/webhooks/stripe', [
            'id' => 'evt_spei_canceled_1',
            'type' => 'payment_intent.canceled',
            'data' => [
                'object' => [
                    'id' => $intentId,
                    'status' => 'canceled',
                ],
            ],
        ])->assertOk();

        $order = Order::with('payments')->findOrFail($orderId);
        $this->assertEquals(OrderStatusEnum::Cancelled, $order->status);
        $this->assertNotNull($order->cancelled_at);
        $this->assertEquals('cancelled', $order->payments->first()->status->value);

        if ($recipe) {
            $freshItem = $recipe->inventoryItem->fresh();
            $this->assertEquals($initialStockOnHand, (float) $freshItem->stock_on_hand);
            $this->assertEquals(0.0, (float) $freshItem->stock_reserved);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function checkoutCardPayload(): array
    {
        return [
            'gateway' => 'stripe',
            'payment_method_type' => 'card',
            'shipping_address' => [
                'recipient_name' => 'Cliente Suscriptor',
                'recipient_phone' => '9611234567',
                'street' => 'Av. Central',
                'ext_number' => '100',
                'neighborhood' => 'Centro',
                'city' => 'Tuxtla Gutiérrez',
                'state_code' => 'CHIS',
                'state_name' => 'Chiapas',
                'postal_code' => '29000',
                'country_code' => 'MX',
            ],
        ];
    }

    private function createAddressForUser(User $user): Address
    {
        return Address::create([
            'user_id' => $user->id,
            'label' => 'Casa',
            'recipient_name' => $user->name,
            'recipient_phone' => '9611234567',
            'street' => 'Av. Central',
            'ext_number' => '100',
            'neighborhood' => 'Centro',
            'city' => 'Tuxtla Gutiérrez',
            'municipality' => 'Tuxtla Gutiérrez',
            'state_code' => 'CHIS',
            'state_name' => 'Chiapas',
            'postal_code' => '29000',
            'country_code' => 'MX',
            'is_default_shipping' => true,
        ]);
    }

    private function createCardForUser(User $user, string $gatewayPmId): CustomerPaymentMethod
    {
        return CustomerPaymentMethod::create([
            'user_id' => $user->id,
            'gateway' => 'stripe',
            'gateway_customer_id' => 'cus_sim_test',
            'gateway_payment_method_id' => $gatewayPmId,
            'card_brand' => 'visa',
            'card_last_four' => '4242',
            'exp_month' => 12,
            'exp_year' => (int) now()->year + 2,
            'is_default' => true,
        ]);
    }
}
