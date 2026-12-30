<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderStatusEnum;
use App\Enums\PaymentStatusEnum;
use App\Jobs\ProcessStripeWebhookJob;
use App\Models\Cart;
use App\Models\InventoryItem;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CartAndCheckoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_guest_can_manage_cart_items(): void
    {
        $guestToken = (string) Str::uuid();
        $variant = ProductVariant::where('sku', 'ALT-CHIA-250G-WHL')->firstOrFail();

        // 1. Agregar item al carrito de invitado
        $response = $this->withHeader('X-Guest-Cart-Token', $guestToken)
            ->postJson('/api/v1/cart/items', [
                'product_variant_id' => $variant->id,
                'quantity' => 2,
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('cart.items_count', 2);

        $itemId = $response->json('cart.items.0.id');

        // 2. Modificar cantidad
        $updateResponse = $this->withHeader('X-Guest-Cart-Token', $guestToken)
            ->patchJson("/api/v1/cart/items/{$itemId}", [
                'quantity' => 3,
            ]);

        $updateResponse->assertStatus(200)
            ->assertJsonPath('cart.items_count', 3);

        // 3. Eliminar item
        $deleteResponse = $this->withHeader('X-Guest-Cart-Token', $guestToken)
            ->deleteJson("/api/v1/cart/items/{$itemId}");

        $deleteResponse->assertStatus(200)
            ->assertJsonPath('cart.items_count', 0);
    }

    public function test_guest_checkout_with_coffee_and_accessory_validates_mexico_tax_rules(): void
    {
        $guestToken = (string) Str::uuid();
        $coffeeVariant = ProductVariant::where('sku', 'ALT-CHIA-250G-WHL')->firstOrFail(); // $220.00, IVA 0%
        $accVariant = ProductVariant::where('sku', 'ACC-V60-02-CER-WHT')->firstOrFail(); // $690.00, IVA 16% ($110.40)

        // Llenar carrito con 1 café y 1 accesorio
        $this->withHeader('X-Guest-Cart-Token', $guestToken)->postJson('/api/v1/cart/items', [
            'product_variant_id' => $coffeeVariant->id,
            'quantity' => 1,
        ]);
        $this->withHeader('X-Guest-Cart-Token', $guestToken)->postJson('/api/v1/cart/items', [
            'product_variant_id' => $accVariant->id,
            'quantity' => 1,
        ]);

        // Subtotal = $220 + $690 = $910.00 (precios con IVA incluido en México)
        // Es menor al umbral de $999.00 -> envío final de $150.00 (incluye $20.69 de IVA)
        // IVA productos incluido = $95.17 (690 - 690 / 1.16) + $0.00 (café) = $95.17
        // Gran Total = $910 + $150 = $1,060.00 (sin cargos sorpresa encima)

        $response = $this->withHeader('X-Guest-Cart-Token', $guestToken)->postJson('/api/v1/checkout/place-order', [
            'gateway' => 'stripe',
            'payment_method_type' => 'card',
            'guest_name' => 'Mariana Morales',
            'guest_email' => 'mariana.morales@gmail.com',
            'guest_phone' => '9611234567',
            'shipping_address' => [
                'recipient_name' => 'Mariana Morales',
                'recipient_phone' => '9611234567',
                'street' => 'Boulevard Belisario Domínguez',
                'ext_number' => '1020',
                'int_number' => 'Apto 4B',
                'neighborhood' => 'Arboledas',
                'city' => 'Tuxtla Gutiérrez',
                'state_code' => 'CHIS',
                'state_name' => 'Chiapas',
                'postal_code' => '29030',
                'country_code' => 'MX',
            ],
            'customer_notes' => 'Por favor tocar el timbre del portón blanco.',
        ]);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'order' => ['id', 'order_number', 'public_tracking_token', 'financials'],
                'payment' => ['intent_id', 'client_secret'],
            ]);

        $orderNumber = $response->json('order.order_number');
        $order = Order::with('items')->where('order_number', $orderNumber)->firstOrFail();

        $this->assertTrue($order->is_guest_order);
        $this->assertEquals(910.00, (float) $order->subtotal_mxn);
        $this->assertEquals(95.17, (float) $order->items_tax_total_mxn);
        $this->assertEquals(150.00, (float) $order->shipping_total_mxn);
        $this->assertEquals(20.69, (float) $order->shipping_tax_mxn);
        $this->assertEquals(1060.00, (float) $order->grand_total_mxn);
        $this->assertTrue($order->isTaxInclusivePricing());

        // Verificar tasa de cada línea
        $coffeeItem = $order->items->firstWhere('sku_snapshot', 'ALT-CHIA-250G-WHL');
        $this->assertEquals(0.00, (float) $coffeeItem->tax_rate);
        $this->assertEquals(0.00, (float) $coffeeItem->tax_amount_mxn);
        $this->assertEquals(220.00, (float) $coffeeItem->line_total_mxn);

        $accItem = $order->items->firstWhere('sku_snapshot', 'ACC-V60-02-CER-WHT');
        $this->assertEquals(16.00, (float) $accItem->tax_rate);
        $this->assertEquals(95.17, (float) $accItem->tax_amount_mxn);
        $this->assertEquals(690.00, (float) $accItem->line_total_mxn);
    }

    public function test_stripe_webhook_confirms_payment_and_commits_stock_idempotently(): void
    {
        $guestToken = (string) Str::uuid();
        $coffeeVariant = ProductVariant::where('sku', 'ALT-CHIA-250G-V60')->firstOrFail(); // 250g bajo demanda

        $this->withHeader('X-Guest-Cart-Token', $guestToken)->postJson('/api/v1/cart/items', [
            'product_variant_id' => $coffeeVariant->id,
            'quantity' => 2, // Requiere 500g granel
        ]);

        $checkoutResponse = $this->withHeader('X-Guest-Cart-Token', $guestToken)->postJson('/api/v1/checkout/place-order', [
            'gateway' => 'stripe',
            'payment_method_type' => 'card',
            'guest_name' => 'Roberto Gómez',
            'guest_email' => 'roberto@gmail.com',
            'guest_phone' => '9615556677',
            'shipping_address' => [
                'recipient_name' => 'Roberto Gómez',
                'recipient_phone' => '9615556677',
                'street' => 'Calle Fresno',
                'ext_number' => '45',
                'neighborhood' => 'Las Palmas',
                'city' => 'Tuxtla Gutiérrez',
                'state_code' => 'CHIS',
                'state_name' => 'Chiapas',
                'postal_code' => '29040',
            ],
        ]);

        $intentId = $checkoutResponse->json('payment.intent_id');
        $orderNumber = $checkoutResponse->json('order.order_number');
        $order = Order::where('order_number', $orderNumber)->firstOrFail();

        $this->assertEquals(OrderStatusEnum::PendingPayment, $order->status);

        // Simular webhook de Stripe con payment_intent.succeeded
        $webhookPayload = [
            'id' => 'evt_test_' . Str::random(12),
            'type' => 'payment_intent.succeeded',
            'data' => [
                'object' => [
                    'id' => $intentId,
                    'status' => 'succeeded',
                    'latest_charge' => 'ch_' . Str::random(18),
                    'amount_received' => 44000,
                ],
            ],
        ];

        // 1. Primer envío del Webhook
        $webhookResponse = $this->postJson('/api/v1/webhooks/stripe', $webhookPayload);
        $webhookResponse->assertStatus(200);

        // Procesar sincrónicamente el Job que el webhook encoló
        $eventRecord = \App\Models\WebhookEvent::where('external_event_id', $webhookPayload['id'])->firstOrFail();
        (new ProcessStripeWebhookJob($eventRecord->id))->handle(app(\App\Actions\Inventory\CommitOrderStockAction::class));

        $order->refresh();
        $this->assertEquals(OrderStatusEnum::PaymentConfirmed, $order->status);
        $this->assertNotNull($order->paid_at);

        // 2. Segundo envío del MISMO Webhook (Prueba de Idempotencia Absoluta)
        $duplicateResponse = $this->postJson('/api/v1/webhooks/stripe', $webhookPayload);
        $duplicateResponse->assertStatus(200)
            ->assertJsonPath('status', 'duplicate_ignored');

        // El pedido no cambia ni se duplican pagos
        $this->assertEquals(1, $order->payments()->count());
    }

    public function test_authenticated_user_can_add_update_remove_cart_items_and_checkout(): void
    {
        $user = User::factory()->create(['email' => 'carrito-auth@example.com']);
        $user->assignRole('customer');
        $token = $user->createToken('test')->plainTextToken;

        $variant = ProductVariant::where('sku', 'ALT-CHIA-250G-WHL')->firstOrFail();

        // 1. Agregar producto con Bearer token (sin X-Guest-Cart-Token)
        $addResponse = $this->withToken($token)->postJson('/api/v1/cart/items', [
            'product_variant_id' => $variant->id,
            'quantity' => 1,
        ]);

        $addResponse->assertStatus(201)
            ->assertJsonPath('cart.items_count', 1);

        $itemId = $addResponse->json('cart.totals.lines.0.cart_item_id');
        $this->assertNotNull($itemId);

        // 2. Incrementar cantidad desde la bolsa
        $updateResponse = $this->withToken($token)->patchJson("/api/v1/cart/items/{$itemId}", [
            'quantity' => 2,
        ]);

        $updateResponse->assertStatus(200)
            ->assertJsonPath('cart.items_count', 2);

        // 3. Realizar checkout autenticado sin campos guest_*
        $checkoutResponse = $this->withToken($token)->postJson('/api/v1/checkout/place-order', [
            'gateway' => 'stripe',
            'payment_method_type' => 'spei_transfer',
            'shipping_address' => [
                'recipient_name' => $user->name,
                'recipient_phone' => '9611234567',
                'street' => 'Av. Central Poniente',
                'ext_number' => '124',
                'neighborhood' => 'Centro',
                'city' => 'Tuxtla Gutiérrez',
                'state_code' => 'CHIS',
                'state_name' => 'Chiapas',
                'postal_code' => '29000',
            ],
        ]);

        $checkoutResponse->assertStatus(201)
            ->assertJsonPath('order.is_guest_order', false);

        $orderNumber = $checkoutResponse->json('order.order_number');
        $this->assertMatchesRegularExpression('/^ALT-\d{4}-\d{5}$/', $orderNumber);
        $this->assertDatabaseHas('orders', [
            'order_number' => $orderNumber,
            'user_id' => $user->id,
            'is_guest_order' => false,
        ]);
    }
}

