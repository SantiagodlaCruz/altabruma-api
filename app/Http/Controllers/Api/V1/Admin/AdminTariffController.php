<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminProductTariff;
use App\Models\InventoryCostLot;
use App\Models\OrderSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminTariffController extends Controller
{
    public function index(): JsonResponse
    {
        $tariffs = AdminProductTariff::with(['inventoryItem', 'productVariant', 'activeCostLots'])
            ->orderBy('sort_order')
            ->get()
            ->map(fn (AdminProductTariff $tariff) => $this->transformTariff($tariff))
            ->values();

        return response()->json([
            'tariffs' => $tariffs,
            'storefront_settings' => $this->getStorefrontSettings(),
        ]);
    }

    public function updateStorefrontSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'base_shipping_cost_mxn' => ['required', 'numeric', 'min:0', 'max:5000'],
            'free_shipping_threshold_mxn' => ['required', 'numeric', 'min:0', 'max:50000'],
            'spei_discount_percent' => ['required', 'numeric', 'min:0', 'max:50'],
        ], [
            'base_shipping_cost_mxn.required' => 'Indica el costo base de envío.',
            'free_shipping_threshold_mxn.required' => 'Indica el monto mínimo para envío gratis.',
            'spei_discount_percent.max' => 'El descuento por SPEI no puede exceder el 50%.',
        ]);

        $userId = $request->user()?->id;

        OrderSetting::updateOrCreate(
            ['setting_key' => 'base_shipping_cost_mxn'],
            [
                'setting_value' => ['value' => round((float) $validated['base_shipping_cost_mxn'], 2)],
                'description' => 'Costo estándar de envío nacional con IVA incluido en MXN.',
                'updated_by_user_id' => $userId,
            ]
        );

        OrderSetting::updateOrCreate(
            ['setting_key' => 'free_shipping_threshold_mxn'],
            [
                'setting_value' => ['value' => round((float) $validated['free_shipping_threshold_mxn'], 2)],
                'description' => 'Monto mínimo de compra para envío gratuito nacional en MXN.',
                'updated_by_user_id' => $userId,
            ]
        );

        OrderSetting::updateOrCreate(
            ['setting_key' => 'spei_discount_percent'],
            [
                'setting_value' => ['value' => round((float) $validated['spei_discount_percent'], 2)],
                'description' => 'Porcentaje de descuento incentivo al pagar por transferencia SPEI (0 = desactivado).',
                'updated_by_user_id' => $userId,
            ]
        );

        return response()->json([
            'message' => 'Configuración de envío e incentivo SPEI guardada correctamente.',
            'storefront_settings' => $this->getStorefrontSettings(),
        ]);
    }

    /**
     * @return array{base_shipping_cost_mxn: float, free_shipping_threshold_mxn: float, spei_discount_percent: float}
     */
    private function getStorefrontSettings(): array
    {
        return [
            'base_shipping_cost_mxn' => (float) OrderSetting::get('base_shipping_cost_mxn', 150.00),
            'free_shipping_threshold_mxn' => (float) OrderSetting::get('free_shipping_threshold_mxn', 999.00),
            'spei_discount_percent' => (float) OrderSetting::get('spei_discount_percent', 0.0),
        ];
    }

    public function bulkUpdateCoffeeCost(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category_label' => ['required', 'in:Premium,Premium en Grano,Tradicional'],
            'coffee_cost_per_kg_mxn' => ['required', 'numeric', 'min:0'],
        ]);

        $perKg = (float) $validated['coffee_cost_per_kg_mxn'];
        $tariffs = AdminProductTariff::with('inventoryItem')
            ->where('category_label', $validated['category_label'])
            ->where('is_sample', false)
            ->get();

        foreach ($tariffs as $tariff) {
            $coffeeCost = round($perKg * ($tariff->weight_grams / 1000), 2);
            $unitCost = round(
                $coffeeCost
                + (float) $tariff->bag_cost_mxn
                + (float) $tariff->label_cost_mxn
                + (float) $tariff->commission_cost_mxn,
                2
            );

            $tariff->update([
                'coffee_cost_mxn' => $coffeeCost,
                'unit_cost_mxn' => $unitCost,
            ]);

            if ($tariff->inventoryItem) {
                $tariff->inventoryItem->update(['average_unit_cost_mxn' => $unitCost]);
            }
        }

        return response()->json([
            'message' => "Costo base por kg de {$validated['category_label']} actualizado en {$tariffs->count()} presentaciones.",
            'updated_count' => $tariffs->count(),
        ]);
    }

    public function update(Request $request, AdminProductTariff $tariff): JsonResponse
    {
        $validated = $request->validate([
            'coffee_cost_mxn' => ['sometimes', 'numeric', 'min:0'],
            'bag_cost_mxn' => ['sometimes', 'numeric', 'min:0'],
            'label_cost_mxn' => ['sometimes', 'numeric', 'min:0'],
            'commission_cost_mxn' => ['sometimes', 'numeric', 'min:0'],
            'public_price_mxn' => ['sometimes', 'numeric', 'min:0'],
            'wholesale_5kg_price_mxn' => ['sometimes', 'numeric', 'min:0'],
            'wholesale_10kg_price_mxn' => ['sometimes', 'numeric', 'min:0'],
            'wholesale_20kg_price_mxn' => ['sometimes', 'numeric', 'min:0'],
            'reseller_price_mxn' => ['sometimes', 'numeric', 'min:0'],
            'sync_storefront_price' => ['sometimes', 'boolean'],
        ]);

        $tariff->fill([
            'coffee_cost_mxn' => $validated['coffee_cost_mxn'] ?? $tariff->coffee_cost_mxn,
            'bag_cost_mxn' => $validated['bag_cost_mxn'] ?? $tariff->bag_cost_mxn,
            'label_cost_mxn' => $validated['label_cost_mxn'] ?? $tariff->label_cost_mxn,
            'commission_cost_mxn' => $validated['commission_cost_mxn'] ?? $tariff->commission_cost_mxn,
            'public_price_mxn' => $validated['public_price_mxn'] ?? $tariff->public_price_mxn,
            'wholesale_5kg_price_mxn' => $validated['wholesale_5kg_price_mxn'] ?? $tariff->wholesale_5kg_price_mxn,
            'wholesale_10kg_price_mxn' => $validated['wholesale_10kg_price_mxn'] ?? $tariff->wholesale_10kg_price_mxn,
            'wholesale_20kg_price_mxn' => $validated['wholesale_20kg_price_mxn'] ?? $tariff->wholesale_20kg_price_mxn,
            'reseller_price_mxn' => $validated['reseller_price_mxn'] ?? $tariff->reseller_price_mxn,
        ]);

        $tariff->unit_cost_mxn = round(
            (float) $tariff->coffee_cost_mxn
            + (float) $tariff->bag_cost_mxn
            + (float) $tariff->label_cost_mxn
            + (float) $tariff->commission_cost_mxn,
            2
        );
        $tariff->save();

        if ($tariff->inventoryItem) {
            $tariff->inventoryItem->update([
                'average_unit_cost_mxn' => $tariff->unit_cost_mxn,
            ]);
        }

        if (! empty($validated['sync_storefront_price']) && $tariff->productVariant && ! $tariff->is_sample) {
            $tariff->productVariant->update([
                'base_price_mxn' => $tariff->public_price_mxn,
                'cost_estimate_mxn' => $tariff->unit_cost_mxn,
            ]);
        }

        $tariff->load(['inventoryItem', 'productVariant', 'activeCostLots']);

        return response()->json([
            'message' => 'Costos y tarifas actualizados correctamente.',
            'tariff' => $this->transformTariff($tariff),
        ]);
    }

    private function transformTariff(AdminProductTariff $tariff): array
    {
        $publicPrice = (float) $tariff->public_price_mxn;
        $w5Price = (float) $tariff->wholesale_5kg_price_mxn;
        $w10Price = (float) $tariff->wholesale_10kg_price_mxn;
        $w20Price = (float) $tariff->wholesale_20kg_price_mxn;
        $resellerPrice = (float) $tariff->reseller_price_mxn;

        return [
            'id' => $tariff->id,
            'code' => $tariff->code,
            'product_variant_id' => $tariff->product_variant_id,
            'inventory_item_id' => $tariff->inventory_item_id,
            'display_name' => $tariff->display_name,
            'category_label' => $tariff->category_label,
            'weight_grams' => $tariff->weight_grams,
            'is_sample' => $tariff->is_sample,
            'coffee_cost_mxn' => (float) $tariff->coffee_cost_mxn,
            'coffee_cost_per_kg_mxn' => $tariff->coffee_cost_per_kg,
            'bag_cost_mxn' => (float) $tariff->bag_cost_mxn,
            'label_cost_mxn' => (float) $tariff->label_cost_mxn,
            'commission_cost_mxn' => (float) $tariff->commission_cost_mxn,
            'unit_cost_mxn' => (float) $tariff->unit_cost_mxn,
            'public_price_mxn' => $publicPrice,
            'wholesale_5kg_price_mxn' => $w5Price,
            'wholesale_10kg_price_mxn' => $w10Price,
            'wholesale_20kg_price_mxn' => $w20Price,
            'reseller_price_mxn' => $resellerPrice,
            'public_margin_percent' => $tariff->marginPercent($publicPrice),
            'wholesale_5kg_margin_percent' => $tariff->marginPercent($w5Price),
            'wholesale_10kg_margin_percent' => $tariff->marginPercent($w10Price),
            'wholesale_20kg_margin_percent' => $tariff->marginPercent($w20Price),
            'reseller_margin_percent' => $tariff->marginPercent($resellerPrice),
            'inventory_stock_on_hand' => (float) ($tariff->inventoryItem?->stock_on_hand ?? 0),
            'inventory_available_stock' => (float) ($tariff->inventoryItem?->available_stock ?? 0),
            'active_lots' => $tariff->activeCostLots->map(fn (InventoryCostLot $lot) => [
                'id' => $lot->id,
                'lot_code' => $lot->lot_code,
                'received_at' => $lot->received_at->toDateString(),
                'remaining_quantity' => (float) $lot->remaining_quantity,
                'coffee_cost_per_kg_mxn' => $lot->coffee_cost_per_kg_mxn !== null ? (float) $lot->coffee_cost_per_kg_mxn : null,
                'bag_cost_mxn' => (float) $lot->bag_cost_mxn,
                'label_cost_mxn' => (float) $lot->label_cost_mxn,
                'commission_cost_mxn' => (float) $lot->commission_cost_mxn,
                'unit_cost_mxn' => (float) $lot->unit_cost_mxn,
                'notes' => $lot->notes,
            ])->values(),
        ];
    }
}
