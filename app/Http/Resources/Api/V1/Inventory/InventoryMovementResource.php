<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Inventory;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InventoryMovementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'inventory_item' => [
                'id' => $this->inventoryItem->id,
                'name' => $this->inventoryItem->name,
                'internal_code' => $this->inventoryItem->internal_code,
            ],
            'movement_type' => $this->movement_type->value,
            'movement_type_label' => $this->movement_type->label(),
            'quantity_delta' => (float) $this->quantity_delta,
            'stock_before' => (float) $this->stock_before,
            'stock_after' => (float) $this->stock_after,
            'unit_cost_mxn' => $this->unit_cost_mxn ? (float) $this->unit_cost_mxn : null,
            'batch_code' => $this->coffeeBatch?->batch_code,
            'notes' => $this->notes,
            'created_by' => $this->createdBy ? [
                'id' => $this->createdBy->id,
                'name' => $this->createdBy->name,
            ] : null,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}

