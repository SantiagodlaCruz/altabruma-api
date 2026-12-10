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
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\VariantInventoryRecipe;
use App\Models\Warehouse;
use Illuminate\Database\Seeder;

class AltabrumaCatalogSeeder extends Seeder
{
    public function run(): void
    {
        if (! GrindType::where('code', 'whole_bean')->exists() || ! GrindType::where('code', 'percolator')->exists()) {
            $this->call(GrindTypeSeeder::class);
        }

        // 1. Almacén principal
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

        // 2. Desactivar catálogo demo anterior sin romper llaves foráneas de pedidos previos
        Product::whereIn('slug', [
            'reserva-especial-el-triunfo-chiapas',
            'cafetera-v60-ceramica-blanca-02-hario',
        ])->update(['is_active' => false]);

        ProductVariant::whereIn('sku', [
            'ALT-CHIA-250G-WHL',
            'ALT-CHIA-250G-V60',
            'ACC-V60-02-CER-WHT',
        ])->update(['is_active' => false]);

        // 3. Origen oficial Altabruma
        $origin = CoffeeOrigin::updateOrCreate(
            ['name' => 'Jaltenango, Chiapas — Estricta Altura'],
            [
                'producer_name' => 'Productores Altabruma',
                'country' => 'México',
                'state' => 'Chiapas',
                'municipality' => 'Ángel Albino Corzo (Jaltenango)',
                'altitude_min_masl' => 1300,
                'altitude_max_masl' => 1600,
                'botanical_varieties' => ['100% Arábigo'],
                'process_method' => 'Lavado',
                'harvest_year' => '2025/2026',
                'story_markdown' => 'Café 100% arábigo de estricta altura cultivado en Jaltenango, Chiapas (1,300 – 1,600 msnm), tostado bajo demanda para conservar frescura y perfil en taza.',
                'is_active' => true,
            ]
        );

        // 4. Categorías del catálogo oficial (excluyendo Muestra)
        $categories = [
            'cafe-premium' => Category::updateOrCreate(
                ['slug' => 'cafe-premium'],
                [
                    'name' => 'Premium',
                    'type' => ProductTypeEnum::Coffee,
                    'description' => 'Selección de primera en presentación molida (250 g, 500 g y 1 kg).',
                    'sort_order' => 1,
                    'is_active' => true,
                ]
            ),
            'cafe-premium-en-grano' => Category::updateOrCreate(
                ['slug' => 'cafe-premium-en-grano'],
                [
                    'name' => 'Premium en Grano',
                    'type' => ProductTypeEnum::Coffee,
                    'description' => 'Grano entero de primera para moler al momento (250 g, 500 g y 1 kg).',
                    'sort_order' => 2,
                    'is_active' => true,
                ]
            ),
            'cafe-tradicional' => Category::updateOrCreate(
                ['slug' => 'cafe-tradicional'],
                [
                    'name' => 'Tradicional',
                    'type' => ProductTypeEnum::Coffee,
                    'description' => 'Café molido de consumo diario con carácter equilibrado (250 g, 500 g y 1 kg).',
                    'sort_order' => 3,
                    'is_active' => true,
                ]
            ),
        ];

        // 5. Inventario multinivel y lotes de tostado
        $bulkPremium = InventoryItem::firstOrCreate(
            ['internal_code' => 'INV-RST-ALT-PREM'],
            [
                'warehouse_id' => $warehouse->id,
                'coffee_origin_id' => $origin->id,
                'name' => 'Café Tostado Altabruma Premium Granel',
                'item_type' => InventoryItemTypeEnum::RoastedCoffeeBulk,
                'unit_of_measure' => 'grams',
                'stock_on_hand' => 100000.000,
                'stock_reserved' => 0.000,
                'reorder_threshold' => 15000.000,
                'average_unit_cost_mxn' => 0.2400,
                'is_active' => true,
            ]
        );

        $bulkTradicional = InventoryItem::firstOrCreate(
            ['internal_code' => 'INV-RST-ALT-TRAD'],
            [
                'warehouse_id' => $warehouse->id,
                'coffee_origin_id' => $origin->id,
                'name' => 'Café Tostado Altabruma Tradicional Granel',
                'item_type' => InventoryItemTypeEnum::RoastedCoffeeBulk,
                'unit_of_measure' => 'grams',
                'stock_on_hand' => 100000.000,
                'stock_reserved' => 0.000,
                'reorder_threshold' => 15000.000,
                'average_unit_cost_mxn' => 0.1600,
                'is_active' => true,
            ]
        );

        CoffeeBatch::firstOrCreate(
            ['batch_code' => 'TST-ALT-PREM-2026'],
            [
                'inventory_item_id' => $bulkPremium->id,
                'batch_type' => 'roasted_lot',
                'roast_level' => RoastLevelEnum::Medium,
                'roasted_at' => now()->subDay(),
                'best_before_at' => now()->addMonths(6)->toDateString(),
                'initial_quantity_grams' => 100000.000,
                'remaining_quantity_grams' => 100000.000,
                'green_input_grams' => 118000.000,
                'shrinkage_percent' => 15.25,
                'moisture_percent' => 10.80,
                'roast_profile_notes' => 'Tueste medio balanceado con notas de chocolate, vainilla y frutos cítricos.',
                'is_exhausted' => false,
            ]
        );

        CoffeeBatch::firstOrCreate(
            ['batch_code' => 'TST-ALT-TRAD-2026'],
            [
                'inventory_item_id' => $bulkTradicional->id,
                'batch_type' => 'roasted_lot',
                'roast_level' => RoastLevelEnum::MediumDark,
                'roasted_at' => now()->subDay(),
                'best_before_at' => now()->addMonths(6)->toDateString(),
                'initial_quantity_grams' => 100000.000,
                'remaining_quantity_grams' => 100000.000,
                'green_input_grams' => 120000.000,
                'shrinkage_percent' => 16.67,
                'moisture_percent' => 10.50,
                'roast_profile_notes' => 'Tueste medio oscuro de perfil tradicional, cuerpo intenso y dulzor acaramelado.',
                'is_exhausted' => false,
            ]
        );

        $bagsByWeight = [
            250 => InventoryItem::firstOrCreate(
                ['internal_code' => 'INV-SUP-ALT-BAG-250G'],
                [
                    'warehouse_id' => $warehouse->id,
                    'name' => 'Bolsa Altabruma 250g con Válvula Desgasificadora',
                    'item_type' => InventoryItemTypeEnum::PackagingSupply,
                    'unit_of_measure' => 'units',
                    'stock_on_hand' => 1000.000,
                    'stock_reserved' => 0.000,
                    'reorder_threshold' => 150.000,
                    'average_unit_cost_mxn' => 7.5000,
                    'is_active' => true,
                ]
            ),
            500 => InventoryItem::firstOrCreate(
                ['internal_code' => 'INV-SUP-ALT-BAG-500G'],
                [
                    'warehouse_id' => $warehouse->id,
                    'name' => 'Bolsa Altabruma 500g con Válvula Desgasificadora',
                    'item_type' => InventoryItemTypeEnum::PackagingSupply,
                    'unit_of_measure' => 'units',
                    'stock_on_hand' => 1000.000,
                    'stock_reserved' => 0.000,
                    'reorder_threshold' => 150.000,
                    'average_unit_cost_mxn' => 10.5000,
                    'is_active' => true,
                ]
            ),
            1000 => InventoryItem::firstOrCreate(
                ['internal_code' => 'INV-SUP-ALT-BAG-1000G'],
                [
                    'warehouse_id' => $warehouse->id,
                    'name' => 'Bolsa Altabruma 1 kg con Válvula Desgasificadora',
                    'item_type' => InventoryItemTypeEnum::PackagingSupply,
                    'unit_of_measure' => 'units',
                    'stock_on_hand' => 1000.000,
                    'stock_reserved' => 0.000,
                    'reorder_threshold' => 150.000,
                    'average_unit_cost_mxn' => 14.0000,
                    'is_active' => true,
                ]
            ),
        ];

        $wholeBean = GrindType::where('code', 'whole_bean')->first();
        $groundDefault = GrindType::where('code', 'percolator')->first();

        // 6. Catálogo Público General (3 líneas oficiales, 9 presentaciones)
        $catalogDefinition = [
            [
                'slug' => 'cafe-molido-premium',
                'category_slug' => 'cafe-premium',
                'name' => 'Café Molido Premium',
                'quality_tier' => CoffeeQualityTierEnum::Specialty85Plus,
                'roast_level' => RoastLevelEnum::Medium,
                'tasting_notes' => ['Chocolate', 'Vainilla', 'Frutos Cítricos'],
                'recommended_brew_methods' => ['Cafetera de Filtro', 'Prensa Francesa', 'V60'],
                'short_description' => 'Selección de primera en presentación molida. Café 100% arábigo lavado de Jaltenango, Chiapas.',
                'description' => 'Nuestro café de primera línea recién molido, con acidez cítrica brillante y notas naturales de chocolate y vainilla.',
                'is_featured' => true,
                'bulk_item' => $bulkPremium,
                'grind_type_id' => $groundDefault?->id,
                'variants' => [
                    ['sku' => 'ALT-PREM-MOL-250G', 'weight' => 250, 'label' => 'Bolsa 250g · Molido', 'price' => 135.00, 'shipping_kg' => 0.280],
                    ['sku' => 'ALT-PREM-MOL-500G', 'weight' => 500, 'label' => 'Bolsa 500g · Molido', 'price' => 245.00, 'shipping_kg' => 0.540],
                    ['sku' => 'ALT-PREM-MOL-1000G', 'weight' => 1000, 'label' => 'Bolsa 1 kg (1000g) · Molido', 'price' => 450.00, 'shipping_kg' => 1.060],
                ],
            ],
            [
                'slug' => 'cafe-premium-en-grano',
                'category_slug' => 'cafe-premium-en-grano',
                'name' => 'Café Premium en Grano',
                'quality_tier' => CoffeeQualityTierEnum::Specialty85Plus,
                'roast_level' => RoastLevelEnum::Medium,
                'tasting_notes' => ['Chocolate', 'Vainilla', 'Frutos Cítricos'],
                'recommended_brew_methods' => ['Espresso', 'V60', 'Chemex', 'Prensa Francesa'],
                'short_description' => 'Granos seleccionados de primera sin moler para conservar el aroma intacto hasta tu extracción.',
                'description' => 'Cosecha de estricta altura de Jaltenango, Chiapas en grano entero, ideal para quienes muelen al momento en casa o barra.',
                'is_featured' => true,
                'bulk_item' => $bulkPremium,
                'grind_type_id' => $wholeBean?->id,
                'variants' => [
                    ['sku' => 'ALT-PREM-GRN-250G', 'weight' => 250, 'label' => 'Bolsa 250g · Grano Entero', 'price' => 120.00, 'shipping_kg' => 0.280],
                    ['sku' => 'ALT-PREM-GRN-500G', 'weight' => 500, 'label' => 'Bolsa 500g · Grano Entero', 'price' => 230.00, 'shipping_kg' => 0.540],
                    ['sku' => 'ALT-PREM-GRN-1000G', 'weight' => 1000, 'label' => 'Bolsa 1 kg (1000g) · Grano Entero', 'price' => 435.00, 'shipping_kg' => 1.060],
                ],
            ],
            [
                'slug' => 'cafe-tradicional',
                'category_slug' => 'cafe-tradicional',
                'name' => 'Café Tradicional',
                'quality_tier' => CoffeeQualityTierEnum::GourmetHouse,
                'roast_level' => RoastLevelEnum::MediumDark,
                'tasting_notes' => ['Chocolate', 'Caramelo', 'Cuerpo Intenso'],
                'recommended_brew_methods' => ['Cafetera de Filtro', 'Cafetera Italiana', 'Olla'],
                'short_description' => 'Café molido clásico y accesible para disfrutar todos los días con excelente cuerpo y aroma.',
                'description' => 'Nuestra mezcla tradicional molida, tostada para ofrecer un perfil reconfortante, intenso y rendidor para tu cafetera diaria.',
                'is_featured' => false,
                'bulk_item' => $bulkTradicional,
                'grind_type_id' => $groundDefault?->id,
                'variants' => [
                    ['sku' => 'ALT-TRAD-MOL-250G', 'weight' => 250, 'label' => 'Bolsa 250g · Molido', 'price' => 85.00, 'shipping_kg' => 0.280],
                    ['sku' => 'ALT-TRAD-MOL-500G', 'weight' => 500, 'label' => 'Bolsa 500g · Molido', 'price' => 150.00, 'shipping_kg' => 0.540],
                    ['sku' => 'ALT-TRAD-MOL-1000G', 'weight' => 1000, 'label' => 'Bolsa 1 kg (1000g) · Molido', 'price' => 285.00, 'shipping_kg' => 1.060],
                ],
            ],
        ];

        foreach ($catalogDefinition as $productData) {
            $product = Product::updateOrCreate(
                ['slug' => $productData['slug']],
                [
                    'coffee_origin_id' => $origin->id,
                    'name' => $productData['name'],
                    'product_type' => ProductTypeEnum::Coffee,
                    'quality_tier' => $productData['quality_tier'],
                    'sca_score' => null,
                    'roast_level' => $productData['roast_level'],
                    'tasting_notes' => $productData['tasting_notes'],
                    'recommended_brew_methods' => $productData['recommended_brew_methods'],
                    'short_description' => $productData['short_description'],
                    'description' => $productData['description'],
                    'tax_rate' => 0.00,
                    'sat_product_code' => '50201706',
                    'allow_subscription' => true,
                    'subscription_discount_percent' => 10.00,
                    'is_featured' => $productData['is_featured'],
                    'is_wholesale_only' => false,
                    'is_active' => true,
                ]
            );

            $product->categories()->sync([$categories[$productData['category_slug']]->id]);

            foreach ($productData['variants'] as $variantDef) {
                $variant = ProductVariant::updateOrCreate(
                    ['sku' => $variantDef['sku']],
                    [
                        'product_id' => $product->id,
                        'grind_type_id' => $productData['grind_type_id'],
                        'weight_grams' => (float) $variantDef['weight'],
                        'presentation_label' => $variantDef['label'],
                        'fulfillment_mode' => FulfillmentModeEnum::OnDemandFromBulk,
                        'base_price_mxn' => $variantDef['price'],
                        'compare_at_price_mxn' => null,
                        'cost_estimate_mxn' => round($variantDef['price'] * 0.45, 2),
                        'shipping_weight_kg' => $variantDef['shipping_kg'],
                        'length_cm' => 16.00,
                        'width_cm' => 9.00,
                        'height_cm' => 24.00,
                        'is_active' => true,
                    ]
                );

                VariantInventoryRecipe::updateOrCreate(
                    [
                        'product_variant_id' => $variant->id,
                        'inventory_item_id' => $productData['bulk_item']->id,
                    ],
                    ['quantity_required' => (float) $variantDef['weight']]
                );

                VariantInventoryRecipe::updateOrCreate(
                    [
                        'product_variant_id' => $variant->id,
                        'inventory_item_id' => $bagsByWeight[$variantDef['weight']]->id,
                    ],
                    ['quantity_required' => 1.000]
                );
            }
        }
    }
}
