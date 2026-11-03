<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Order;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'sku' => $this->sku_snapshot,
            'product_name' => $this->product_name_snapshot,
            'variant_label' => $this->variant_label_snapshot,
            'grind_type' => $this->grind_type_snapshot,
            'weight_grams' => $this->weight_grams_snapshot ? (float) $this->weight_grams_snapshot : null,
            'quantity' => $this->quantity,
            'unit_price_mxn' => (float) $this->unit_price_mxn,
            'tax_rate' => (float) $this->tax_rate,
            'tax_amount_mxn' => (float) $this->tax_amount_mxn,
            'line_total_mxn' => (float) $this->line_total_mxn,
            'assigned_batch' => $this->assignedBatch ? [
                'batch_code' => $this->assignedBatch->batch_code,
                'roasted_at' => $this->assignedBatch->roasted_at?->toIso8601String(),
                'roast_level' => $this->assignedBatch->roast_level?->label(),
            ] : null,
        ];
    }
}

