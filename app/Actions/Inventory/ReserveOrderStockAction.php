<?php

declare(strict_types=1);

namespace App\Actions\Inventory;

use App\Enums\InventoryMovementTypeEnum;
use App\Exceptions\InsufficientCoffeeStockException;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\DB;

class ReserveOrderStockAction
{
    public function execute(Order $order): void
    {
        DB::transaction(function () use ($order) {
            $items = $order->items()->with(['variant.recipes.inventoryItem'])->get();

            foreach ($items as $orderItem) {
                $variant = $orderItem->variant;
                $quantity = $orderItem->quantity;

                if (! $variant) {
                    continue;
                }

                // Si no tiene recetas configuradas, intentar buscar ítem directo por SKU
                $recipes = $variant->recipes;
                if ($recipes->isEmpty()) {
                    continue;
                }

                foreach ($recipes as $recipe) {
                    $totalRequired = (float) $recipe->quantity_required * $quantity;

                    // Bloqueo pesimista
                    $inventoryItem = InventoryItem::where('id', $recipe->inventory_item_id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    if ($inventoryItem->available_stock < $totalRequired) {
                        throw new InsufficientCoffeeStockException(
                            "Existencias insuficientes de [{$inventoryItem->name}] para el producto [{$orderItem->product_name_snapshot}]. " .
                            "Disponible: {$inventoryItem->available_stock}, Requerido: {$totalRequired}."
                        );
                    }

                    // Aumentar stock reservado
                    $stockBefore = (float) $inventoryItem->stock_on_hand;
                    $inventoryItem->increment('stock_reserved', $totalRequired);

                    InventoryMovement::create([
                        'inventory_item_id' => $inventoryItem->id,
                        'movement_type' => InventoryMovementTypeEnum::OrderReserve,
                        'quantity_delta' => -$totalRequired,
                        'stock_before' => $stockBefore,
                        'stock_after' => $stockBefore, // stock_on_hand no cambia aún, solo stock_reserved
                        'reference_type' => Order::class,
                        'reference_id' => $order->id,
                        'notes' => "Reserva de inventario para pedido #{$order->order_number} ({$orderItem->product_name_snapshot})",
                        'created_by_user_id' => $order->user_id,
                    ]);
                }
            }

            // Marcar vigencia de reserva en la orden (24h para SPEI / OXXO)
            $order->update([
                'stock_reserved_until' => now()->addHours(24),
            ]);
        });
    }
}

