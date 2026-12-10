<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\SubscriptionStatusEnum;
use App\Models\Address;
use App\Models\CustomerPaymentMethod;
use App\Models\ProductVariant;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerSubscriptionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_authenticated_user_can_create_update_pause_resume_and_cancel_subscription(): void
    {
        $user = User::factory()->create(['email' => 'suscriptor@example.com']);
        $user->assignRole('customer');
        $token = $user->createToken('test')->plainTextToken;

        $address = $this->createAddressForUser($user);
        $card = $this->createCardForUser($user);
        $coffeeVariant = ProductVariant::where('sku', 'ALT-CHIA-250G-WHL')->firstOrFail();

        $createRes = $this->withToken($token)->postJson('/api/v1/account/subscriptions', [
            'interval_days' => 14,
            'preferred_shipping_address_id' => $address->id,
            'customer_payment_method_id' => $card->id,
            'items' => [
                [
                    'product_variant_id' => $coffeeVariant->id,
                    'quantity' => 2,
                ],
            ],
        ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('subscription.status', SubscriptionStatusEnum::Active->value)
            ->assertJsonPath('subscription.interval_days', 14)
            ->assertJsonPath('subscription.items.0.discount_percent', 10);

        $subId = $createRes->json('subscription.id');

        // Cambiar frecuencia a 30 días
        $this->withToken($token)
            ->patchJson("/api/v1/account/subscriptions/{$subId}", [
                'interval_days' => 30,
            ])
            ->assertStatus(200)
            ->assertJsonPath('subscription.interval_days', 30);

        // Pausar
        $this->withToken($token)
            ->postJson("/api/v1/account/subscriptions/{$subId}/pause")
            ->assertStatus(200)
            ->assertJsonPath('subscription.status', SubscriptionStatusEnum::Paused->value);

        // Reactivar
        $this->withToken($token)
            ->postJson("/api/v1/account/subscriptions/{$subId}/resume")
            ->assertStatus(200)
            ->assertJsonPath('subscription.status', SubscriptionStatusEnum::Active->value);

        // Cancelar con motivo
        $this->withToken($token)
            ->postJson("/api/v1/account/subscriptions/{$subId}/cancel", [
                'cancellation_reason' => 'Viaje temporal',
            ])
            ->assertStatus(200)
            ->assertJsonPath('subscription.status', SubscriptionStatusEnum::Cancelled->value)
            ->assertJsonPath('subscription.cancellation_reason', 'Viaje temporal');
    }

    public function test_rejects_non_subscribable_product_or_unowned_address_and_card(): void
    {
        $userA = User::factory()->create(['email' => 'suba@example.com']);
        $userA->assignRole('customer');
        $tokenA = $userA->createToken('test')->plainTextToken;

        $userB = User::factory()->create(['email' => 'subb@example.com']);
        $userB->assignRole('customer');

        $addressA = $this->createAddressForUser($userA);
        $cardA = $this->createCardForUser($userA);
        $addressB = $this->createAddressForUser($userB);
        $cardB = $this->createCardForUser($userB);

        $coffeeVariant = ProductVariant::where('sku', 'ALT-CHIA-250G-WHL')->firstOrFail();
        $accessoryVariant = ProductVariant::where('sku', 'ACC-V60-02-CER-WHT')->firstOrFail();

        // Accesorio no elegible para suscripción -> 422
        $this->withToken($tokenA)->postJson('/api/v1/account/subscriptions', [
            'interval_days' => 14,
            'preferred_shipping_address_id' => $addressA->id,
            'customer_payment_method_id' => $cardA->id,
            'items' => [
                ['product_variant_id' => $accessoryVariant->id, 'quantity' => 1],
            ],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['items']);

        // Dirección de otro usuario -> 422
        $this->withToken($tokenA)->postJson('/api/v1/account/subscriptions', [
            'interval_days' => 14,
            'preferred_shipping_address_id' => $addressB->id,
            'customer_payment_method_id' => $cardA->id,
            'items' => [
                ['product_variant_id' => $coffeeVariant->id, 'quantity' => 1],
            ],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['preferred_shipping_address_id']);

        // Tarjeta de otro usuario -> 422
        $this->withToken($tokenA)->postJson('/api/v1/account/subscriptions', [
            'interval_days' => 14,
            'preferred_shipping_address_id' => $addressA->id,
            'customer_payment_method_id' => $cardB->id,
            'items' => [
                ['product_variant_id' => $coffeeVariant->id, 'quantity' => 1],
            ],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['customer_payment_method_id']);
    }

    public function test_user_cannot_modify_another_users_subscription(): void
    {
        $userA = User::factory()->create(['email' => 'owner@example.com']);
        $userA->assignRole('customer');

        $userB = User::factory()->create(['email' => 'intruder@example.com']);
        $userB->assignRole('customer');
        $tokenB = $userB->createToken('test')->plainTextToken;

        $addressA = $this->createAddressForUser($userA);
        $cardA = $this->createCardForUser($userA);

        $sub = \App\Models\Subscription::create([
            'user_id' => $userA->id,
            'status' => SubscriptionStatusEnum::Active,
            'interval_days' => 14,
            'next_billing_date' => now()->addDays(14)->toDateString(),
            'preferred_shipping_address_id' => $addressA->id,
            'payment_gateway' => 'stripe',
            'customer_payment_method_id' => $cardA->id,
        ]);

        $this->withToken($tokenB)
            ->postJson("/api/v1/account/subscriptions/{$sub->id}/pause")
            ->assertStatus(404);
    }

    public function test_guest_cannot_add_subscription_to_cart_and_checkout_requires_card(): void
    {
        $coffeeVariant = ProductVariant::where('sku', 'ALT-CHIA-250G-WHL')->firstOrFail();

        // 1. Invitado intenta agregar suscripción al carrito -> bloqueado (422)
        $this->withHeader('X-Guest-Cart-Token', 'guest-sub-block-token')
            ->postJson('/api/v1/cart/items', [
                'product_variant_id' => $coffeeVariant->id,
                'quantity' => 1,
                'is_subscription' => true,
                'subscription_interval_days' => 30,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['subscription']);

        // 2. Usuario autenticado sí puede agregar suscripción al carrito
        $user = User::factory()->create(['email' => 'regla4@example.com']);
        $user->assignRole('customer');
        $token = $user->createToken('test')->plainTextToken;

        $this->withToken($token)
            ->postJson('/api/v1/cart/items', [
                'product_variant_id' => $coffeeVariant->id,
                'quantity' => 1,
                'is_subscription' => true,
                'subscription_interval_days' => 30,
            ])
            ->assertCreated();

        $shippingPayload = [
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

        // 3. Checkout con SPEI bloqueado para suscripción
        $this->withToken($token)
            ->postJson('/api/v1/checkout/place-order', array_merge($shippingPayload, [
                'gateway' => 'stripe',
                'payment_method_type' => 'spei_transfer',
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payment_method_type']);

        // 4. Checkout con OXXO bloqueado para suscripción
        $this->withToken($token)
            ->postJson('/api/v1/checkout/place-order', array_merge($shippingPayload, [
                'gateway' => 'stripe',
                'payment_method_type' => 'cash_voucher',
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payment_method_type']);

        // 5. Checkout con tarjeta permitido y con 10% de descuento en 1.ª entrega
        $expectedFirstCycleUnit = round((float) $coffeeVariant->base_price_mxn * 0.90, 2);

        $orderRes = $this->withToken($token)
            ->postJson('/api/v1/checkout/place-order', array_merge($shippingPayload, [
                'gateway' => 'stripe',
                'payment_method_type' => 'card',
            ]))
            ->assertStatus(201);

        $this->assertEquals($expectedFirstCycleUnit, (float) $orderRes->json('order.financials.subtotal_mxn'));
    }

    public function test_early_cancellation_removes_first_cycle_discount_on_repeat_subscription(): void
    {
        $user = User::factory()->create(['email' => 'amazon-rule@example.com']);
        $user->assignRole('customer');
        $token = $user->createToken('test')->plainTextToken;

        $address = $this->createAddressForUser($user);
        $card = $this->createCardForUser($user);
        $coffeeVariant = ProductVariant::where('sku', 'ALT-CHIA-250G-WHL')->firstOrFail();
        $basePrice = (float) $coffeeVariant->base_price_mxn;

        // 1. Primera suscripción tiene descuento desde entrega 1 y se cancela con 0 entregas completadas
        $firstSub = $this->withToken($token)
            ->postJson('/api/v1/account/subscriptions', [
                'interval_days' => 30,
                'preferred_shipping_address_id' => $address->id,
                'customer_payment_method_id' => $card->id,
                'items' => [
                    ['product_variant_id' => $coffeeVariant->id, 'quantity' => 1],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('subscription.discount_starts_at_cycle', 1)
            ->assertJsonPath('subscription.discount_active_on_next_cycle', true);

        $subId = $firstSub->json('subscription.id');

        $this->withToken($token)
            ->postJson("/api/v1/account/subscriptions/{$subId}/cancel", [
                'cancellation_reason' => 'Cancelación temprana de prueba',
            ])
            ->assertOk()
            ->assertJsonPath('eligibility.has_first_cycle_discount', false)
            ->assertJsonPath('eligibility.discount_starts_at_cycle', 2);

        // 2. /auth/me refleja la nueva elegibilidad del usuario
        $this->withToken($token)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('user.subscription_eligibility.has_first_cycle_discount', false)
            ->assertJsonPath('user.subscription_eligibility.discount_starts_at_cycle', 2);

        // 3. Carrito cobra precio regular en 1.ª entrega de nueva suscripción
        $cartRes = $this->withToken($token)
            ->postJson('/api/v1/cart/items', [
                'product_variant_id' => $coffeeVariant->id,
                'quantity' => 1,
                'is_subscription' => true,
                'subscription_interval_days' => 30,
            ])
            ->assertCreated();

        $this->assertEquals($basePrice, (float) $cartRes->json('cart.totals.subtotal_mxn'));
        $this->assertEquals(0.0, (float) $cartRes->json('cart.totals.discount_total_mxn'));

        // 4. Nueva suscripción directa se crea con discount_starts_at_cycle = 2
        $secondSub = $this->withToken($token)
            ->postJson('/api/v1/account/subscriptions', [
                'interval_days' => 14,
                'preferred_shipping_address_id' => $address->id,
                'customer_payment_method_id' => $card->id,
                'items' => [
                    ['product_variant_id' => $coffeeVariant->id, 'quantity' => 1],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('subscription.discount_starts_at_cycle', 2)
            ->assertJsonPath('subscription.discount_active_on_next_cycle', false);

        $this->assertEquals($basePrice, (float) $secondSub->json('subscription.estimated_next_cycle_total_mxn'));
        $this->assertEquals(round($basePrice * 0.90, 2), (float) $secondSub->json('subscription.estimated_recurring_total_mxn'));
    }

    public function test_user_with_two_completed_cycles_keeps_first_cycle_discount_after_cancelling(): void
    {
        $user = User::factory()->create(['email' => 'loyal@example.com']);
        $user->assignRole('customer');
        $token = $user->createToken('test')->plainTextToken;

        $address = $this->createAddressForUser($user);
        $card = $this->createCardForUser($user);
        $coffeeVariant = ProductVariant::where('sku', 'ALT-CHIA-250G-WHL')->firstOrFail();

        Subscription::create([
            'user_id' => $user->id,
            'status' => SubscriptionStatusEnum::Cancelled,
            'interval_days' => 30,
            'next_billing_date' => now()->addDays(30)->toDateString(),
            'preferred_shipping_address_id' => $address->id,
            'payment_gateway' => 'stripe',
            'customer_payment_method_id' => $card->id,
            'failed_attempts_count' => 0,
            'completed_cycles_count' => 2,
            'discount_starts_at_cycle' => 1,
            'cancelled_at' => now(),
        ]);

        $this->withToken($token)
            ->getJson('/api/v1/account/subscriptions')
            ->assertOk()
            ->assertJsonPath('eligibility.has_first_cycle_discount', true)
            ->assertJsonPath('eligibility.discount_starts_at_cycle', 1);

        $this->withToken($token)
            ->postJson('/api/v1/account/subscriptions', [
                'interval_days' => 30,
                'preferred_shipping_address_id' => $address->id,
                'customer_payment_method_id' => $card->id,
                'items' => [
                    ['product_variant_id' => $coffeeVariant->id, 'quantity' => 1],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('subscription.discount_starts_at_cycle', 1)
            ->assertJsonPath('subscription.discount_active_on_next_cycle', true);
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

    private function createCardForUser(User $user): CustomerPaymentMethod
    {
        return CustomerPaymentMethod::create([
            'user_id' => $user->id,
            'gateway' => 'stripe',
            'gateway_customer_id' => 'cus_sim_test',
            'gateway_payment_method_id' => 'pm_sim_'.uniqid(),
            'card_brand' => 'visa',
            'card_last_four' => '4242',
            'exp_month' => 12,
            'exp_year' => (int) now()->year + 2,
            'is_default' => true,
        ]);
    }
}
