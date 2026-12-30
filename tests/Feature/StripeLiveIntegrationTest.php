<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Orders\ConfirmOrderPaymentAction;
use App\Enums\OrderStatusEnum;
use App\Enums\OrderTypeEnum;
use App\Enums\PaymentGatewayEnum;
use App\Enums\PaymentMethodTypeEnum;
use App\Enums\PaymentStatusEnum;
use App\Exceptions\InvalidWebhookSignatureException;
use App\Jobs\ProcessStripeWebhookJob;
use App\Models\Address;
use App\Models\CustomerPaymentMethod;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\Payments\Gateways\StripeGatewayService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Stripe\ApiRequestor;
use Stripe\HttpClient\CurlClient;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * Ejercita las rutas "live" de StripeGatewayService (con services.stripe.secret configurado)
 * contra un transporte HTTP falso, ya que el resto de la suite corre siempre en modo sandbox.
 */
class StripeLiveIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(new CurlClient());
        parent::tearDown();
    }

    private function fakeStripe(array $responses): FakeStripeHttpClient
    {
        config(['services.stripe.secret' => 'sk_test_fake_123']);
        $fake = new FakeStripeHttpClient($responses);
        ApiRequestor::setHttpClient($fake);

        return $fake;
    }

    public function test_webhook_without_secret_is_rejected_outside_local_and_testing_environments(): void
    {
        config(['services.stripe.webhook_secret' => '']);
        $this->app->detectEnvironment(fn () => 'production');

        $this->expectException(InvalidWebhookSignatureException::class);

        app(StripeGatewayService::class)->verifyAndParseWebhook(
            Request::create('/api/v1/webhooks/stripe', 'POST', [], [], [], [], '{}')
        );
    }

    public function test_webhook_with_valid_signature_is_verified_and_parsed(): void
    {
        $secret = 'whsec_test_123';
        config(['services.stripe.webhook_secret' => $secret]);

        $payload = json_encode([
            'id' => 'evt_real_sig_1',
            'type' => 'payment_intent.succeeded',
            'data' => ['object' => ['id' => 'pi_real_sig_1', 'status' => 'succeeded']],
        ]);

        $timestamp = time();
        $signedPayload = "{$timestamp}.{$payload}";
        $signature = hash_hmac('sha256', $signedPayload, $secret);

        $response = $this->call(
            'POST',
            '/api/v1/webhooks/stripe',
            [],
            [],
            [],
            [
                'HTTP_STRIPE-SIGNATURE' => "t={$timestamp},v1={$signature}",
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
            ],
            $payload
        );

        $response->assertOk();
    }

    public function test_card_checkout_uses_automatic_payment_methods_and_idempotency_key(): void
    {
        $fake = $this->fakeStripe([
            'POST /v1/customers' => ['body' => ['id' => 'cus_live_card_1', 'object' => 'customer']],
            'POST /v1/payment_intents' => ['body' => [
                'id' => 'pi_live_card_1',
                'object' => 'payment_intent',
                'status' => 'requires_action',
                'client_secret' => 'pi_live_card_1_secret_abc',
            ]],
        ]);

        $user = User::factory()->create(['email' => 'card-live@example.com']);
        $user->assignRole('customer');
        $token = $user->createToken('test')->plainTextToken;

        $variant = ProductVariant::where('sku', 'ALT-CHIA-250G-WHL')->firstOrFail();

        $this->withToken($token)
            ->postJson('/api/v1/cart/items', ['product_variant_id' => $variant->id, 'quantity' => 1])
            ->assertCreated();

        $response = $this->withToken($token)
            ->postJson('/api/v1/checkout/place-order', $this->checkoutCardPayload())
            ->assertStatus(201);

        $orderId = (int) $response->json('order.id');
        $this->assertSame('requires_customer_action', $response->json('payment.status'));
        $this->assertSame('pi_live_card_1_secret_abc', $response->json('payment.client_secret'));

        $piRequest = $fake->lastRequestMatching('POST', '/v1/payment_intents');
        $this->assertNotNull($piRequest);
        $this->assertArrayHasKey('automatic_payment_methods', $piRequest['params']);
        $this->assertArrayNotHasKey('payment_method_types', $piRequest['params']);
        $this->assertSame("pi_order_{$orderId}_card", $fake->headerValue($piRequest, 'Idempotency-Key'));
    }

    public function test_saved_card_checkout_confirms_off_session_immediately(): void
    {
        $fake = $this->fakeStripe([
            'POST /v1/payment_intents' => ['body' => [
                'id' => 'pi_live_saved_1',
                'object' => 'payment_intent',
                'status' => 'succeeded',
                'client_secret' => 'pi_live_saved_1_secret_abc',
            ]],
        ]);

        $user = User::factory()->create([
            'email' => 'saved-card-live@example.com',
            'stripe_customer_id' => 'cus_live_saved_1',
        ]);
        $user->assignRole('customer');
        $token = $user->createToken('test')->plainTextToken;

        $savedCard = CustomerPaymentMethod::create([
            'user_id' => $user->id,
            'gateway' => 'stripe',
            'gateway_customer_id' => 'cus_live_saved_1',
            'gateway_payment_method_id' => 'pm_live_saved_1',
            'card_brand' => 'visa',
            'card_last_four' => '4242',
            'exp_month' => 12,
            'exp_year' => (int) now()->year + 2,
            'is_default' => true,
        ]);

        $variant = ProductVariant::with('recipes.inventoryItem')
            ->where('sku', 'ALT-CHIA-250G-WHL')
            ->firstOrFail();
        $recipe = $variant->recipes->first();
        $initialStockOnHand = $recipe ? (float) $recipe->inventoryItem->stock_on_hand : null;

        $this->withToken($token)
            ->postJson('/api/v1/cart/items', ['product_variant_id' => $variant->id, 'quantity' => 1])
            ->assertCreated();

        $payload = array_merge($this->checkoutCardPayload(), [
            'saved_payment_method_id' => $savedCard->id,
        ]);

        $response = $this->withToken($token)
            ->postJson('/api/v1/checkout/place-order', $payload)
            ->assertStatus(201);

        $orderId = (int) $response->json('order.id');
        $this->assertSame('succeeded', $response->json('payment.status'));
        $this->assertSame(OrderStatusEnum::PaymentConfirmed->value, $response->json('order.status'));

        $order = Order::with('payments')->findOrFail($orderId);
        $this->assertSame(OrderStatusEnum::PaymentConfirmed, $order->status);
        $this->assertNotNull($order->paid_at);
        $this->assertCount(1, $order->payments);
        $this->assertSame(PaymentStatusEnum::Succeeded, $order->payments->first()->status);
        $this->assertNotNull($order->payments->first()->paid_at);

        if ($recipe) {
            $freshItem = $recipe->inventoryItem->fresh();
            $this->assertEquals(
                $initialStockOnHand - (float) $recipe->quantity_required,
                (float) $freshItem->stock_on_hand
            );
            $this->assertEquals(0.0, (float) $freshItem->stock_reserved);
        }

        // Webhook posterior debe ser idempotente (sin duplicar pagos ni descontar doble stock)
        $webhookEvent = WebhookEvent::create([
            'gateway' => PaymentGatewayEnum::Stripe,
            'external_event_id' => 'evt_saved_card_idem_1',
            'event_type' => 'payment_intent.succeeded',
            'payload' => [
                'id' => 'evt_saved_card_idem_1',
                'type' => 'payment_intent.succeeded',
                'data' => [
                    'object' => [
                        'id' => 'pi_live_saved_1',
                        'status' => 'succeeded',
                    ],
                ],
            ],
            'processing_status' => 'pending',
        ]);
        (new ProcessStripeWebhookJob($webhookEvent->id))->handle();

        $this->assertCount(1, $order->fresh()->payments);
        if ($recipe) {
            $this->assertEquals(
                $initialStockOnHand - (float) $recipe->quantity_required,
                (float) $recipe->inventoryItem->fresh()->stock_on_hand
            );
        }

        $piRequest = $fake->lastRequestMatching('POST', '/v1/payment_intents');
        $this->assertNotNull($piRequest);
        $this->assertSame('pm_live_saved_1', $piRequest['params']['payment_method']);
        $this->assertSame('true', (string) $piRequest['params']['off_session']);
        $this->assertSame('true', (string) $piRequest['params']['confirm']);
        $this->assertSame("pi_order_{$orderId}_card", $fake->headerValue($piRequest, 'Idempotency-Key'));
    }

    public function test_confirm_action_repairs_pending_order_whose_payment_is_already_succeeded(): void
    {
        $order = Order::create([
            'order_number' => 'ALT-2026-REPAIR1',
            'is_guest_order' => true,
            'guest_name' => 'Cliente Desfase',
            'guest_email' => 'desfase@example.com',
            'order_type' => OrderTypeEnum::SingleB2C,
            'status' => OrderStatusEnum::PendingPayment,
            'subtotal_mxn' => 570.00,
            'discount_total_mxn' => 0.00,
            'shipping_total_mxn' => 150.00,
            'shipping_tax_mxn' => 20.69,
            'items_tax_total_mxn' => 0.00,
            'grand_total_mxn' => 720.00,
            'total_weight_grams' => 2000,
            'shipping_address_snapshot' => ['city' => 'Monterrey', 'state_name' => 'Nuevo León'],
            'paid_at' => null,
        ]);

        $payment = Payment::create([
            'order_id' => $order->id,
            'gateway' => PaymentGatewayEnum::Stripe,
            'payment_method_type' => PaymentMethodTypeEnum::Card,
            'gateway_payment_intent_id' => 'pi_repair_1',
            'status' => PaymentStatusEnum::Succeeded,
            'amount_mxn' => 720.00,
            'paid_at' => null,
        ]);

        $confirmed = app(ConfirmOrderPaymentAction::class)->execute(
            payment: $payment,
            comment: 'Regularización automática de pago exitoso.'
        );

        $this->assertSame(OrderStatusEnum::PaymentConfirmed, $confirmed->status);
        $this->assertNotNull($confirmed->paid_at);
        $this->assertNotNull($payment->fresh()->paid_at);
        $this->assertCount(1, $confirmed->payments);
    }

    public function test_spei_checkout_sends_customer_id_and_extracts_clabe_instructions(): void
    {
        $fake = $this->fakeStripe([
            'GET /v1/customers' => ['body' => ['object' => 'list', 'data' => []]],
            'POST /v1/customers' => ['body' => ['id' => 'cus_live_spei_guest_1', 'object' => 'customer']],
            'POST /v1/payment_intents' => ['body' => [
                'id' => 'pi_live_spei_1',
                'object' => 'payment_intent',
                'status' => 'requires_action',
                'next_action' => [
                    'display_bank_transfer_instructions' => [
                        'reference' => 'ALT-REF-001',
                        'hosted_instructions_url' => 'https://payments.stripe.com/bank_transfers/instructions/test_123',
                        'financial_addresses' => [
                            [
                                'type' => 'spei',
                                'spei' => [
                                    'clabe' => '646180200000000123',
                                    'bank_name' => 'STP',
                                ],
                            ],
                        ],
                    ],
                ],
            ]],
        ]);

        $guestToken = 'guest-live-spei-token';
        $variant = ProductVariant::where('sku', 'ALT-CHIA-250G-WHL')->firstOrFail();

        $this->withHeader('X-Guest-Cart-Token', $guestToken)
            ->postJson('/api/v1/cart/items', ['product_variant_id' => $variant->id, 'quantity' => 1])
            ->assertCreated();

        $payload = array_merge($this->checkoutCardPayload(), [
            'payment_method_type' => 'spei_transfer',
            'guest_name' => 'Invitado SPEI',
            'guest_email' => 'spei-guest@example.com',
            'guest_phone' => '9611234567',
        ]);

        $response = $this->withHeader('X-Guest-Cart-Token', $guestToken)
            ->postJson('/api/v1/checkout/place-order', $payload)
            ->assertStatus(201);

        $this->assertSame('646180200000000123', $response->json('payment.spei_clabe'));
        $this->assertSame('STP', $response->json('payment.spei_bank'));
        $this->assertSame(
            'https://payments.stripe.com/bank_transfers/instructions/test_123',
            $response->json('payment.checkout_url')
        );

        $piRequest = $fake->lastRequestMatching('POST', '/v1/payment_intents');
        $this->assertNotNull($piRequest);
        $this->assertArrayNotHasKey('payment_method_types', $piRequest['params']);
        $this->assertSame('never', $piRequest['params']['automatic_payment_methods']['allow_redirects']);
        $this->assertSame('cus_live_spei_guest_1', $piRequest['params']['customer']);
        $this->assertSame('mx_bank_transfer', $piRequest['params']['payment_method_options']['customer_balance']['bank_transfer']['type']);
        $this->assertSame('spei-guest@example.com', $piRequest['params']['metadata']['customer_email']);

        $payment = Payment::where('gateway_payment_intent_id', 'pi_live_spei_1')->firstOrFail();
        $this->assertSame('cus_live_spei_guest_1', $payment->raw_gateway_response['customer_id'] ?? null);
        $this->assertSame('ALT-REF-001', $payment->raw_gateway_response['reference'] ?? null);
    }

    public function test_setup_intent_endpoint_returns_live_client_secret(): void
    {
        $this->fakeStripe([
            'POST /v1/setup_intents' => ['body' => [
                'id' => 'seti_live_1',
                'object' => 'setup_intent',
                'status' => 'requires_payment_method',
                'client_secret' => 'seti_live_1_secret_xyz',
            ]],
        ]);

        $user = User::factory()->create([
            'email' => 'setup-intent-live@example.com',
            'stripe_customer_id' => 'cus_live_setup_1',
        ]);
        $user->assignRole('customer');
        $token = $user->createToken('test')->plainTextToken;

        $this->withToken($token)
            ->postJson('/api/v1/account/payment-methods/setup-intent')
            ->assertOk()
            ->assertJson([
                'client_secret' => 'seti_live_1_secret_xyz',
                'mode' => 'stripe',
            ]);
    }

    public function test_attach_real_payment_method_derives_card_details_from_stripe(): void
    {
        $fake = $this->fakeStripe([
            'GET /v1/payment_methods/pm_live_attach_1' => ['body' => [
                'id' => 'pm_live_attach_1',
                'object' => 'payment_method',
                'customer' => null,
                'card' => ['brand' => 'mastercard', 'last4' => '4444', 'exp_month' => 9, 'exp_year' => 2031],
            ]],
            'POST /v1/payment_methods/pm_live_attach_1/attach' => ['body' => [
                'id' => 'pm_live_attach_1',
                'object' => 'payment_method',
                'customer' => 'cus_live_attach_1',
            ]],
        ]);

        $user = User::factory()->create([
            'email' => 'attach-live@example.com',
            'stripe_customer_id' => 'cus_live_attach_1',
        ]);
        $user->assignRole('customer');
        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withToken($token)
            ->postJson('/api/v1/account/payment-methods', [
                'gateway_payment_method_id' => 'pm_live_attach_1',
            ])
            ->assertStatus(201);

        $response->assertJsonPath('payment_method.card_brand', 'mastercard');
        $response->assertJsonPath('payment_method.card_last_four', '4444');
        $response->assertJsonPath('payment_method.exp_month', 9);
        $response->assertJsonPath('payment_method.exp_year', 2031);
        $response->assertJsonPath('payment_method.is_default', true);

        $this->assertDatabaseHas('customer_payment_methods', [
            'user_id' => $user->id,
            'gateway_payment_method_id' => 'pm_live_attach_1',
            'card_brand' => 'mastercard',
        ]);

        $attachRequest = $fake->lastRequestMatching('POST', '/payment_methods/pm_live_attach_1/attach');
        $this->assertNotNull($attachRequest);
        $this->assertSame(
            "pm_attach_{$user->id}_pm_live_attach_1",
            $fake->headerValue($attachRequest, 'Idempotency-Key')
        );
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
                'recipient_name' => 'Cliente Live',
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
}
