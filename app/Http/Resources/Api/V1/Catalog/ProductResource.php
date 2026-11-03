<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Catalog;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'name' => $this->name,
            'slug' => $this->slug,
            'product_type' => $this->product_type->value,
            'product_type_label' => $this->product_type->label(),
            'quality_tier' => $this->quality_tier?->value,
            'quality_tier_label' => $this->quality_tier?->label(),
            'sca_score' => $this->sca_score ? (float) $this->sca_score : null,
            'roast_level' => $this->roast_level?->value,
            'roast_level_label' => $this->roast_level?->label(),
            'tasting_notes' => $this->tasting_notes,
            'recommended_brew_methods' => $this->recommended_brew_methods,
            'short_description' => $this->short_description,
            'description' => $this->description,
            'tax_rate' => (float) $this->tax_rate,
            'sat_product_code' => $this->sat_product_code,
            'allow_subscription' => $this->allow_subscription,
            'subscription_discount_percent' => (float) $this->subscription_discount_percent,
            'is_featured' => $this->is_featured,
            'is_wholesale_only' => $this->is_wholesale_only,
            'origin' => new CoffeeOriginResource($this->whenLoaded('coffeeOrigin')),
            'variants' => ProductVariantResource::collection($this->whenLoaded('variants')),
            'images' => $this->images->map(fn ($img) => [
                'id' => $img->id,
                'path' => $img->path,
                'alt_text' => $img->alt_text,
                'is_primary' => $img->is_primary,
            ]),
        ];
    }
}

