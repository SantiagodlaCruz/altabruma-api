<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Actions\Inventory\CommitOrderStockAction;
use App\Actions\Inventory\PackageBulkCoffeeAction;
use App\Actions\Inventory\RecordRoastBatchAction;
use App\Actions\Inventory\ReleaseReservedStockAction;
use App\Actions\Inventory\ReserveOrderStockAction;
use App\DTOs\Inventory\RoastBatchDTO;
use App\DTOs\Inventory\StockAdjustmentDTO;
use App\Models\CoffeeBatch;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\Order;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class InventoryService
{
    public function __construct(
        protected RecordRoastBatchAction $recordRoastBatchAction,
        protected PackageBulkCoffeeAction $packageBulkCoffeeAction,
        protected ReserveOrderStockAction $reserveOrderStockAction,
        protected CommitOrderStockAction $commitOrderStockAction,
        protected ReleaseReservedStockAction $releaseReservedStockAction,
    ) {}

    public function recordRoast(RoastBatchDTO $dto): CoffeeBatch
    {
        return $this->recordRoastBatchAction->execute($dto);
    }

    public function packageFromBulk(
        int $bulkInventoryItemId,
        int $packagingSupplyItemId,
        int $packagedBagItemId,
        int $bagsToPackage,
        float $gramsPerBag,
        ?int $userId = null
    ): array {
        return $this->packageBulkCoffeeAction->execute(
            $bulkInventoryItemId,
            $packagingSupplyItemId,
            $packagedBagItemId,
            $bagsToPackage,
            $gramsPerBag,
            $userId
        );
    }

    public function reserveOrderStock(Order $order): void
    {
        $this->reserveOrderStockAction->execute($order);
    }

    public function commitOrderStock(Order $order): void
    {
        $this->commitOrderStockAction->execute($order);
    }

    public function releaseReservedStock(Order $order, string $reason = 'Cancelación'): void
    {
        $this->releaseReservedStockAction->execute($order, $reason);
    }

    public function adjustStock(StockAdjustmentDTO $dto): InventoryItem
    {
        return DB::transaction(function () use ($dto) {
            $item = InventoryItem::where('id', $dto->inventoryItemId)->lockForUpdate()->firstOrFail();

            $before = (float) $item->stock_on_hand;
            $after = max(0.0, $before + $dto->quantityDelta);

            $item->update([
                'stock_on_hand' => $after,
            ]);

            InventoryMovement::create([
                'inventory_item_id' => $item->id,
                'coffee_batch_id' => $dto->coffeeBatchId,
                'movement_type' => $dto->movementType,
                'quantity_delta' => $dto->quantityDelta,
                'stock_before' => $before,
                'stock_after' => $after,
                'unit_cost_mxn' => $dto->unitCostMxn ?? $item->average_unit_cost_mxn,
                'notes' => $dto->notes ?: 'Ajuste manual de inventario',
                'created_by_user_id' => $dto->userId,
            ]);

            return $item->fresh();
        });
    }

    public function getConsolidatedStock(?string $itemType = null): Collection
    {
        return InventoryItem::with(['warehouse', 'coffeeOrigin'])
            ->when($itemType, fn ($q) => $q->where('item_type', $itemType))
            ->where('is_active', true)
            ->get();
    }

    public function getLowStockAlerts(): Collection
    {
        return InventoryItem::with(['warehouse'])
            ->where('is_active', true)
            ->whereRaw('(stock_on_hand - stock_reserved) <= reorder_threshold')
            ->get();
    }

    public function getMovementsHistory(array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        return InventoryMovement::with(['inventoryItem', 'coffeeBatch', 'createdBy'])
            ->when(! empty($filters['item_id']), fn ($q) => $q->where('inventory_item_id', $filters['item_id']))
            ->when(! empty($filters['movement_type']), fn ($q) => $q->where('movement_type', $filters['movement_type']))
            ->when(! empty($filters['batch_id']), fn ($q) => $q->where('coffee_batch_id', $filters['batch_id']))
            ->orderBy('created_at', 'desc')
            ->paginate($perPage);
    }
}

