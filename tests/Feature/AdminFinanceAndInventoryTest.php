<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderStatusEnum;
use App\Enums\OrderTypeEnum;
use App\Enums\PaymentGatewayEnum;
use App\Enums\PaymentMethodTypeEnum;
use App\Enums\PaymentStatusEnum;
use App\Models\AdminProductTariff;
use App\Models\BusinessExpense;
use App\Models\InventoryItem;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\User;
use Database\Seeders\AdminBusinessTariffsSeeder;
use Database\Seeders\AltabrumaCatalogSeeder;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminFinanceAndInventoryTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private string $adminToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(AltabrumaCatalogSeeder::class);
        $this->seed(AdminBusinessTariffsSeeder::class);

        $this->admin = User::factory()->create(['name' => 'Socio Admin', 'email' => 'socio@altabruma.mx']);
        $this->admin->assignRole('admin');
        $this->adminToken = $this->admin->createToken('test')->plainTextToken;
    }

    public function test_non_admin_and_unauthenticated_users_cannot_access_finance_or_inventory_panel(): void
    {
        $this->getJson('/api/v1/admin/finance/dashboard')->assertStatus(401);
        $this->getJson('/api/v1/admin/inventory-panel/overview')->assertStatus(401);

        $customer = User::factory()->create(['email' => 'cliente@example.com']);
        $customer->assignRole('customer');
        $customerToken = $customer->createToken('test')->plainTextToken;

        $this->withToken($customerToken)
            ->getJson('/api/v1/admin/finance/dashboard')
            ->assertStatus(403);

        $this->withToken($customerToken)
            ->getJson('/api/v1/admin/inventory-panel/overview')
            ->assertStatus(403);
    }

    public function test_direct_sale_wholesale_auto_tiers_reseller_and_sample_rules(): void
    {
        $prem1000 = AdminProductTariff::where('code', 'PREM-MOL-1000G')->firstOrFail();
        $sample = AdminProductTariff::where('code', 'MUESTRA-250G')->firstOrFail();

        // Dar stock inicial de prueba
        InventoryItem::where('id', $prem1000->inventory_item_id)->update(['stock_on_hand' => 50]);
        InventoryItem::where('id', $sample->inventory_item_id)->update(['stock_on_hand' => 10]);

        // Mayoreo > 5 kg (6 bolsas de 1000g -> $430 c/u = $2,580)
        $res5 = $this->withToken($this->adminToken)->postJson('/api/v1/admin/finance/direct-sales', [
            'customer_name' => 'Cafetería Norte',
            'pricing_tier' => 'wholesale',
            'payment_status' => 'paid',
            'payment_method' => 'transfer',
            'delivery_status' => 'delivered',
            'items' => [['tariff_id' => $prem1000->id, 'quantity' => 6]],
        ])->assertCreated();

        $this->assertEquals('gt_5kg', $res5->json('sale.wholesale_tier_applied'));
        $this->assertEquals(430.0, (float) $res5->json('sale.items.0.unit_price_mxn'));
        $this->assertEquals(2580.0, (float) $res5->json('sale.subtotal_mxn'));

        // Mayoreo > 10 kg (11 bolsas -> $400 c/u = $4,400)
        $res10 = $this->withToken($this->adminToken)->postJson('/api/v1/admin/finance/direct-sales', [
            'pricing_tier' => 'wholesale',
            'payment_status' => 'pending',
            'payment_method' => 'transfer',
            'delivery_status' => 'pending',
            'items' => [['tariff_id' => $prem1000->id, 'quantity' => 11]],
        ])->assertCreated();

        $this->assertEquals('gt_10kg', $res10->json('sale.wholesale_tier_applied'));
        $this->assertEquals(400.0, (float) $res10->json('sale.items.0.unit_price_mxn'));
        $this->assertEquals(4400.0, (float) $res10->json('sale.subtotal_mxn'));

        // Mayoreo > 20 kg (21 bolsas -> $360 c/u = $7,560)
        $res20 = $this->withToken($this->adminToken)->postJson('/api/v1/admin/finance/direct-sales', [
            'pricing_tier' => 'wholesale',
            'payment_status' => 'paid',
            'payment_method' => 'cash',
            'delivery_status' => 'delivered',
            'items' => [['tariff_id' => $prem1000->id, 'quantity' => 21]],
        ])->assertCreated();

        $this->assertEquals('gt_20kg', $res20->json('sale.wholesale_tier_applied'));
        $this->assertEquals(360.0, (float) $res20->json('sale.items.0.unit_price_mxn'));
        $this->assertEquals(7560.0, (float) $res20->json('sale.subtotal_mxn'));

        // Revendedor ($350 c/u)
        $resReseller = $this->withToken($this->adminToken)->postJson('/api/v1/admin/finance/direct-sales', [
            'pricing_tier' => 'reseller',
            'payment_status' => 'paid',
            'payment_method' => 'cash',
            'delivery_status' => 'delivered',
            'items' => [['tariff_id' => $prem1000->id, 'quantity' => 2]],
        ])->assertCreated();

        $this->assertEquals(350.0, (float) $resReseller->json('sale.items.0.unit_price_mxn'));
        $this->assertEquals(700.0, (float) $resReseller->json('sale.subtotal_mxn'));

        // Muestra ($0.00 venta, costo $51.43, descuenta stock)
        $resSample = $this->withToken($this->adminToken)->postJson('/api/v1/admin/finance/direct-sales', [
            'customer_name' => 'Prospecto Hotel',
            'pricing_tier' => 'sample_gift',
            'payment_status' => 'paid',
            'payment_method' => 'cash',
            'delivery_status' => 'delivered',
            'items' => [['tariff_id' => $sample->id, 'quantity' => 2]],
        ])->assertCreated();

        $this->assertEquals('sample_gift', $resSample->json('sale.payment_status'));
        $this->assertEquals('none', $resSample->json('sale.payment_method'));
        $this->assertEquals(0.0, (float) $resSample->json('sale.subtotal_mxn'));
        $this->assertEquals(102.86, (float) $resSample->json('sale.total_cost_mxn'));

        $this->assertEquals(10.0, (float) InventoryItem::find($prem1000->inventory_item_id)->stock_on_hand);
        $this->assertEquals(8.0, (float) InventoryItem::find($sample->inventory_item_id)->stock_on_hand);
    }

    public function test_direct_sale_status_toggles_and_delete_restores_inventory(): void
    {
        $trad500 = AdminProductTariff::where('code', 'TRAD-MOL-500G')->firstOrFail();
        InventoryItem::where('id', $trad500->inventory_item_id)->update(['stock_on_hand' => 20]);

        $createRes = $this->withToken($this->adminToken)->postJson('/api/v1/admin/finance/direct-sales', [
            'pricing_tier' => 'public',
            'payment_status' => 'pending',
            'payment_method' => 'transfer',
            'delivery_status' => 'pending',
            'items' => [['tariff_id' => $trad500->id, 'quantity' => 4]],
        ])->assertCreated();

        $saleId = $createRes->json('sale.id');
        $this->assertEquals(16.0, (float) InventoryItem::find($trad500->inventory_item_id)->stock_on_hand);

        $this->withToken($this->adminToken)
            ->patchJson("/api/v1/admin/finance/direct-sales/{$saleId}/status", [
                'payment_status' => 'paid',
                'delivery_status' => 'delivered',
            ])
            ->assertOk()
            ->assertJsonPath('sale.payment_status', 'paid')
            ->assertJsonPath('sale.delivery_status', 'delivered');

        $this->withToken($this->adminToken)
            ->deleteJson("/api/v1/admin/finance/direct-sales/{$saleId}")
            ->assertOk();

        $this->assertEquals(20.0, (float) InventoryItem::find($trad500->inventory_item_id)->stock_on_hand);
    }

    public function test_dashboard_consolidates_online_and_direct_sales_with_expenses_and_csv(): void
    {
        $variant = ProductVariant::where('sku', 'ALT-PREM-MOL-500G')->firstOrFail();
        $order = Order::create([
            'order_number' => 'ALT-2026-00099',
            'is_guest_order' => true,
            'guest_name' => 'Cliente Web',
            'guest_email' => 'web@example.com',
            'order_type' => OrderTypeEnum::SingleB2C,
            'status' => OrderStatusEnum::PaymentConfirmed,
            'subtotal_mxn' => 245.00,
            'discount_total_mxn' => 0.00,
            'shipping_total_mxn' => 150.00,
            'shipping_tax_mxn' => 24.00,
            'items_tax_total_mxn' => 0.00,
            'grand_total_mxn' => 419.00,
            'total_weight_grams' => 500,
            'shipping_address_snapshot' => ['street' => 'Av. Central 1'],
            'paid_at' => now(),
        ]);

        $order->items()->create([
            'product_id' => $variant->product_id,
            'product_variant_id' => $variant->id,
            'product_name_snapshot' => 'Café Molido Premium',
            'sku_snapshot' => $variant->sku,
            'variant_label_snapshot' => 'Bolsa 500g · Molido',
            'weight_grams_snapshot' => 500,
            'fulfillment_mode_snapshot' => $variant->fulfillment_mode,
            'quantity' => 1,
            'unit_price_mxn' => 245.00,
            'discount_amount_mxn' => 0.00,
            'tax_rate' => 0.00,
            'tax_amount_mxn' => 0.00,
            'line_total_mxn' => 245.00,
        ]);

        $prem500 = AdminProductTariff::where('code', 'PREM-MOL-500G')->firstOrFail();
        $this->withToken($this->adminToken)->postJson('/api/v1/admin/finance/direct-sales', [
            'pricing_tier' => 'public',
            'payment_status' => 'paid',
            'payment_method' => 'cash',
            'delivery_status' => 'delivered',
            'items' => [['tariff_id' => $prem500->id, 'quantity' => 2]],
        ])->assertCreated();

        $this->withToken($this->adminToken)->postJson('/api/v1/admin/finance/expenses', [
            'entry_type' => 'expense',
            'category' => 'insumos',
            'description' => 'Bolsas Kraft',
            'amount_mxn' => 200.00,
            'payment_method' => 'cash',
        ])->assertCreated();

        $dash = $this->withToken($this->adminToken)
            ->getJson('/api/v1/admin/finance/dashboard?period=all')
            ->assertOk();

        $this->assertEquals(419.0, (float) $dash->json('kpis.online_revenue_mxn'));
        $this->assertEquals(490.0, (float) $dash->json('kpis.direct_sales_revenue_mxn'));
        $this->assertEquals(909.0, (float) $dash->json('kpis.total_revenue_paid_mxn'));
        $this->assertEquals(200.0, (float) $dash->json('kpis.total_expenses_mxn'));
        $this->assertEquals(709.0, (float) $dash->json('kpis.net_profit_mxn'));

        $csvRes = $this->withToken($this->adminToken)
            ->get('/api/v1/admin/finance/export-csv?period=all')
            ->assertOk();

        $this->assertStringContainsString('text/csv', (string) $csvRes->headers->get('content-type'));
    }

    public function test_opening_balance_and_cash_register_cuts_carry_forward(): void
    {
        $this->withToken($this->adminToken)->putJson('/api/v1/admin/finance/opening-balance', [
            'amount_mxn' => 1500.00,
            'effective_date' => '2026-12-01',
            'notes' => 'Fondo inicial de caja',
        ])->assertOk()
            ->assertJsonPath('opening_balance.is_configured', true)
            ->assertJsonPath('opening_balance.amount_mxn', 1500)
            ->assertJsonPath('opening_balance.updated_by_name', 'Socio Admin');

        $prem250 = AdminProductTariff::where('code', 'PREM-MOL-250G')->firstOrFail();
        $this->withToken($this->adminToken)->postJson('/api/v1/admin/finance/direct-sales', [
            'sold_at' => '2026-12-05',
            'pricing_tier' => 'public',
            'payment_status' => 'paid',
            'payment_method' => 'cash',
            'delivery_status' => 'delivered',
            'items' => [['tariff_id' => $prem250->id, 'quantity' => 2]],
        ])->assertCreated(); // +270

        $this->withToken($this->adminToken)->postJson('/api/v1/admin/finance/expenses', [
            'spent_at' => '2026-12-06',
            'entry_type' => 'expense',
            'category' => 'pasajes',
            'description' => 'Uber entrega',
            'amount_mxn' => 70.00,
            'payment_method' => 'cash',
        ])->assertCreated(); // -70

        // Esperado = 1500 + 270 - 70 = 1700
        $preview = $this->withToken($this->adminToken)
            ->getJson('/api/v1/admin/finance/cash-cuts/preview?period_start=2026-12-01&period_end=2026-12-07')
            ->assertOk();

        $this->assertEquals(1700.0, (float) $preview->json('preview.expected_balance_mxn'));

        // Corte cuadrado
        $cutBalanced = $this->withToken($this->adminToken)->postJson('/api/v1/admin/finance/cash-cuts', [
            'cut_type' => 'weekly',
            'period_start' => '2026-12-01',
            'period_end' => '2026-12-07',
            'actual_counted_mxn' => 1700.00,
        ])->assertCreated();
        $this->assertEquals('balanced', $cutBalanced->json('cut.status'));

        // Siguiente semana hereda 1700; contamos 1750 -> sobrante +50
        $cutSurplus = $this->withToken($this->adminToken)->postJson('/api/v1/admin/finance/cash-cuts', [
            'cut_type' => 'weekly',
            'period_start' => '2026-12-08',
            'period_end' => '2026-12-14',
            'actual_counted_mxn' => 1750.00,
        ])->assertCreated();
        $this->assertEquals(1700.0, (float) $cutSurplus->json('cut.opening_balance_mxn'));
        $this->assertEquals('surplus', $cutSurplus->json('cut.status'));
        $this->assertEquals(50.0, (float) $cutSurplus->json('cut.difference_mxn'));

        // Siguiente semana hereda 1750; contamos 1700 -> faltante -50
        $cutShortage = $this->withToken($this->adminToken)->postJson('/api/v1/admin/finance/cash-cuts', [
            'cut_type' => 'weekly',
            'period_start' => '2026-12-15',
            'period_end' => '2026-12-21',
            'actual_counted_mxn' => 1700.00,
        ])->assertCreated();
        $this->assertEquals('shortage', $cutShortage->json('cut.status'));
        $this->assertEquals(-50.0, (float) $cutShortage->json('cut.difference_mxn'));
    }

    public function test_inventory_entry_with_synced_expense_and_tariff_updates(): void
    {
        $prem1000 = AdminProductTariff::where('code', 'PREM-MOL-1000G')->firstOrFail();

        $res = $this->withToken($this->adminToken)->postJson('/api/v1/admin/inventory-panel/entries', [
            'inventory_item_id' => $prem1000->inventory_item_id,
            'quantity' => 10,
            'total_cost_mxn' => 2456.00,
            'also_record_expense' => true,
            'expense_category' => 'cafe',
            'payment_method' => 'transfer',
            'notes' => 'Lote recién empacado',
        ])->assertCreated();

        $this->assertTrue($res->json('expense_created'));
        $this->assertEquals(10.0, (float) $res->json('stock_after'));
        $this->assertDatabaseHas('business_expenses', [
            'id' => $res->json('expense_id'),
            'category' => 'cafe',
            'amount_mxn' => 2456.00,
        ]);

        // Actualizar tarifa y verificar recálculo de costo y margen
        $tariffRes = $this->withToken($this->adminToken)
            ->patchJson("/api/v1/admin/finance/tariffs/{$prem1000->id}", [
                'coffee_cost_mxn' => 180.00,
                'bag_cost_mxn' => 10.00,
                'label_cost_mxn' => 2.50,
                'commission_cost_mxn' => 57.50,
                'public_price_mxn' => 500.00,
            ])
            ->assertOk();

        $this->assertEquals(250.0, (float) $tariffRes->json('tariff.unit_cost_mxn'));
        $this->assertEquals(50.0, (float) $tariffRes->json('tariff.public_margin_percent'));
    }

    public function test_sample_item_is_never_exposed_in_public_storefront_catalog(): void
    {
        $res = $this->getJson('/api/v1/catalog/products')->assertOk();
        $json = json_encode($res->json());

        $this->assertStringNotContainsString('Muestra 170g/250g', (string) $json);
        $this->assertStringNotContainsString('MUESTRA-250G', (string) $json);
    }

    public function test_bank_and_cash_balance_breakdown_and_variable_cost_lots_fifo_and_manual(): void
    {
        // Saldo inicial dividido: $2000 banco + $500 efectivo = $2500
        $this->withToken($this->adminToken)->putJson('/api/v1/admin/finance/opening-balance', [
            'bank_amount_mxn' => 2000.00,
            'cash_amount_mxn' => 500.00,
            'effective_date' => '2026-12-01',
            'notes' => 'Banco + Efectivo inicial',
        ])->assertOk()
            ->assertJsonPath('opening_balance.amount_mxn', 2500)
            ->assertJsonPath('opening_balance.bank_amount_mxn', 2000)
            ->assertJsonPath('opening_balance.cash_amount_mxn', 500);

        $prem1000 = AdminProductTariff::where('code', 'PREM-MOL-1000G')->firstOrFail();

        // Lote 1: 2 bolsas con café a $180/kg -> 180 + 8.20 + 2.50 + 60 = 250.70 c/u
        $lot1Res = $this->withToken($this->adminToken)->postJson('/api/v1/admin/inventory-panel/entries', [
            'inventory_item_id' => $prem1000->inventory_item_id,
            'quantity' => 2,
            'lot_code' => '02122026',
            'coffee_cost_per_kg_mxn' => 180.00,
            'spent_at' => '2026-12-02',
            'also_record_expense' => false,
        ])->assertCreated();
        $this->assertEquals(250.70, (float) $lot1Res->json('unit_cost_mxn'));
        $this->assertEquals('02122026', $lot1Res->json('lot_code'));

        // Lote inválido debe rechazarse con 422
        $this->withToken($this->adminToken)->postJson('/api/v1/admin/inventory-panel/entries', [
            'inventory_item_id' => $prem1000->inventory_item_id,
            'quantity' => 1,
            'lot_code' => 'LOT-ABC',
            'coffee_cost_per_kg_mxn' => 200.00,
            'also_record_expense' => false,
        ])->assertStatus(422);

        // Lote 2 sin lot_code -> autogenera ddmmaaaa desde spent_at (05122026)
        $lot2Res = $this->withToken($this->adminToken)->postJson('/api/v1/admin/inventory-panel/entries', [
            'inventory_item_id' => $prem1000->inventory_item_id,
            'quantity' => 2,
            'coffee_cost_per_kg_mxn' => 240.00,
            'spent_at' => '2026-12-05',
            'also_record_expense' => false,
        ])->assertCreated();
        $this->assertEquals(310.70, (float) $lot2Res->json('unit_cost_mxn'));
        $this->assertEquals('05122026', $lot2Res->json('lot_code'));

        $overview = $this->withToken($this->adminToken)
            ->getJson('/api/v1/admin/inventory-panel/overview')
            ->assertOk();
        $premRow = collect($overview->json('presentations'))->firstWhere('code', 'PREM-MOL-1000G');
        $this->assertCount(2, $premRow['active_lots']);
        $lot2Id = $premRow['active_lots'][1]['id'];

        // Venta 1 (FIFO automático -> toma Lote 1 a $250.70), pagada por transferencia -> sube Banco
        $sale1 = $this->withToken($this->adminToken)->postJson('/api/v1/admin/finance/direct-sales', [
            'sold_at' => '2026-12-06',
            'pricing_tier' => 'public',
            'payment_status' => 'paid',
            'payment_method' => 'transfer',
            'delivery_status' => 'delivered',
            'items' => [['tariff_id' => $prem1000->id, 'quantity' => 1]],
        ])->assertCreated();

        $this->assertEquals('02122026', $sale1->json('sale.items.0.lot_code'));
        $this->assertEquals(250.70, (float) $sale1->json('sale.items.0.unit_cost_mxn'));
        $this->assertEquals(199.30, (float) $sale1->json('sale.gross_profit_mxn')); // 450 - 250.70

        // Venta 2 (Lote 2 elegido manualmente a $310.70), pagada en efectivo -> sube Efectivo
        $sale2 = $this->withToken($this->adminToken)->postJson('/api/v1/admin/finance/direct-sales', [
            'sold_at' => '2026-12-06',
            'pricing_tier' => 'public',
            'payment_status' => 'paid',
            'payment_method' => 'cash',
            'delivery_status' => 'delivered',
            'items' => [['tariff_id' => $prem1000->id, 'quantity' => 1, 'inventory_cost_lot_id' => $lot2Id]],
        ])->assertCreated();

        $this->assertEquals('05122026', $sale2->json('sale.items.0.lot_code'));
        $this->assertEquals(310.70, (float) $sale2->json('sale.items.0.unit_cost_mxn'));
        $this->assertEquals(139.30, (float) $sale2->json('sale.gross_profit_mxn')); // 450 - 310.70

        // Dashboard refleja banco = 2000 + 450 = 2450, efectivo = 500 + 450 = 950, total = 3400
        $dash = $this->withToken($this->adminToken)
            ->getJson('/api/v1/admin/finance/dashboard?period=all')
            ->assertOk();
        $this->assertEquals(2450.0, (float) $dash->json('cash_box.bank_balance_mxn'));
        $this->assertEquals(950.0, (float) $dash->json('cash_box.cash_on_hand_mxn'));
        $this->assertEquals(3400.0, (float) $dash->json('cash_box.expected_cash_mxn'));

        // Ajuste masivo por kilo de la línea Premium ($200/kg -> 1000g: 200, 500g: 100, 250g: 50)
        $this->withToken($this->adminToken)->postJson('/api/v1/admin/finance/tariffs/bulk-coffee-cost', [
            'category_label' => 'Premium',
            'coffee_cost_per_kg_mxn' => 200.00,
        ])->assertOk()->assertJsonPath('updated_count', 3);

        $this->assertEquals(200.0, (float) AdminProductTariff::where('code', 'PREM-MOL-1000G')->value('coffee_cost_mxn'));
        $this->assertEquals(100.0, (float) AdminProductTariff::where('code', 'PREM-MOL-500G')->value('coffee_cost_mxn'));
        $this->assertEquals(50.0, (float) AdminProductTariff::where('code', 'PREM-MOL-250G')->value('coffee_cost_mxn'));
    }

    public function test_production_coffee_lot_calculates_shrinkage_cost_per_kg_and_packs_presentations(): void
    {
        $lotRes = $this->withToken($this->adminToken)->postJson('/api/v1/admin/inventory-panel/lots', [
            'category_label' => 'Premium',
            'received_at' => '2026-12-28',
            'lot_code' => '28122026',
            'green_weight_kg' => 10,
            'roasted_weight_kg' => 7,
            'green_total_cost_mxn' => 1400,
            'extra_cost_mxn' => 200,
            'also_record_expense' => true,
            'payment_method' => 'transfer',
            'notes' => 'Productor Jaltenango',
        ])->assertCreated();

        $lotId = $lotRes->json('lot.id');
        $this->assertEquals(30.0, (float) $lotRes->json('lot.shrinkage_percent'));
        $this->assertEquals(1600.0, (float) $lotRes->json('lot.total_cost_mxn'));
        $this->assertEquals(228.57, (float) $lotRes->json('lot.cost_per_kg_mxn'));
        $this->assertDatabaseHas('business_expenses', [
            'category' => 'cafe',
            'amount_mxn' => 1600.00,
        ]);

        $t1000 = AdminProductTariff::where('code', 'PREM-MOL-1000G')->firstOrFail();
        $t500 = AdminProductTariff::where('code', 'PREM-MOL-500G')->firstOrFail();
        $t250 = AdminProductTariff::where('code', 'PREM-MOL-250G')->firstOrFail();

        // Empacar 3x1000g + 6x500g + 4x250g = 7.0 kg exactos
        $packRes = $this->withToken($this->adminToken)->postJson("/api/v1/admin/inventory-panel/lots/{$lotId}/pack", [
            'packed_at' => '2026-12-28',
            'items' => [
                ['tariff_id' => $t1000->id, 'quantity' => 3],
                ['tariff_id' => $t500->id, 'quantity' => 6],
                ['tariff_id' => $t250->id, 'quantity' => 4],
            ],
        ])->assertCreated();

        $this->assertEquals(7.0, (float) $packRes->json('packed_kg'));
        $this->assertEquals(0.0, (float) $packRes->json('lot.remaining_weight_kg'));

        // Costo esperado 500g = (228.57 * 0.5 = 114.29) + 5.74 + 2.50 + 30.00 = 152.53
        // Venta directa de 1 bolsa 500g -> utilidad real = 245.00 - 152.53 = 92.47
        $saleRes = $this->withToken($this->adminToken)->postJson('/api/v1/admin/finance/direct-sales', [
            'pricing_tier' => 'public',
            'payment_status' => 'paid',
            'payment_method' => 'cash',
            'delivery_status' => 'delivered',
            'items' => [['tariff_id' => $t500->id, 'quantity' => 1]],
        ])->assertCreated();

        $this->assertEquals('28122026', $saleRes->json('sale.items.0.lot_code'));
        $this->assertEquals(152.53, (float) $saleRes->json('sale.items.0.unit_cost_mxn'));
        $this->assertEquals(92.47, (float) $saleRes->json('sale.gross_profit_mxn'));

        // Verificar utilidad estimada y real del lote considerando costos de empaque
        $overview = $this->withToken($this->adminToken)
            ->getJson('/api/v1/admin/inventory-panel/overview')
            ->assertOk();
        $lotRow = collect($overview->json('production_lots'))->firstWhere('id', $lotId);

        // 3 + 6 + 4 = 13 bolsas empacadas
        $this->assertEquals(13, (int) $lotRow['profitability']['packed_bags_count']);
        // Empaque = 3*(8.20+2.50+60) + 6*(5.74+2.50+30) + 4*(5.20+2.50+15) = 212.10 + 229.44 + 90.80 = 532.34
        $this->assertEquals(532.34, (float) $lotRow['profitability']['packaging_cost_mxn']);
        // Venta proyectada público = 3*450 + 6*245 + 4*135 = 1350 + 1470 + 540 = 3360
        $this->assertEquals(3360.0, (float) $lotRow['profitability']['projected_revenue_mxn']);
        // Utilidad real cobrada (1 bolsa de 500g vendida)
        $this->assertEquals(1, (int) $lotRow['profitability']['sold_bags_count']);
        $this->assertEquals(92.47, (float) $lotRow['profitability']['realized_profit_mxn']);
    }

    public function test_online_sales_endpoint_lists_and_filters_store_orders(): void
    {
        $paidOrder = Order::create([
            'order_number' => 'ALT-2026-90001',
            'is_guest_order' => true,
            'guest_name' => 'Ana Compradora',
            'guest_email' => 'ana@online.test',
            'order_type' => OrderTypeEnum::SingleB2C,
            'status' => OrderStatusEnum::PaymentConfirmed,
            'subtotal_mxn' => 450.00,
            'shipping_total_mxn' => 150.00,
            'shipping_tax_mxn' => 24.00,
            'items_tax_total_mxn' => 0.00,
            'discount_total_mxn' => 0.00,
            'grand_total_mxn' => 624.00,
            'shipping_address_snapshot' => ['city' => 'Monterrey', 'state_name' => 'Nuevo León'],
            'paid_at' => now(),
        ]);

        Payment::create([
            'order_id' => $paidOrder->id,
            'gateway' => PaymentGatewayEnum::Stripe,
            'payment_method_type' => PaymentMethodTypeEnum::Card,
            'status' => PaymentStatusEnum::Succeeded,
            'amount_mxn' => 624.00,
            'paid_at' => now(),
        ]);

        Order::create([
            'order_number' => 'ALT-2026-90002',
            'is_guest_order' => true,
            'guest_name' => 'Luis Pendiente',
            'guest_email' => 'luis@online.test',
            'order_type' => OrderTypeEnum::SingleB2C,
            'status' => OrderStatusEnum::PendingPayment,
            'subtotal_mxn' => 250.00,
            'shipping_total_mxn' => 150.00,
            'shipping_tax_mxn' => 24.00,
            'items_tax_total_mxn' => 0.00,
            'discount_total_mxn' => 0.00,
            'grand_total_mxn' => 424.00,
            'shipping_address_snapshot' => ['city' => 'Guadalajara', 'state_name' => 'Jalisco'],
            'paid_at' => null,
        ]);

        $all = $this->withToken($this->adminToken)
            ->getJson('/api/v1/admin/finance/online-sales?period=all')
            ->assertOk();

        $this->assertEquals(2, (int) $all->json('summary.orders_count'));
        $this->assertEquals(1, (int) $all->json('summary.paid_count'));
        $this->assertEquals(624.00, (float) $all->json('summary.paid_total_mxn'));
        $this->assertEquals(1, (int) $all->json('summary.pending_count'));
        $this->assertEquals(424.00, (float) $all->json('summary.pending_total_mxn'));

        $paidOnly = $this->withToken($this->adminToken)
            ->getJson('/api/v1/admin/finance/online-sales?period=all&payment_state=paid&payment_method=card&search=Ana')
            ->assertOk();

        $this->assertCount(1, $paidOnly->json('sales'));
        $this->assertSame($paidOrder->order_number, $paidOnly->json('sales.0.order_number'));
        $this->assertSame('card', $paidOnly->json('sales.0.payment_method'));
        $this->assertSame('Tarjeta', $paidOnly->json('sales.0.payment_method_label'));
    }

    public function test_admin_can_manage_internal_business_assets_and_optional_expense_sync(): void
    {
        // Equipo que ya tenían -> NO crea gasto en finanzas
        $existingRes = $this->withToken($this->adminToken)->postJson('/api/v1/admin/assets', [
            'name' => 'Selladora térmica 30cm',
            'category' => 'empaque_produccion',
            'brand_model' => 'Torrey PFS-300',
            'quantity' => 1,
            'unit_cost_mxn' => 1200.00,
            'acquired_at' => '2026-10-15',
            'status' => 'active',
            'location_or_holder' => 'Taller de empaque',
            'also_record_expense' => false,
        ])->assertCreated();

        $existingId = $existingRes->json('asset.id');
        $this->assertNull($existingRes->json('asset.business_expense_id'));
        $this->assertDatabaseCount('business_expenses', 0);

        // Compra nueva -> SÍ crea gasto en categoría 'equipo'
        $newRes = $this->withToken($this->adminToken)->postJson('/api/v1/admin/assets', [
            'name' => 'Micrófono inalámbrico',
            'category' => 'contenido_foto_video',
            'brand_model' => 'DJI Mic Mini',
            'quantity' => 2,
            'unit_cost_mxn' => 950.00,
            'acquired_at' => '2026-12-29',
            'status' => 'active',
            'location_or_holder' => 'Estudio / Redes',
            'also_record_expense' => true,
            'payment_method' => 'card',
        ])->assertCreated();

        $this->assertEquals(1900.00, (float) $newRes->json('asset.total_cost_mxn'));
        $this->assertNotNull($newRes->json('asset.business_expense_id'));
        $this->assertDatabaseHas('business_expenses', [
            'category' => 'equipo',
            'amount_mxn' => 1900.00,
            'payment_method' => 'card',
        ]);

        // Listado y resumen KPI
        $list = $this->withToken($this->adminToken)
            ->getJson('/api/v1/admin/assets?search=Micrófono')
            ->assertOk();

        $this->assertCount(1, $list->json('assets'));
        $this->assertEquals(3, (int) $list->json('summary.active_units_count'));
        $this->assertEquals(3100.00, (float) $list->json('summary.active_value_mxn'));

        // Actualizar estado a mantenimiento
        $this->withToken($this->adminToken)->patchJson("/api/v1/admin/assets/{$existingId}", [
            'status' => 'maintenance',
            'notes' => 'Cambio de resistencia',
        ])->assertOk()->assertJsonPath('asset.status', 'maintenance');

        // Baja / eliminación (soft delete)
        $this->withToken($this->adminToken)->deleteJson("/api/v1/admin/assets/{$existingId}")
            ->assertOk();
        $this->assertSoftDeleted('business_assets', ['id' => $existingId]);
    }

    public function test_admin_can_update_unpacked_coffee_lot_and_cannot_update_after_packing(): void
    {
        $created = $this->withToken($this->adminToken)->postJson('/api/v1/admin/inventory-panel/lots', [
            'category_label' => 'Premium',
            'received_at' => '2026-12-28',
            'lot_code' => '28122026',
            'green_weight_kg' => 10,
            'roasted_weight_kg' => 7,
            'green_total_cost_mxn' => 1400,
            'extra_cost_mxn' => 200,
            'also_record_expense' => true,
            'payment_method' => 'transfer',
            'notes' => 'Original',
        ])->assertCreated();

        $lotId = (int) $created->json('lot.id');
        $expenseId = (int) $created->json('lot.business_expense_id');
        $this->assertTrue((bool) $created->json('lot.can_edit'));
        $this->assertDatabaseHas('business_expenses', [
            'id' => $expenseId,
            'amount_mxn' => 1600.00,
            'payment_method' => 'transfer',
        ]);

        // Editar lote y actualizar gasto vinculado en sitio (sin duplicar)
        $updated = $this->withToken($this->adminToken)->patchJson("/api/v1/admin/inventory-panel/lots/{$lotId}", [
            'category_label' => 'Premium',
            'received_at' => '2026-12-28',
            'lot_code' => '28122026',
            'green_weight_kg' => 10,
            'roasted_weight_kg' => 8,
            'green_total_cost_mxn' => 1500,
            'extra_cost_mxn' => 300,
            'also_record_expense' => true,
            'payment_method' => 'card',
            'notes' => 'Corregido',
        ])->assertOk();

        $this->assertEquals(8.0, (float) $updated->json('lot.roasted_weight_kg'));
        $this->assertEquals(8.0, (float) $updated->json('lot.remaining_weight_kg'));
        $this->assertEquals(20.0, (float) $updated->json('lot.shrinkage_percent'));
        $this->assertEquals(1800.0, (float) $updated->json('lot.total_cost_mxn'));
        $this->assertEquals(225.0, (float) $updated->json('lot.cost_per_kg_mxn'));
        $this->assertTrue((bool) $updated->json('lot.can_edit'));
        $this->assertSame(1, BusinessExpense::where('category', 'cafe')->count());
        $this->assertDatabaseHas('business_expenses', [
            'id' => $expenseId,
            'amount_mxn' => 1800.00,
            'payment_method' => 'card',
        ]);

        // Desactivar gasto vinculado -> soft delete y business_expense_id null
        $detached = $this->withToken($this->adminToken)->patchJson("/api/v1/admin/inventory-panel/lots/{$lotId}", [
            'category_label' => 'Premium',
            'received_at' => '2026-12-28',
            'lot_code' => '28122026',
            'green_weight_kg' => 10,
            'roasted_weight_kg' => 8,
            'green_total_cost_mxn' => 1500,
            'extra_cost_mxn' => 300,
            'also_record_expense' => false,
            'notes' => 'Sin gasto',
        ])->assertOk();

        $this->assertNull($detached->json('lot.business_expense_id'));
        $this->assertSoftDeleted('business_expenses', ['id' => $expenseId]);

        // Empacar 1 bolsa y verificar que ya no se puede editar
        $t500 = AdminProductTariff::where('code', 'PREM-MOL-500G')->firstOrFail();
        $this->withToken($this->adminToken)->postJson("/api/v1/admin/inventory-panel/lots/{$lotId}/pack", [
            'packed_at' => '2026-12-28',
            'items' => [['tariff_id' => $t500->id, 'quantity' => 1]],
        ])->assertCreated();

        $this->withToken($this->adminToken)->patchJson("/api/v1/admin/inventory-panel/lots/{$lotId}", [
            'category_label' => 'Premium',
            'received_at' => '2026-12-28',
            'lot_code' => '28122026',
            'roasted_weight_kg' => 9,
            'green_total_cost_mxn' => 1600,
        ])->assertStatus(422);
    }
}
