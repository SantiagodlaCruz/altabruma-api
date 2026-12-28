<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\InventoryItemTypeEnum;
use App\Models\AdminProductTariff;
use App\Models\InventoryItem;
use App\Models\OrderSetting;
use App\Models\ProductVariant;
use App\Models\Warehouse;
use Illuminate\Database\Seeder;

class AdminBusinessTariffsSeeder extends Seeder
{
    public function run(): void
    {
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

        $definitions = [
            [
                'code' => 'PREM-MOL-1000G',
                'inventory_code' => 'INV-BAG-PREM-MOL-1000G',
                'sku' => 'ALT-PREM-MOL-1000G',
                'display_name' => 'Café Molido Premium 1000g',
                'category_label' => 'Premium',
                'weight_grams' => 1000,
                'is_sample' => false,
                'coffee_cost_mxn' => 174.90,
                'bag_cost_mxn' => 8.20,
                'label_cost_mxn' => 2.50,
                'commission_cost_mxn' => 60.00,
                'public_price_mxn' => 450.00,
                'wholesale_5kg_price_mxn' => 430.00,
                'wholesale_10kg_price_mxn' => 400.00,
                'wholesale_20kg_price_mxn' => 360.00,
                'reseller_price_mxn' => 350.00,
                'sort_order' => 1,
            ],
            [
                'code' => 'PREM-MOL-500G',
                'inventory_code' => 'INV-BAG-PREM-MOL-500G',
                'sku' => 'ALT-PREM-MOL-500G',
                'display_name' => 'Café Molido Premium 500g',
                'category_label' => 'Premium',
                'weight_grams' => 500,
                'is_sample' => false,
                'coffee_cost_mxn' => 87.45,
                'bag_cost_mxn' => 5.74,
                'label_cost_mxn' => 2.50,
                'commission_cost_mxn' => 30.00,
                'public_price_mxn' => 245.00,
                'wholesale_5kg_price_mxn' => 235.00,
                'wholesale_10kg_price_mxn' => 215.00,
                'wholesale_20kg_price_mxn' => 195.00,
                'reseller_price_mxn' => 180.00,
                'sort_order' => 2,
            ],
            [
                'code' => 'PREM-MOL-250G',
                'inventory_code' => 'INV-BAG-PREM-MOL-250G',
                'sku' => 'ALT-PREM-MOL-250G',
                'display_name' => 'Café Molido Premium 250g',
                'category_label' => 'Premium',
                'weight_grams' => 250,
                'is_sample' => false,
                'coffee_cost_mxn' => 43.73,
                'bag_cost_mxn' => 5.20,
                'label_cost_mxn' => 2.50,
                'commission_cost_mxn' => 15.00,
                'public_price_mxn' => 135.00,
                'wholesale_5kg_price_mxn' => 130.00,
                'wholesale_10kg_price_mxn' => 115.00,
                'wholesale_20kg_price_mxn' => 100.00,
                'reseller_price_mxn' => 100.00,
                'sort_order' => 3,
            ],
            [
                'code' => 'PREM-GRN-1000G',
                'inventory_code' => 'INV-BAG-PREM-GRN-1000G',
                'sku' => 'ALT-PREM-GRN-1000G',
                'display_name' => 'Café Premium en Grano 1000g',
                'category_label' => 'Premium en Grano',
                'weight_grams' => 1000,
                'is_sample' => false,
                'coffee_cost_mxn' => 143.00,
                'bag_cost_mxn' => 8.20,
                'label_cost_mxn' => 2.50,
                'commission_cost_mxn' => 0.00,
                'public_price_mxn' => 435.00,
                'wholesale_5kg_price_mxn' => 415.00,
                'wholesale_10kg_price_mxn' => 385.00,
                'wholesale_20kg_price_mxn' => 345.00,
                'reseller_price_mxn' => 335.00,
                'sort_order' => 4,
            ],
            [
                'code' => 'PREM-GRN-500G',
                'inventory_code' => 'INV-BAG-PREM-GRN-500G',
                'sku' => 'ALT-PREM-GRN-500G',
                'display_name' => 'Café Premium en Grano 500g',
                'category_label' => 'Premium en Grano',
                'weight_grams' => 500,
                'is_sample' => false,
                'coffee_cost_mxn' => 71.50,
                'bag_cost_mxn' => 5.74,
                'label_cost_mxn' => 2.50,
                'commission_cost_mxn' => 0.00,
                'public_price_mxn' => 230.00,
                'wholesale_5kg_price_mxn' => 220.00,
                'wholesale_10kg_price_mxn' => 200.00,
                'wholesale_20kg_price_mxn' => 180.00,
                'reseller_price_mxn' => 165.00,
                'sort_order' => 5,
            ],
            [
                'code' => 'PREM-GRN-250G',
                'inventory_code' => 'INV-BAG-PREM-GRN-250G',
                'sku' => 'ALT-PREM-GRN-250G',
                'display_name' => 'Café Premium en Grano 250g',
                'category_label' => 'Premium en Grano',
                'weight_grams' => 250,
                'is_sample' => false,
                'coffee_cost_mxn' => 35.75,
                'bag_cost_mxn' => 5.20,
                'label_cost_mxn' => 2.50,
                'commission_cost_mxn' => 0.00,
                'public_price_mxn' => 120.00,
                'wholesale_5kg_price_mxn' => 115.00,
                'wholesale_10kg_price_mxn' => 100.00,
                'wholesale_20kg_price_mxn' => 85.00,
                'reseller_price_mxn' => 85.00,
                'sort_order' => 6,
            ],
            [
                'code' => 'TRAD-MOL-1000G',
                'inventory_code' => 'INV-BAG-TRAD-MOL-1000G',
                'sku' => 'ALT-TRAD-MOL-1000G',
                'display_name' => 'Café Tradicional 1000g',
                'category_label' => 'Tradicional',
                'weight_grams' => 1000,
                'is_sample' => false,
                'coffee_cost_mxn' => 95.00,
                'bag_cost_mxn' => 8.20,
                'label_cost_mxn' => 2.50,
                'commission_cost_mxn' => 35.00,
                'public_price_mxn' => 285.00,
                'wholesale_5kg_price_mxn' => 275.00,
                'wholesale_10kg_price_mxn' => 260.00,
                'wholesale_20kg_price_mxn' => 240.00,
                'reseller_price_mxn' => 180.00,
                'sort_order' => 7,
            ],
            [
                'code' => 'TRAD-MOL-500G',
                'inventory_code' => 'INV-BAG-TRAD-MOL-500G',
                'sku' => 'ALT-TRAD-MOL-500G',
                'display_name' => 'Café Tradicional 500g',
                'category_label' => 'Tradicional',
                'weight_grams' => 500,
                'is_sample' => false,
                'coffee_cost_mxn' => 47.50,
                'bag_cost_mxn' => 5.74,
                'label_cost_mxn' => 2.50,
                'commission_cost_mxn' => 20.00,
                'public_price_mxn' => 150.00,
                'wholesale_5kg_price_mxn' => 140.00,
                'wholesale_10kg_price_mxn' => 125.00,
                'wholesale_20kg_price_mxn' => 110.00,
                'reseller_price_mxn' => 105.00,
                'sort_order' => 8,
            ],
            [
                'code' => 'TRAD-MOL-250G',
                'inventory_code' => 'INV-BAG-TRAD-MOL-250G',
                'sku' => 'ALT-TRAD-MOL-250G',
                'display_name' => 'Café Tradicional 250g',
                'category_label' => 'Tradicional',
                'weight_grams' => 250,
                'is_sample' => false,
                'coffee_cost_mxn' => 23.75,
                'bag_cost_mxn' => 5.20,
                'label_cost_mxn' => 2.50,
                'commission_cost_mxn' => 10.00,
                'public_price_mxn' => 85.00,
                'wholesale_5kg_price_mxn' => 80.00,
                'wholesale_10kg_price_mxn' => 75.00,
                'wholesale_20kg_price_mxn' => 70.00,
                'reseller_price_mxn' => 60.00,
                'sort_order' => 9,
            ],
            [
                'code' => 'MUESTRA-250G',
                'inventory_code' => 'INV-BAG-MUESTRA-250G',
                'sku' => null,
                'display_name' => 'Muestra 170g/250g',
                'category_label' => 'Muestra',
                'weight_grams' => 250,
                'is_sample' => true,
                'coffee_cost_mxn' => 43.73,
                'bag_cost_mxn' => 5.20,
                'label_cost_mxn' => 2.50,
                'commission_cost_mxn' => 0.00,
                'public_price_mxn' => 0.00,
                'wholesale_5kg_price_mxn' => 0.00,
                'wholesale_10kg_price_mxn' => 0.00,
                'wholesale_20kg_price_mxn' => 0.00,
                'reseller_price_mxn' => 0.00,
                'sort_order' => 10,
            ],
        ];

        foreach ($definitions as $def) {
            $unitCost = round(
                $def['coffee_cost_mxn'] + $def['bag_cost_mxn'] + $def['label_cost_mxn'] + $def['commission_cost_mxn'],
                2
            );

            $variantId = null;
            if (! empty($def['sku'])) {
                $variantId = ProductVariant::where('sku', $def['sku'])->value('id');
            }

            $inventoryItem = InventoryItem::firstOrCreate(
                ['internal_code' => $def['inventory_code']],
                [
                    'warehouse_id' => $warehouse->id,
                    'name' => $def['display_name'],
                    'item_type' => InventoryItemTypeEnum::PackagedCoffeeBag,
                    'unit_of_measure' => 'units',
                    'stock_on_hand' => 0.000,
                    'stock_reserved' => 0.000,
                    'reorder_threshold' => 5.000,
                    'average_unit_cost_mxn' => $unitCost,
                    'is_active' => true,
                ]
            );

            AdminProductTariff::updateOrCreate(
                ['code' => $def['code']],
                [
                    'product_variant_id' => $variantId,
                    'inventory_item_id' => $inventoryItem->id,
                    'display_name' => $def['display_name'],
                    'category_label' => $def['category_label'],
                    'weight_grams' => $def['weight_grams'],
                    'is_sample' => $def['is_sample'],
                    'coffee_cost_mxn' => $def['coffee_cost_mxn'],
                    'bag_cost_mxn' => $def['bag_cost_mxn'],
                    'label_cost_mxn' => $def['label_cost_mxn'],
                    'commission_cost_mxn' => $def['commission_cost_mxn'],
                    'unit_cost_mxn' => $unitCost,
                    'public_price_mxn' => $def['public_price_mxn'],
                    'wholesale_5kg_price_mxn' => $def['wholesale_5kg_price_mxn'],
                    'wholesale_10kg_price_mxn' => $def['wholesale_10kg_price_mxn'],
                    'wholesale_20kg_price_mxn' => $def['wholesale_20kg_price_mxn'],
                    'reseller_price_mxn' => $def['reseller_price_mxn'],
                    'sort_order' => $def['sort_order'],
                    'is_active' => true,
                ]
            );
        }

        OrderSetting::firstOrCreate(
            ['setting_key' => 'finance_opening_cash_balance'],
            [
                'setting_value' => [
                    'amount_mxn' => 0.00,
                    'effective_date' => now()->toDateString(),
                    'notes' => 'Inicio de caja inicial',
                ],
                'description' => 'Saldo manual de inicio de caja para cortes y balance financiero admin.',
            ]
        );
    }
}
