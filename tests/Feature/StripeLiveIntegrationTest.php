<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\InvalidWebhookSignatureException;
use App\Models\Address;
use App\Models\CustomerPaymentMethod;
use App\Models\ProductVariant;
use App\Models\User;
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

        $variant = ProductVariant::where('sku', 'ALT-CHIA-250G-WHL')->firstOrFail();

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

        $piRequest = $fake->lastRequestMatching('POST', '/v1/payment_intents');
        $this->assertNotNull($piRequest);
        $this->assertSame('pm_live_saved_1', $piRequest['params']['payment_method']);
        $this->assertSame('true', (string) $piRequest['params']['off_session']);
        $this->assertSame('true', (string) $piRequest['params']['confirm']);
        $this->assertSame("pi_order_{$orderId}_card", $fake->headerValue($piRequest, 'Idempotency-Key'));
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
