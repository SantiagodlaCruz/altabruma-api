<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Inventory\CommitOrderStockAction;
use App\Actions\Inventory\PackageBulkCoffeeAction;
use App\Actions\Inventory\RecordRoastBatchAction;
use App\Actions\Inventory\ReserveOrderStockAction;
use App\DTOs\Inventory\RoastBatchDTO;
use App\Enums\FulfillmentModeEnum;
use App\Enums\InventoryItemTypeEnum;
use App\Enums\RoastLevelEnum;
use App\Exceptions\InsufficientCoffeeStockException;
use App\Models\CoffeeBatch;
use App\Models\InventoryItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PriceList;
use App\Models\PriceListVariantTier;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Catalog\PricingService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryAndCatalogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_can_calculate_b2c_and_b2b_wholesale_pricing_tiers(): void
    {
        $variant = ProductVariant::where('sku', 'ALT-CHIA-250G-WHL')->firstOrFail();
        $pricingService = app(PricingService::class);

        // 1. Cliente B2C normal (precio base $220)
        $b2cPrice = $pricingService->resolveVariantPrice($variant, null, 1);
        $this->assertEquals(220.00, $b2cPrice['unit_price_mxn']);
        $this->assertFalse($b2cPrice['is_b2b_price']);

        // 2. Cliente Mayorista B2B comprando 5 unidades (aplica 15% de descuento global de lista)
        $priceList = PriceList::where('code', 'B2B-CAFE-TIER1')->firstOrFail();
        $wholesaleUser = User::factory()->create([
            'price_list_id' => $priceList->id,
            'wholesale_approved_at' => now(),
        ]);

        $b2bPriceTierBelow = $pricingService->resolveVariantPrice($variant, $wholesaleUser, 5);
        $this->assertTrue($b2bPriceTierBelow['is_b2b_price']);
        $this->assertEquals(187.00, $b2bPriceTierBelow['unit_price_mxn']); // 220 - 15% = 187.00

        // 3. Cliente Mayorista B2B comprando 12 unidades (aplica escala fija a $170)
        $b2bPriceTierAbove = $pricingService->resolveVariantPrice($variant, $wholesaleUser, 12);
        $this->assertTrue($b2bPriceTierAbove['is_b2b_price']);
        $this->assertEquals(170.00, $b2bPriceTierAbove['unit_price_mxn']);
        $this->assertEquals(2040.00, $b2bPriceTierAbove['total_price_mxn']); // 170 * 12
    }

    public function test_record_roast_batch_calculates_shrinkage_and_updates_inventory_movements(): void
    {
        $greenItem = InventoryItem::where('item_type', InventoryItemTypeEnum::GreenCoffeeBulk)->firstOrFail();
        $roastedItem = InventoryItem::where('item_type', InventoryItemTypeEnum::RoastedCoffeeBulk)->firstOrFail();

        $initialGreenStock = (float) $greenItem->stock_on_hand;
        $initialRoastedStock = (float) $roastedItem->stock_on_hand;

        $action = app(RecordRoastBatchAction::class);

        $dto = new RoastBatchDTO(
            greenInventoryItemId: $greenItem->id,
            roastedInventoryItemId: $roastedItem->id,
            parentGreenBatchId: null,
            batchCode: 'TST-TEST-001',
            roastLevel: RoastLevelEnum::Medium,
            greenInputGrams: 20000.00,
            roastedOutputGrams: 17000.00,
            moisturePercent: 11.2,
            roastProfileNotes: 'Prueba de tueste controlada',
        );

        $batch = $action->execute($dto);

        // Verificaciones
        $this->assertInstanceOf(CoffeeBatch::class, $batch);
        $this->assertEquals(15.00, (float) $batch->shrinkage_percent); // (20,000 - 17,000)/20,000 = 15%
        $this->assertEquals(17000.00, (float) $batch->remaining_quantity_grams);

        $greenItem->refresh();
        $roastedItem->refresh();

        $this->assertEquals($initialGreenStock - 20000.00, (float) $greenItem->stock_on_hand);
        $this->assertEquals($initialRoastedStock + 17000.00, (float) $roastedItem->stock_on_hand);

        // Auditoría Kardex
        $this->assertDatabaseHas('inventory_movements', [
            'inventory_item_id' => $greenItem->id,
            'quantity_delta' => -20000.00,
        ]);
        $this->assertDatabaseHas('inventory_movements', [
            'inventory_item_id' => $roastedItem->id,
            'quantity_delta' => 17000.00,
        ]);
    }

    public function test_package_bulk_coffee_action_consumes_bulk_and_supplies(): void
    {
        $roastedItem = InventoryItem::where('internal_code', 'INV-RST-CHIA-MED')->firstOrFail();
        $supplyItem = InventoryItem::where('internal_code', 'INV-SUP-BAG-250G')->firstOrFail();
        $packagedBag = InventoryItem::where('internal_code', 'INV-PKG-CHIA-250G-WHL')->firstOrFail();

        $action = app(PackageBulkCoffeeAction::class);

        // Empacar 10 bolsas de 250g (consume 2,500g de café tostado y 10 bolsas kraft)
        $result = $action->execute(
            bulkInventoryItemId: $roastedItem->id,
            packagingSupplyItemId: $supplyItem->id,
            packagedBagItemId: $packagedBag->id,
            bagsToPackage: 10,
            gramsPerBag: 250.00
        );

        $this->assertEquals(10, $result['bags_packaged']);
        $this->assertEquals(2500.00, $result['bulk_consumed_grams']);

        $packagedBag->refresh();
        $this->assertEquals(50.00, (float) $packagedBag->stock_on_hand); // 40 iniciales + 10
    }

    public function test_reserve_and_commit_order_stock_cycle(): void
    {
        $order = Order::create([
            'order_number' => 'CAF-2026-TEST-01',
            'subtotal_mxn' => 440.00,
            'grand_total_mxn' => 440.00,
            'shipping_address_snapshot' => ['city' => 'Tuxtla'],
        ]);

        $variantOnDemand = ProductVariant::where('sku', 'ALT-CHIA-250G-V60')->firstOrFail(); // Bajo demanda (250g granel + 1 bolsa)

        $orderItem = OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $variantOnDemand->product_id,
            'product_variant_id' => $variantOnDemand->id,
            'sku_snapshot' => $variantOnDemand->sku,
            'product_name_snapshot' => $variantOnDemand->product->name,
            'variant_label_snapshot' => $variantOnDemand->presentation_label,
            'fulfillment_mode_snapshot' => FulfillmentModeEnum::OnDemandFromBulk,
            'quantity' => 2, // Requiere 500g de café granel y 2 bolsas kraft
            'unit_price_mxn' => 220.00,
            'line_total_mxn' => 440.00,
        ]);

        $roastedItem = InventoryItem::where('internal_code', 'INV-RST-CHIA-MED')->firstOrFail();
        $supplyItem = InventoryItem::where('internal_code', 'INV-SUP-BAG-250G')->firstOrFail();

        $initialReservedBulk = (float) $roastedItem->stock_reserved;

        // 1. Reservar stock
        app(ReserveOrderStockAction::class)->execute($order);

        $roastedItem->refresh();
        $supplyItem->refresh();

        $this->assertEquals($initialReservedBulk + 500.00, (float) $roastedItem->stock_reserved);
        $this->assertEquals(2.00, (float) $supplyItem->stock_reserved);

        // 2. Comprometer stock (tras confirmación de pago)
        $bulkOnHandBefore = (float) $roastedItem->stock_on_hand;
        app(CommitOrderStockAction::class)->execute($order);

        $roastedItem->refresh();
        $this->assertEquals($initialReservedBulk, (float) $roastedItem->stock_reserved); // Se liberó de reservado
        $this->assertEquals($bulkOnHandBefore - 500.00, (float) $roastedItem->stock_on_hand); // Se descontó físico

        $orderItem->refresh();
        $this->assertNotNull($orderItem->assigned_coffee_batch_id); // Asignó el lote FEFO
    }

    public function test_can_query_storefront_products_with_filters(): void
    {
        $response = $this->getJson('/api/v1/catalog/products?type=coffee');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    '*' => ['id', 'name', 'slug', 'product_type', 'variants', 'origin'],
                ],
            ]);

        $productSlug = 'reserva-especial-el-triunfo-chiapas';
        $detailResponse = $this->getJson("/api/v1/catalog/products/{$productSlug}");

        $detailResponse->assertStatus(200)
            ->assertJsonPath('product.slug', $productSlug);

        $this->assertEquals(0.0, (float) $detailResponse->json('product.tax_rate'));
    }

    public function test_admin_can_record_roast_batch_via_api(): void
    {
        $admin = User::where('email', 'admin@altabruma.mx')->firstOrFail();
        $greenItem = InventoryItem::where('item_type', InventoryItemTypeEnum::GreenCoffeeBulk)->firstOrFail();
        $roastedItem = InventoryItem::where('item_type', InventoryItemTypeEnum::RoastedCoffeeBulk)->firstOrFail();

        $response = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/inventory/roast-batches', [
            'green_inventory_item_id' => $greenItem->id,
            'roasted_inventory_item_id' => $roastedItem->id,
            'batch_code' => 'TST-API-2026-X1',
            'roast_level' => 'medium_light',
            'green_input_grams' => 15000,
            'roasted_output_grams' => 12750, // 15% merma
            'moisture_percent' => 10.5,
            'roast_profile_notes' => 'Registro vía API endpoint',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('batch.batch_code', 'TST-API-2026-X1');

        $this->assertEquals(15.0, (float) $response->json('batch.shrinkage_percent'));
    }
}
