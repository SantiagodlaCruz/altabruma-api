<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Cart;

use App\DTOs\Cart\AddCartItemDTO;
use Illuminate\Foundation\Http\FormRequest;

class AddCartItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'product_variant_id' => ['required', 'exists:product_variants,id'],
            'quantity' => ['required', 'integer', 'min:1'],
            'is_subscription' => ['nullable', 'boolean'],
            'subscription_interval_days' => ['nullable', 'integer', 'in:7,14,21,30'],
        ];
    }

    public function toDTO(): AddCartItemDTO
    {
        return new AddCartItemDTO(
            productVariantId: (int) $this->validated('product_variant_id'),
            quantity: (int) $this->validated('quantity'),
            isSubscription: (bool) ($this->validated('is_subscription') ?? false),
            subscriptionIntervalDays: $this->filled('subscription_interval_days') ? (int) $this->validated('subscription_interval_days') : null,
        );
    }
}

