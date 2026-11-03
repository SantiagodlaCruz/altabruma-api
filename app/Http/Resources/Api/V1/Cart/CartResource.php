<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Cart;

use App\Actions\Orders\CalculateOrderTotalsAction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CartResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $totals = app(CalculateOrderTotalsAction::class)->execute($this->resource, $user);

        return [
            'id' => $this->id,
            'guest_token' => $this->guest_token,
            'currency' => $this->currency,
            'items_count' => $this->items->sum('quantity'),
            'items' => CartItemResource::collection($this->whenLoaded('items')),
            'coupon' => $this->coupon ? [
                'code' => $this->coupon->code,
                'discount_type' => $this->coupon->discount_type,
                'discount_value' => (float) $this->coupon->discount_value,
            ] : null,
            'totals' => $totals,
        ];
    }
}

