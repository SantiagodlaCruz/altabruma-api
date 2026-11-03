<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Cart;

use App\Http\Resources\Api\V1\Catalog\ProductVariantResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CartItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'quantity' => $this->quantity,
            'is_subscription' => $this->is_subscription,
            'subscription_interval_days' => $this->subscription_interval_days,
            'variant' => new ProductVariantResource($this->whenLoaded('variant')),
        ];
    }
}

