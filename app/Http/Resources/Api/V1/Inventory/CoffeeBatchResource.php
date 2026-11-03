<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Inventory;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CoffeeBatchResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'batch_code' => $this->batch_code,
            'batch_type' => $this->batch_type,
            'roast_level' => $this->roast_level?->value,
            'roast_level_label' => $this->roast_level?->label(),
            'roasted_at' => $this->roasted_at?->toIso8601String(),
            'best_before_at' => $this->best_before_at?->toDateString(),
            'initial_quantity_grams' => (float) $this->initial_quantity_grams,
            'remaining_quantity_grams' => (float) $this->remaining_quantity_grams,
            'green_input_grams' => (float) $this->green_input_grams,
            'shrinkage_percent' => (float) $this->shrinkage_percent,
            'moisture_percent' => (float) $this->moisture_percent,
            'roast_profile_notes' => $this->roast_profile_notes,
            'is_exhausted' => $this->is_exhausted,
            'roasted_by' => $this->roastedBy ? [
                'id' => $this->roastedBy->id,
                'name' => $this->roastedBy->name,
            ] : null,
        ];
    }
}

