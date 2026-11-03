<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\AdjustStockRequest;
use App\Http\Requests\Api\V1\Admin\PackageBulkRequest;
use App\Http\Requests\Api\V1\Admin\RecordRoastBatchRequest;
use App\Http\Resources\Api\V1\Inventory\CoffeeBatchResource;
use App\Http\Resources\Api\V1\Inventory\InventoryItemResource;
use App\Http\Resources\Api\V1\Inventory\InventoryMovementResource;
use App\Services\Inventory\InventoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class InventoryController extends Controller
{
    public function __construct(
        protected InventoryService $inventoryService
    ) {}

    public function items(Request $request): AnonymousResourceCollection
    {
        $items = $this->inventoryService->getConsolidatedStock(
            itemType: $request->query('item_type')
        );

        return InventoryItemResource::collection($items);
    }

    public function lowStockAlerts(): AnonymousResourceCollection
    {
        $items = $this->inventoryService->getLowStockAlerts();

        return InventoryItemResource::collection($items);
    }

    public function recordRoastBatch(RecordRoastBatchRequest $request): JsonResponse
    {
        $batch = $this->inventoryService->recordRoast($request->toDTO());

        return response()->json([
            'message' => 'Lote de café tostado registrado exitosamente.',
            'batch' => new CoffeeBatchResource($batch),
        ], 201);
    }

    public function packageFromBulk(PackageBulkRequest $request): JsonResponse
    {
        $result = $this->inventoryService->packageFromBulk(
            bulkInventoryItemId: (int) $request->validated('bulk_inventory_item_id'),
            packagingSupplyItemId: (int) $request->validated('packaging_supply_item_id'),
            packagedBagItemId: (int) $request->validated('packaged_bag_item_id'),
            bagsToPackage: (int) $request->validated('bags_to_package'),
            gramsPerBag: (float) $request->validated('grams_per_bag'),
            userId: $request->user()?->id,
        );

        return response()->json([
            'message' => 'Bolsas pre-empacadas registradas exitosamente.',
            'packaged_item' => new InventoryItemResource($result['packaged_item']),
            'bags_packaged' => $result['bags_packaged'],
            'bulk_consumed_grams' => $result['bulk_consumed_grams'],
        ], 201);
    }

    public function adjustStock(AdjustStockRequest $request): JsonResponse
    {
        $item = $this->inventoryService->adjustStock($request->toDTO());

        return response()->json([
            'message' => 'Ajuste de inventario aplicado correctamente.',
            'item' => new InventoryItemResource($item),
        ]);
    }

    public function movements(Request $request): AnonymousResourceCollection
    {
        $movements = $this->inventoryService->getMovementsHistory(
            filters: $request->only(['item_id', 'movement_type', 'batch_id']),
            perPage: $request->integer('per_page', 25)
        );

        return InventoryMovementResource::collection($movements);
    }
}

