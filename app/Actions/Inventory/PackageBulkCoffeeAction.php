<?php

declare(strict_types=1);

namespace App\Actions\Inventory;

use App\Enums\InventoryItemTypeEnum;
use App\Enums\InventoryMovementTypeEnum;
use App\Exceptions\InsufficientCoffeeStockException;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use Illuminate\Support\Facades\DB;

class PackageBulkCoffeeAction
{
    public function execute(
        int $bulkInventoryItemId,
        int $packagingSupplyItemId,
        int $packagedBagItemId,
        int $bagsToPackage,
        float $gramsPerBag,
        ?int $userId = null
    ): array {
        return DB::transaction(function () use (
            $bulkInventoryItemId,
            $packagingSupplyItemId,
            $packagedBagItemId,
            $bagsToPackage,
            $gramsPerBag,
            $userId
        ) {
            $requiredBulkGrams = $bagsToPackage * $gramsPerBag;

            // 1. Bloqueo pesimista del café a granel
            $bulkItem = InventoryItem::where('id', $bulkInventoryItemId)->lockForUpdate()->firstOrFail();
            if ($bulkItem->available_stock < $requiredBulkGrams) {
                throw new InsufficientCoffeeStockException(
                    "Stock a granel insuficiente. Disponible: {$bulkItem->available_stock}g, Requerido: {$requiredBulkGrams}g."
                );
            }

            // 2. Bloqueo pesimista del insumo de empaque
            $supplyItem = InventoryItem::where('id', $packagingSupplyItemId)->lockForUpdate()->firstOrFail();
            if ($supplyItem->available_stock < $bagsToPackage) {
                throw new InsufficientCoffeeStockException(
                    "Insumos de empaque insuficientes. Disponibles: {$supplyItem->available_stock}, Requeridos: {$bagsToPackage} bolsas."
                );
            }

            // 3. Bloqueo del ítem empacado final
            $bagItem = InventoryItem::where('id', $packagedBagItemId)->lockForUpdate()->firstOrFail();

            // 4. Descontar café a granel
            $bulkBefore = (float) $bulkItem->stock_on_hand;
            $bulkAfter = $bulkBefore - $requiredBulkGrams;
            $bulkItem->update(['stock_on_hand' => $bulkAfter]);

            InventoryMovement::create([
                'inventory_item_id' => $bulkItem->id,
                'movement_type' => InventoryMovementTypeEnum::PrepackBulkConsumption,
                'quantity_delta' => -$requiredBulkGrams,
                'stock_before' => $bulkBefore,
                'stock_after' => $bulkAfter,
                'unit_cost_mxn' => $bulkItem->average_unit_cost_mxn,
                'notes' => "Consumo de granel para pre-empaque de {$bagsToPackage} bolsas de {$gramsPerBag}g",
                'created_by_user_id' => $userId,
            ]);

            // 5. Descontar insumos de empaque
            $supplyBefore = (float) $supplyItem->stock_on_hand;
            $supplyAfter = $supplyBefore - $bagsToPackage;
            $supplyItem->update(['stock_on_hand' => $supplyAfter]);

            InventoryMovement::create([
                'inventory_item_id' => $supplyItem->id,
                'movement_type' => InventoryMovementTypeEnum::PrepackBulkConsumption,
                'quantity_delta' => -$bagsToPackage,
                'stock_before' => $supplyBefore,
                'stock_after' => $supplyAfter,
                'unit_cost_mxn' => $supplyItem->average_unit_cost_mxn,
                'notes' => "Consumo de {$bagsToPackage} bolsas/empaques",
                'created_by_user_id' => $userId,
            ]);

            // 6. Incrementar bolsas terminadas
            $bagBefore = (float) $bagItem->stock_on_hand;
            $bagAfter = $bagBefore + $bagsToPackage;
            
            // Costo unitario = (gramos * costo gramo) + costo bolsa
            $bagUnitCost = ($gramsPerBag * (float) $bulkItem->average_unit_cost_mxn) + (float) $supplyItem->average_unit_cost_mxn;

            $bagItem->update([
                'stock_on_hand' => $bagAfter,
                'average_unit_cost_mxn' => $bagUnitCost,
            ]);

            InventoryMovement::create([
                'inventory_item_id' => $bagItem->id,
                'movement_type' => InventoryMovementTypeEnum::PrepackBagOutput,
                'quantity_delta' => $bagsToPackage,
                'stock_before' => $bagBefore,
                'stock_after' => $bagAfter,
                'unit_cost_mxn' => $bagUnitCost,
                'notes' => "Producción de {$bagsToPackage} bolsas empacadas de {$gramsPerBag}g",
                'created_by_user_id' => $userId,
            ]);

            return [
                'packaged_item' => $bagItem->fresh(),
                'bags_packaged' => $bagsToPackage,
                'bulk_consumed_grams' => $requiredBulkGrams,
            ];
        });
    }
}

