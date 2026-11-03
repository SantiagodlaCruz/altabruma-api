<?php

declare(strict_types=1);

namespace App\DTOs\Shipping;

readonly class ShippingQuoteRequestDTO
{
    public function __construct(
        public string $originPostalCode,
        public string $destinationPostalCode,
        public string $destinationStateCode,
        public float $totalWeightKg,
        public float $lengthCm,
        public float $widthCm,
        public float $heightCm,
        public float $declaredValueMxn,
    ) {}
}

