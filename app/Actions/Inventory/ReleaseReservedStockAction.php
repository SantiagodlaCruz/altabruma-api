<?php

declare(strict_types=1);

namespace App\Actions\Inventory;

use App\Enums\InventoryMovementTypeEnum;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

class ReleaseReservedStockAction
{
    public function execute(Order $order, string $reason = 'Cancelación o expiración de orden'): void
    {
        DB::transaction(function () use ($order, $reason) {
            $items = $order->items()->with(['variant.recipes.inventoryItem'])->get();

            foreach ($items as $orderItem) {
                $variant = $orderItem->variant;
                $quantity = $orderItem->quantity;

                if (! $variant || $variant->recipes->isEmpty()) {
                    continue;
                }

                foreach ($variant->recipes as $recipe) {
                    $totalRequired = (float) $recipe->quantity_required * $quantity;

                    $inventoryItem = InventoryItem::where('id', $recipe->inventory_item_id)
                        ->lockForUpdate()
                        ->first();

                    if (! $inventoryItem) {
                        continue;
                    }

                    $stockBefore = (float) $inventoryItem->stock_on_hand;
                    $reservedBefore = (float) $inventoryItem->stock_reserved;
                    $reservedAfter = max(0.0, $reservedBefore - $totalRequired);

                    $inventoryItem->update([
                        'stock_reserved' => $reservedAfter,
                    ]);

                    InventoryMovement::create([
                        'inventory_item_id' => $inventoryItem->id,
                        'movement_type' => InventoryMovementTypeEnum::OrderReleaseCancel,
                        'quantity_delta' => $totalRequired,
                        'stock_before' => $stockBefore,
                        'stock_after' => $stockBefore,
                        'unit_cost_mxn' => $inventoryItem->average_unit_cost_mxn,
                        'reference_type' => Order::class,
                        'reference_id' => $order->id,
                        'notes' => "Liberación de reserva de pedido #{$order->order_number}: {$reason}",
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

