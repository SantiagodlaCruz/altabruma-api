<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\CoffeeQualityTierEnum;
use App\Enums\FulfillmentModeEnum;
use App\Enums\InventoryItemTypeEnum;
use App\Enums\ProductTypeEnum;
use App\Enums\RoastLevelEnum;
use App\Models\Category;
use App\Models\CoffeeBatch;
use App\Models\CoffeeOrigin;
use App\Models\GrindType;
use App\Models\InventoryItem;
use App\Models\PriceList;
use App\Models\PriceListVariantTier;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\VariantInventoryRecipe;
use App\Models\Warehouse;
use Illuminate\Database\Seeder;

class DemoSpecialtyCoffeeSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Almacén Central de Tueste y Despacho
        $warehouse = Warehouse::firstOrCreate(
            ['code' => 'WAREHOUSE-01'],
            [
                'name' => 'Planta Tostadora Altabruma (Chiapas)',
                'address_json' => [
                    'street' => 'Carretera a Villaflores Km 4.5',
                    'city' => 'Tuxtla Gutiérrez',
                    'state' => 'Chiapas',
                    'postal_code' => '29000',
                    'country' => 'MX',
                ],
                'is_default' => true,
                'is_active' => true,
            ]
        );

        // 2. Orígenes Cafetaleros
        $chiapasOrigin = CoffeeOrigin::firstOrCreate(
            ['name' => 'Finca El Triunfo (Reserva de la Biósfera)'],
            [
                'producer_name' => 'Familia Morales Coutiño',
                'country' => 'México',
                'state' => 'Chiapas',
                'municipality' => 'Ángel Albino Corzo',
                'altitude_min_masl' => 1450,
                'altitude_max_masl' => 1700,
                'botanical_varieties' => ['Typica', 'Bourbon', 'Maragogipe'],
                'process_method' => 'Lavado Tradicional con Fermentación Prolongada',
                'harvest_year' => '2025/2026',
                'story_markdown' => 'Café cultivado en la zona de amortiguamiento de la Reserva El Triunfo bajo sombra de bosque de niebla.',
                'is_active' => true,
            ]
        );

        $oaxacaOrigin = CoffeeOrigin::firstOrCreate(
            ['name' => 'Pluma Hidalgo Tradición'],
            [
                'producer_name' => 'Cooperativa Cafetaleros de la Sierra Sur',
                'country' => 'México',
                'state' => 'Oaxaca',
                'municipality' => 'Pluma Hidalgo',
                'altitude_min_masl' => 1350,
                'altitude_max_masl' => 1600,
                'botanical_varieties' => ['Pluma Hidalgo', 'Geisha'],
                'process_method' => 'Honey Amarillo',
                'harvest_year' => '2025/2026',
                'story_markdown' => 'Café histórico con notas acarameladas y aroma floral proveniente de la mística Sierra Madre del Sur.',
                'is_active' => true,
            ]
        );

        // 3. Categorías
        $catCoffee = Category::firstOrCreate(['slug' => 'cafe-especialidad'], [
            'name' => 'Café de Especialidad',
            'type' => ProductTypeEnum::Coffee,
            'is_active' => true,
        ]);

        $catAccessories = Category::firstOrCreate(['slug' => 'accesorios-y-metodos'], [
            'name' => 'Accesorios y Métodos de Extracción',
            'type' => ProductTypeEnum::Accessory,
            'is_active' => true,
        ]);

        // 4. Ítems de Inventario Multi-Nivel
        // 4.1 Café Verde a granel (g)
        $greenCoffeeItem = InventoryItem::firstOrCreate(
            ['internal_code' => 'INV-GRN-CHIA-01'],
            [
                'warehouse_id' => $warehouse->id,
                'coffee_origin_id' => $chiapasOrigin->id,
                'name' => 'Café Verde Chiapas El Triunfo Lote 2026',
                'item_type' => InventoryItemTypeEnum::GreenCoffeeBulk,
                'unit_of_measure' => 'grams',
                'stock_on_hand' => 150000.000, // 150 kg en gramos
                'stock_reserved' => 0.000,
                'reorder_threshold' => 30000.000,
                'average_unit_cost_mxn' => 0.1800, // $180 MXN / kg
                'is_active' => true,
            ]
        );

        // 4.2 Café Tostado a granel (g)
        $roastedCoffeeItem = InventoryItem::firstOrCreate(
            ['internal_code' => 'INV-RST-CHIA-MED'],
            [
                'warehouse_id' => $warehouse->id,
                'coffee_origin_id' => $chiapasOrigin->id,
                'name' => 'Café Tostado Chiapas Reserva 87pts Granel (Tueste Medio)',
                'item_type' => InventoryItemTypeEnum::RoastedCoffeeBulk,
                'unit_of_measure' => 'grams',
                'stock_on_hand' => 35000.000, // 35 kg en gramos
                'stock_reserved' => 0.000,
                'reorder_threshold' => 10000.000,
                'average_unit_cost_mxn' => 0.2800,
                'is_active' => true,
            ]
        );

        // 4.3 Insumo de Empaque
        $packagingBagItem = InventoryItem::firstOrCreate(
            ['internal_code' => 'INV-SUP-BAG-250G'],
            [
                'warehouse_id' => $warehouse->id,
                'name' => 'Bolsa Kraft 250g con Válvula Desgasificadora y Zipper',
                'item_type' => InventoryItemTypeEnum::PackagingSupply,
                'unit_of_measure' => 'units',
                'stock_on_hand' => 800.000,
                'stock_reserved' => 0.000,
                'reorder_threshold' => 150.000,
                'average_unit_cost_mxn' => 7.5000,
                'is_active' => true,
            ]
        );

        // 4.4 Producto Terminado Pre-Empacado (Bolsas 250g)
        $prepackedBagItem = InventoryItem::firstOrCreate(
            ['internal_code' => 'INV-PKG-CHIA-250G-WHL'],
            [
                'warehouse_id' => $warehouse->id,
                'coffee_origin_id' => $chiapasOrigin->id,
                'name' => 'Bolsa 250g Café Chiapas El Triunfo Grano Entero (Terminado)',
                'item_type' => InventoryItemTypeEnum::PackagedCoffeeBag,
                'unit_of_measure' => 'units',
                'stock_on_hand' => 40.000,
                'stock_reserved' => 0.000,
                'reorder_threshold' => 10.000,
                'average_unit_cost_mxn' => 77.5000,
                'is_active' => true,
            ]
        );

        // 4.5 Accesorio (Cafetera V60 Cerámica)
        $accessoryItem = InventoryItem::firstOrCreate(
            ['internal_code' => 'INV-ACC-V60-02-WHT'],
            [
                'warehouse_id' => $warehouse->id,
                'name' => 'Cafetera V60 Cerámica Blanca Tamaño 02 Hario',
                'item_type' => InventoryItemTypeEnum::AccessoryUnit,
                'unit_of_measure' => 'units',
                'stock_on_hand' => 25.000,
                'stock_reserved' => 0.000,
                'reorder_threshold' => 5.000,
                'average_unit_cost_mxn' => 380.0000,
                'is_active' => true,
            ]
        );

        // 5. Lote de Tostado con Trazabilidad y Merma
        $batch = CoffeeBatch::firstOrCreate(
            ['batch_code' => 'TST-20261101-01'],
            [
                'inventory_item_id' => $roastedCoffeeItem->id,
                'batch_type' => 'roasted_lot',
                'roast_level' => RoastLevelEnum::Medium,
                'roasted_at' => now()->subDays(2),
                'best_before_at' => now()->addMonths(6)->toDateString(),
                'initial_quantity_grams' => 17000.000,
                'remaining_quantity_grams' => 17000.000,
                'green_input_grams' => 20000.000,
                'shrinkage_percent' => 15.00, // (20,000 - 17,000)/20,000 * 100
                'moisture_percent' => 10.80,
                'roast_profile_notes' => 'Curva de tueste medio balanceada, resaltando notas a chocolate de metate y miel de azahar.',
                'is_exhausted' => false,
            ]
        );

        // 6. Productos Vendibles en Storefront
        // 6.1 Café de Especialidad Chiapas (Tasa 0% IVA)
        $coffeeProduct = Product::firstOrCreate(
            ['slug' => 'reserva-especial-el-triunfo-chiapas'],
            [
                'coffee_origin_id' => $chiapasOrigin->id,
                'name' => 'Reserva Especial El Triunfo Chiapas 87pts',
                'product_type' => ProductTypeEnum::Coffee,
                'quality_tier' => CoffeeQualityTierEnum::Specialty85Plus,
                'sca_score' => 87.25,
                'roast_level' => RoastLevelEnum::Medium,
                'tasting_notes' => ['Chocolate Amargo', 'Miel de Azahar', 'Mandarina', 'Panela'],
                'recommended_brew_methods' => ['V60', 'Chemex', 'AeroPress'],
                'short_description' => 'Un café de altura sublime cosechado a mano en el corazón de la Reserva El Triunfo.',
                'description' => 'Disfruta de una taza compleja, de cuerpo sedoso y acidez cítrica brillante propia de los cafés de estricta altura de Chiapas.',
                'tax_rate' => 0.00, // Tasa 0% IVA para café puro
                'sat_product_code' => '50201706',
                'allow_subscription' => true,
                'subscription_discount_percent' => 10.00,
                'is_featured' => true,
                'is_active' => true,
            ]
        );
        $coffeeProduct->categories()->sync([$catCoffee->id]);

        // Moliendas
        $wholeBean = GrindType::where('code', 'whole_bean')->first();
        $v60Grind = GrindType::where('code', 'v60')->first();

        // 6.2 Variante 1: 250g Grano Entero (Modo PRE_PACKED: Descuenta directamente bolsa terminada)
        $variantPrepacked = ProductVariant::firstOrCreate(
            ['sku' => 'ALT-CHIA-250G-WHL'],
            [
                'product_id' => $coffeeProduct->id,
                'grind_type_id' => $wholeBean?->id,
                'weight_grams' => 250.00,
                'presentation_label' => 'Bolsa 250g - Grano Entero',
                'fulfillment_mode' => FulfillmentModeEnum::PrePacked,
                'base_price_mxn' => 220.00,
                'compare_at_price_mxn' => 245.00,
                'cost_estimate_mxn' => 77.50,
                'shipping_weight_kg' => 0.280,
                'length_cm' => 15.00,
                'width_cm' => 8.00,
                'height_cm' => 22.00,
                'is_active' => true,
            ]
        );

        // Receta para variante pre-empacada: 1 unidad de bolsa terminada
        VariantInventoryRecipe::firstOrCreate([
            'product_variant_id' => $variantPrepacked->id,
            'inventory_item_id' => $prepackedBagItem->id,
        ], ['quantity_required' => 1.000]);

        // 6.3 Variante 2: 250g Molido V60 (Modo ON_DEMAND_FROM_BULK: Descuenta granel tostado + insumo)
        $variantOnDemand = ProductVariant::firstOrCreate(
            ['sku' => 'ALT-CHIA-250G-V60'],
            [
                'product_id' => $coffeeProduct->id,
                'grind_type_id' => $v60Grind?->id,
                'weight_grams' => 250.00,
                'presentation_label' => 'Bolsa 250g - Molienda V60',
                'fulfillment_mode' => FulfillmentModeEnum::OnDemandFromBulk,
                'base_price_mxn' => 220.00,
                'shipping_weight_kg' => 0.280,
                'length_cm' => 15.00,
                'width_cm' => 8.00,
                'height_cm' => 22.00,
                'is_active' => true,
            ]
        );

        // Receta para variante bajo demanda: 250g café tostado a granel + 1 bolsa kraft con válvula
        VariantInventoryRecipe::firstOrCreate([
            'product_variant_id' => $variantOnDemand->id,
            'inventory_item_id' => $roastedCoffeeItem->id,
        ], ['quantity_required' => 250.000]);

        VariantInventoryRecipe::firstOrCreate([
            'product_variant_id' => $variantOnDemand->id,
            'inventory_item_id' => $packagingBagItem->id,
        ], ['quantity_required' => 1.000]);

        // 6.4 Producto Accesorio: Cafetera V60 Cerámica (Tasa 16% IVA)
        $v60Product = Product::firstOrCreate(
            ['slug' => 'cafetera-v60-ceramica-blanca-02-hario'],
            [
                'name' => 'Cafetera V60 Cerámica Blanca 02 Hario',
                'product_type' => ProductTypeEnum::Accessory,
                'short_description' => 'El cono de goteo más famoso del mundo del barismo profesional.',
                'description' => 'Diseñado en Japón por Hario, su espiral interna maximiza el flujo del agua para extracciones nítidas.',
                'tax_rate' => 16.00, // Tasa 16% IVA para accesorios
                'sat_product_code' => '48101700',
                'allow_subscription' => false,
                'is_active' => true,
            ]
        );
        $v60Product->categories()->sync([$catAccessories->id]);

        $v60Variant = ProductVariant::firstOrCreate(
            ['sku' => 'ACC-V60-02-CER-WHT'],
            [
                'product_id' => $v60Product->id,
                'presentation_label' => 'V60 Cerámica 02 Blanca',
                'fulfillment_mode' => FulfillmentModeEnum::PrePacked,
                'base_price_mxn' => 690.00,
                'shipping_weight_kg' => 0.550,
                'length_cm' => 14.00,
                'width_cm' => 14.00,
                'height_cm' => 12.00,
                'is_active' => true,
            ]
        );

        VariantInventoryRecipe::firstOrCreate([
            'product_variant_id' => $v60Variant->id,
            'inventory_item_id' => $accessoryItem->id,
        ], ['quantity_required' => 1.000]);

        // 7. Lista de Precios Mayorista B2B (Cafeterías)
        $wholesalePriceList = PriceList::firstOrCreate(
            ['code' => 'B2B-CAFE-TIER1'],
            [
                'name' => 'Mayorista Cafeterías Nivel 1',
                'global_discount_percent' => 15.00,
                'min_order_total_mxn' => 3000.00,
                'min_order_weight_kg' => 5.00,
                'is_active' => true,
            ]
        );

        // Escala de precios por volumen para el café en grano
        PriceListVariantTier::firstOrCreate([
            'price_list_id' => $wholesalePriceList->id,
            'product_variant_id' => $variantPrepacked->id,
            'min_quantity' => 12,
        ], ['fixed_unit_price_mxn' => 170.00]); // De $220 a $170 a partir de 12 bolsas
    }
}

