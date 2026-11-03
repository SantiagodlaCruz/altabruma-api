<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Admin;

use App\DTOs\Inventory\StockAdjustmentDTO;
use App\Enums\InventoryMovementTypeEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdjustStockRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('inventory.adjust_stock') ?? false;
    }

    public function rules(): array
    {
        return [
            'inventory_item_id' => ['required', 'exists:inventory_items,id'],
            'quantity_delta' => ['required', 'numeric', 'not_in:0'],
            'movement_type' => ['required', Rule::enum(InventoryMovementTypeEnum::class)],
            'coffee_batch_id' => ['nullable', 'exists:coffee_batches,id'],
            'unit_cost_mxn' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['required', 'string', 'max:255'],
        ];
    }

    public function toDTO(): StockAdjustmentDTO
    {
        return new StockAdjustmentDTO(
            inventoryItemId: (int) $this->validated('inventory_item_id'),
            quantityDelta: (float) $this->validated('quantity_delta'),
            movementType: InventoryMovementTypeEnum::from($this->validated('movement_type')),
            coffeeBatchId: $this->filled('coffee_batch_id') ? (int) $this->validated('coffee_batch_id') : null,
            unitCostMxn: $this->filled('unit_cost_mxn') ? (float) $this->validated('unit_cost_mxn') : null,
            notes: (string) $this->validated('notes'),
            userId: $this->user()?->id,
        );
    }
}

