<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Orders\ConfirmOrderPaymentAction;
use App\Enums\OrderStatusEnum;
use App\Enums\OrderTypeEnum;
use App\Enums\PaymentGatewayEnum;
use App\Enums\PaymentMethodTypeEnum;
use App\Enums\PaymentStatusEnum;
use App\Enums\ShipmentStatusEnum;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Payments\StripeFeeCalculator;
use Database\Seeders\AltabrumaCatalogSeeder;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StripeFeesAndShippingFinanceTest extends TestCase
{
    use RefreshDatabase;

    private string $adminToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(AltabrumaCatalogSeeder::class);

        $admin = User::factory()->create(['email' => 'fees-admin@example.com']);
        $admin->assignRole('admin');
        $this->adminToken = $admin->createToken('test')->plainTextToken;
    }

    public function test_stripe_fee_calculator_extracts_real_balance_transaction_and_estimates_mx(): void
    {
        $real = StripeFeeCalculator::fromBalanceTransaction([
            'fee' => 2891,
            'net' => 58009,
            'fee_details' => [
                ['amount' => 2492, 'type' => 'stripe_fee'],
                ['amount' => 399, 'type' => 'tax'],
            ],
        ], 609.00);

        $this->assertNotNull($real);
        $this->assertEquals(24.92, $real['gateway_fee_mxn']);
        $this->assertEquals(3.99, $real['gateway_fee_vat_mxn']);
        $this->assertEquals(580.09, $real['net_received_mxn']);
        $this->assertFalse($real['is_estimated']);

        $cardEst = StripeFeeCalculator::estimateForStripeMexico(PaymentMethodTypeEnum::Card, 609.00);
        $this->assertEquals(24.92, $cardEst['gateway_fee_mxn']);
        $this->assertEquals(3.99, $cardEst['gateway_fee_vat_mxn']);
        $this->assertEquals(580.09, $cardEst['net_received_mxn']);
        $this->assertTrue($cardEst['is_estimated']);

        $speiEst = StripeFeeCalculator::estimateForStripeMexico(PaymentMethodTypeEnum::SpeiTransfer, 609.00);
        $this->assertEquals(7.00, $speiEst['gateway_fee_mxn']);
        $this->assertEquals(1.12, $speiEst['gateway_fee_vat_mxn']);
        $this->assertEquals(600.88, $speiEst['net_received_mxn']);
    }

    public function test_confirm_order_payment_persists_fees_and_finance_separates_coffee_shipping_and_fees(): void
    {
        $order = Order::create([
            'order_number' => 'ALT-2026-FEE01',
            'is_guest_order' => true,
            'guest_name' => 'Cliente Tarjeta',
            'guest_email' => 'card@fees.test',
            'order_type' => OrderTypeEnum::SingleB2C,
            'status' => OrderStatusEnum::PendingPayment,
            'subtotal_mxn' => 459.00,
            'discount_total_mxn' => 0.00,
            'shipping_total_mxn' => 150.00,
            'shipping_tax_mxn' => 20.69,
            'items_tax_total_mxn' => 0.00,
            'grand_total_mxn' => 609.00,
            'total_weight_grams' => 1000,
            'shipping_address_snapshot' => ['city' => 'Monterrey', 'state_name' => 'Nuevo León'],
        ]);

        $payment = Payment::create([
            'order_id' => $order->id,
            'gateway' => PaymentGatewayEnum::Stripe,
            'payment_method_type' => PaymentMethodTypeEnum::Card,
            'gateway_payment_intent_id' => 'pi_fee_test_1',
            'status' => PaymentStatusEnum::Processing,
            'amount_mxn' => 609.00,
        ]);

        app(ConfirmOrderPaymentAction::class)->execute(
            payment: $payment,
            gatewayChargeId: 'ch_fee_test_1',
            feeBreakdown: [
                'gateway_fee_mxn' => 24.92,
                'gateway_fee_vat_mxn' => 3.99,
                'net_received_mxn' => 580.09,
            ]
        );

        Shipment::create([
            'order_id' => $order->id,
            'provider_type' => 'manual_external_platform',
            'carrier_code' => 'dhl_express',
            'carrier_name' => 'DHL Express',
            'service_level_name' => 'Paquetería Externa',
            'tracking_number' => 'DHL-FEE-1',
            'packages_count' => 1,
            'total_weight_kg' => 1.0,
            'actual_label_cost_mxn' => 128.00,
            'dimensions_snapshot' => ['length_cm' => 25, 'width_cm' => 20, 'height_cm' => 15],
            'status' => ShipmentStatusEnum::InTransit,
            'shipped_at' => now(),
        ]);

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'gateway_fee_mxn' => 24.92,
            'gateway_fee_vat_mxn' => 3.99,
            'net_received_mxn' => 580.09,
        ]);

        $dash = $this->withToken($this->adminToken)
            ->getJson('/api/v1/admin/finance/dashboard?period=all')
            ->assertOk();

        $this->assertEquals(609.00, (float) $dash->json('kpis.online_revenue_mxn'));
        $this->assertEquals(459.00, (float) $dash->json('kpis.online_products_revenue_mxn'));
        $this->assertEquals(150.00, (float) $dash->json('kpis.online_shipping_revenue_mxn'));
        $this->assertEquals(129.31, (float) $dash->json('kpis.online_shipping_base_mxn'));
        $this->assertEquals(20.69, (float) $dash->json('kpis.online_shipping_tax_mxn'));
        $this->assertEquals(28.91, (float) $dash->json('kpis.online_gateway_fees_mxn'));
        $this->assertEquals(128.00, (float) $dash->json('kpis.effective_shipping_cost_mxn'));
        $this->assertEquals(22.00, (float) $dash->json('kpis.shipping_net_balance_mxn')); // 150 - 128
        $this->assertEquals(580.09, (float) $dash->json('kpis.net_profit_mxn')); // 609 - 28.91
        $this->assertEquals(580.09, (float) $dash->json('cash_box.bank_balance_mxn'));

        $preview = $this->withToken($this->adminToken)
            ->getJson('/api/v1/admin/finance/cash-cuts/preview?period_start=' . now()->startOfMonth()->toDateString() . '&period_end=' . now()->endOfMonth()->toDateString())
            ->assertOk();
        $this->assertEquals(28.91, (float) $preview->json('preview.gateway_fees_mxn'));
        $this->assertEquals(580.09, (float) $preview->json('preview.expected_balance_mxn'));

        $online = $this->withToken($this->adminToken)
            ->getJson('/api/v1/admin/finance/online-sales?period=all')
            ->assertOk();
        $this->assertEquals(459.00, (float) $online->json('summary.coffee_revenue_mxn'));
        $this->assertEquals(150.00, (float) $online->json('summary.shipping_revenue_mxn'));
        $this->assertEquals(28.91, (float) $online->json('summary.gateway_fees_mxn'));
        $this->assertEquals(128.00, (float) $online->json('summary.shipping_labels_cost_mxn'));
        $this->assertEquals(452.09, (float) $online->json('summary.net_after_fees_and_shipping_mxn'));

        $detail = $this->withToken($this->adminToken)
            ->getJson("/api/v1/admin/orders/{$order->id}")
            ->assertOk();
        $this->assertEquals(452.09, (float) $detail->json('order.net_breakdown.net_after_fees_and_shipping_mxn'));
        $this->assertFalse((bool) $detail->json('order.net_breakdown.is_fee_estimated'));
    }

    public function test_storefront_settings_apply_spei_discount_only_on_spei_checkout(): void
    {
        $this->withToken($this->adminToken)
            ->putJson('/api/v1/admin/finance/tariffs/storefront-settings', [
                'base_shipping_cost_mxn' => 150.00,
                'free_shipping_threshold_mxn' => 999.00,
                'spei_discount_percent' => 3.0,
            ])
            ->assertOk()
            ->assertJsonPath('storefront_settings.spei_discount_percent', 3);

        $variant = ProductVariant::where('sku', 'ALT-PREM-MOL-500G')->firstOrFail();

        // Carrito 1: pago SPEI -> 3% de descuento sobre $245 = $7.35
        $speiToken = 'guest-spei-disc-' . uniqid();
        $this->withHeader('X-Guest-Cart-Token', $speiToken)
            ->postJson('/api/v1/cart/items', ['product_variant_id' => $variant->id, 'quantity' => 1])
            ->assertCreated();

        $speiOrder = $this->withHeader('X-Guest-Cart-Token', $speiToken)
            ->postJson('/api/v1/checkout/place-order', $this->checkoutPayload('spei_transfer'))
            ->assertStatus(201);

        $this->assertEquals(7.35, (float) $speiOrder->json('order.financials.discount_total_mxn'));
        $this->assertEquals(150.00, (float) $speiOrder->json('order.financials.shipping_total_mxn'));

        // Carrito 2: pago tarjeta -> sin descuento SPEI
        $cardToken = 'guest-card-nodisc-' . uniqid();
        $this->withHeader('X-Guest-Cart-Token', $cardToken)
            ->postJson('/api/v1/cart/items', ['product_variant_id' => $variant->id, 'quantity' => 1])
            ->assertCreated();

        $cardOrder = $this->withHeader('X-Guest-Cart-Token', $cardToken)
            ->postJson('/api/v1/checkout/place-order', $this->checkoutPayload('card'))
            ->assertStatus(201);

        $this->assertEquals(0.0, (float) $cardOrder->json('order.financials.discount_total_mxn'));
        $this->assertEquals(150.00, (float) $cardOrder->json('order.financials.shipping_total_mxn'));
        $this->assertEquals(20.69, (float) $cardOrder->json('order.financials.shipping_tax_mxn'));
        $this->assertEquals(395.00, (float) $cardOrder->json('order.financials.grand_total_mxn'));
    }

    /**
     * @return array<string, mixed>
     */
    private function checkoutPayload(string $methodType): array
    {
        return [
            'gateway' => 'stripe',
            'payment_method_type' => $methodType,
            'guest_name' => 'Cliente Descuento',
            'guest_email' => 'desc-' . uniqid() . '@example.com',
            'guest_phone' => '9611234567',
            'shipping_address' => [
                'recipient_name' => 'Cliente Descuento',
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
