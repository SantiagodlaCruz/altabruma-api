<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Catalog;

use App\Services\Catalog\PricingService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductVariantResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $pricing = app(PricingService::class)->resolveVariantPrice($this->resource, $user);

        return [
            'id' => $this->id,
            'sku' => $this->sku,
            'barcode' => $this->barcode,
            'presentation_label' => $this->presentation_label,
            'weight_grams' => (float) $this->weight_grams,
            'fulfillment_mode' => $this->fulfillment_mode->value,
            'fulfillment_label' => $this->fulfillment_mode->label(),
            'pricing' => $pricing,
            'grind_type' => new GrindTypeResource($this->whenLoaded('grindType')),
            'custom_attributes' => $this->custom_attributes,
            'dimensions' => [
                'length_cm' => (float) $this->length_cm,
                'width_cm' => (float) $this->width_cm,
                'height_cm' => (float) $this->height_cm,
                'shipping_weight_kg' => (float) $this->shipping_weight_kg,
            ],
            'is_active' => $this->is_active,
        ];
    }
}

