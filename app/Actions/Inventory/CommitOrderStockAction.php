<?php

declare(strict_types=1);

namespace App\Actions\Inventory;

use App\Enums\InventoryItemTypeEnum;
use App\Enums\InventoryMovementTypeEnum;
use App\Models\CoffeeBatch;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

class CommitOrderStockAction
{
    public function execute(Order $order): void
    {
        DB::transaction(function () use ($order) {
            $items = $order->items()->with(['variant.recipes.inventoryItem'])->get();

            foreach ($items as $orderItem) {
                $variant = $orderItem->variant;
                $quantity = $orderItem->quantity;

                if (! $variant || $variant->recipes->isEmpty()) {
                    continue;
                }

                foreach ($variant->recipes as $recipe) {
                    $totalRequired = (float) $recipe->quantity_required * $quantity;

                    // Bloqueo pesimista
                    $inventoryItem = InventoryItem::where('id', $recipe->inventory_item_id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    $stockBefore = (float) $inventoryItem->stock_on_hand;
                    $stockAfter = max(0.0, $stockBefore - $totalRequired);
                    $reservedAfter = max(0.0, (float) $inventoryItem->stock_reserved - $totalRequired);

                    $inventoryItem->update([
                        'stock_on_hand' => $stockAfter,
                        'stock_reserved' => $reservedAfter,
                    ]);

                    // Si es café tostado a granel, asignar el lote más fresco y descontar
                    $assignedBatchId = null;
                    if ($inventoryItem->item_type === InventoryItemTypeEnum::RoastedCoffeeBulk) {
                        $batch = CoffeeBatch::where('inventory_item_id', $inventoryItem->id)
                            ->available()
                            ->freshFirst()
                            ->lockForUpdate()
                            ->first();

                        if ($batch) {
                            $assignedBatchId = $batch->id;
                            $remaining = max(0.0, (float) $batch->remaining_quantity_grams - $totalRequired);
                            $batch->update([
                                'remaining_quantity_grams' => $remaining,
                                'is_exhausted' => $remaining <= 0,
                            ]);

                            // Snapshot en el item de la orden
                            $orderItem->update([
                                'assigned_coffee_batch_id' => $batch->id,
                            ]);
                        }
                    }

                    InventoryMovement::create([
                        'inventory_item_id' => $inventoryItem->id,
                        'coffee_batch_id' => $assignedBatchId,
                        'movement_type' => InventoryMovementTypeEnum::OrderCommitDeduction,
                        'quantity_delta' => -$totalRequired,
                        'stock_before' => $stockBefore,
                        'stock_after' => $stockAfter,
                        'unit_cost_mxn' => $inventoryItem->average_unit_cost_mxn,
                        'reference_type' => Order::class,
                        'reference_id' => $order->id,
                        'notes' => "Deducción definitiva por pago confirmado de pedido #{$order->order_number}",
                        'created_by_user_id' => $order->user_id,
                    ]);
                }
            }

            $order->update([
                'stock_reserved_until' => null,
            ]);
        });
    }
}

