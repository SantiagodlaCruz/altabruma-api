<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Inventory;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InventoryItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'internal_code' => $this->internal_code,
            'name' => $this->name,
            'item_type' => $this->item_type->value,
            'item_type_label' => $this->item_type->label(),
            'unit_of_measure' => $this->unit_of_measure,
            'stock_on_hand' => (float) $this->stock_on_hand,
            'stock_reserved' => (float) $this->stock_reserved,
            'available_stock' => (float) $this->available_stock,
            'reorder_threshold' => (float) $this->reorder_threshold,
            'is_low_stock' => $this->available_stock <= (float) $this->reorder_threshold,
            'average_unit_cost_mxn' => (float) $this->average_unit_cost_mxn,
            'warehouse' => [
                'id' => $this->warehouse->id,
                'name' => $this->warehouse->name,
                'code' => $this->warehouse->code,
            ],
            'coffee_origin' => $this->coffeeOrigin ? [
                'id' => $this->coffeeOrigin->id,
                'name' => $this->coffeeOrigin->name,
                'state' => $this->coffeeOrigin->state,
            ] : null,
            'is_active' => $this->is_active,
        ];
    }
}

