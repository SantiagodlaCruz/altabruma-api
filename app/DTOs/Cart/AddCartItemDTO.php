<?php

declare(strict_types=1);

namespace App\DTOs\Cart;

readonly class AddCartItemDTO
{
    public function __construct(
        public int $productVariantId,
        public int $quantity,
        public bool $isSubscription = false,
        public ?int $subscriptionIntervalDays = null,
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            productVariantId: (int) $data['product_variant_id'],
            quantity: (int) ($data['quantity'] ?? 1),
            isSubscription: (bool) ($data['is_subscription'] ?? false),
            subscriptionIntervalDays: isset($data['subscription_interval_days']) ? (int) $data['subscription_interval_days'] : null,
        );
    }
}

