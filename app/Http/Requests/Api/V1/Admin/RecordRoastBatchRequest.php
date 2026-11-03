<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Admin;

use App\DTOs\Inventory\RoastBatchDTO;
use App\Enums\RoastLevelEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RecordRoastBatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('inventory.record_roast_batch') ?? false;
    }

    public function rules(): array
    {
        return [
            'green_inventory_item_id' => ['required', 'exists:inventory_items,id'],
            'roasted_inventory_item_id' => ['required', 'exists:inventory_items,id'],
            'parent_green_batch_id' => ['nullable', 'exists:coffee_batches,id'],
            'batch_code' => ['required', 'string', 'max:60', 'unique:coffee_batches,batch_code'],
            'roast_level' => ['required', Rule::enum(RoastLevelEnum::class)],
            'green_input_grams' => ['required', 'numeric', 'min:100'],
            'roasted_output_grams' => ['required', 'numeric', 'min:50', 'lt:green_input_grams'],
            'moisture_percent' => ['nullable', 'numeric', 'between:0,100'],
            'roast_profile_notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function toDTO(): RoastBatchDTO
    {
        return new RoastBatchDTO(
            greenInventoryItemId: (int) $this->validated('green_inventory_item_id'),
            roastedInventoryItemId: (int) $this->validated('roasted_inventory_item_id'),
            parentGreenBatchId: $this->filled('parent_green_batch_id') ? (int) $this->validated('parent_green_batch_id') : null,
            batchCode: (string) $this->validated('batch_code'),
            roastLevel: RoastLevelEnum::from($this->validated('roast_level')),
            greenInputGrams: (float) $this->validated('green_input_grams'),
            roastedOutputGrams: (float) $this->validated('roasted_output_grams'),
            moisturePercent: $this->filled('moisture_percent') ? (float) $this->validated('moisture_percent') : null,
            roastProfileNotes: $this->validated('roast_profile_notes'),
            roastedByUserId: $this->user()?->id,
        );
    }
}

