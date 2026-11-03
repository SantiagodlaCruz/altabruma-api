<?php

declare(strict_types=1);

namespace App\Actions\Inventory;

use App\DTOs\Inventory\RoastBatchDTO;
use App\Enums\InventoryItemTypeEnum;
use App\Enums\InventoryMovementTypeEnum;
use App\Exceptions\InsufficientCoffeeStockException;
use App\Models\CoffeeBatch;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use Illuminate\Support\Facades\DB;

class RecordRoastBatchAction
{
    public function execute(RoastBatchDTO $dto): CoffeeBatch
    {
        return DB::transaction(function () use ($dto) {
            // 1. Bloqueo pesimista del café verde
            $greenItem = InventoryItem::where('id', $dto->greenInventoryItemId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($greenItem->item_type !== InventoryItemTypeEnum::GreenCoffeeBulk) {
                throw new InsufficientCoffeeStockException("El ítem [{$greenItem->name}] no es de tipo café verde a granel.");
            }

            if ((float) $greenItem->stock_on_hand < $dto->greenInputGrams) {
                throw new InsufficientCoffeeStockException(
                    "Stock insuficiente de café verde. Disponible: {$greenItem->stock_on_hand}g, Requerido: {$dto->greenInputGrams}g."
                );
            }

            // 2. Bloqueo pesimista del café tostado
            $roastedItem = InventoryItem::where('id', $dto->roastedInventoryItemId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($roastedItem->item_type !== InventoryItemTypeEnum::RoastedCoffeeBulk) {
                throw new InsufficientCoffeeStockException("El ítem destino [{$roastedItem->name}] no es de tipo café tostado a granel.");
            }

            // 3. Cálculo de merma
            $shrinkage = $dto->calculateShrinkagePercent();

            // 4. Crear el lote de café tostado
            $batch = CoffeeBatch::create([
                'inventory_item_id' => $roastedItem->id,
                'parent_green_batch_id' => $dto->parentGreenBatchId,
                'batch_code' => $dto->batchCode,
                'batch_type' => 'roasted_lot',
                'roast_level' => $dto->roastLevel,
                'roasted_at' => now(),
                'best_before_at' => now()->addMonths(6)->toDateString(),
                'initial_quantity_grams' => $dto->roastedOutputGrams,
                'remaining_quantity_grams' => $dto->roastedOutputGrams,
                'green_input_grams' => $dto->greenInputGrams,
                'shrinkage_percent' => $shrinkage,
                'moisture_percent' => $dto->moisturePercent,
                'roast_profile_notes' => $dto->roastProfileNotes,
                'roasted_by_user_id' => $dto->roastedByUserId,
                'is_exhausted' => false,
            ]);

            // 5. Descontar café verde y registrar Kardex
            $greenBefore = (float) $greenItem->stock_on_hand;
            $greenAfter = $greenBefore - $dto->greenInputGrams;
            $greenItem->update(['stock_on_hand' => $greenAfter]);

            InventoryMovement::create([
                'inventory_item_id' => $greenItem->id,
                'coffee_batch_id' => $dto->parentGreenBatchId,
                'movement_type' => InventoryMovementTypeEnum::RoastGreenConsumption,
                'quantity_delta' => -$dto->greenInputGrams,
                'stock_before' => $greenBefore,
                'stock_after' => $greenAfter,
                'unit_cost_mxn' => $greenItem->average_unit_cost_mxn,
                'reference_type' => CoffeeBatch::class,
                'reference_id' => $batch->id,
                'notes' => "Consumo de verde para tueste lote {$batch->batch_code}",
                'created_by_user_id' => $dto->roastedByUserId,
            ]);

            // 6. Incrementar café tostado y registrar Kardex
            $roastedBefore = (float) $roastedItem->stock_on_hand;
            $roastedAfter = $roastedBefore + $dto->roastedOutputGrams;
            
            // Costo estimado del tostado considerando la merma
            $estimatedRoastedCost = $dto->roastedOutputGrams > 0 
                ? (($dto->greenInputGrams * (float) $greenItem->average_unit_cost_mxn) / $dto->roastedOutputGrams)
                : (float) $roastedItem->average_unit_cost_mxn;

            $roastedItem->update([
                'stock_on_hand' => $roastedAfter,
                'average_unit_cost_mxn' => $estimatedRoastedCost,
            ]);

            InventoryMovement::create([
                'inventory_item_id' => $roastedItem->id,
                'coffee_batch_id' => $batch->id,
                'movement_type' => InventoryMovementTypeEnum::RoastBulkOutput,
                'quantity_delta' => $dto->roastedOutputGrams,
                'stock_before' => $roastedBefore,
                'stock_after' => $roastedAfter,
                'unit_cost_mxn' => $estimatedRoastedCost,
                'reference_type' => CoffeeBatch::class,
                'reference_id' => $batch->id,
                'notes' => "Producción de café tostado lote {$batch->batch_code} (Merma: {$shrinkage}%)",
                'created_by_user_id' => $dto->roastedByUserId,
            ]);

            return $batch->load(['inventoryItem', 'roastedBy']);
        });
    }
}

