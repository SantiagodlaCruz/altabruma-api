<?php

declare(strict_types=1);

namespace App\DTOs\Shipping;

readonly class ShippingQuoteOptionDTO
{
    public function __construct(
        public string $carrierCode,
        public string $carrierName,
        public string $serviceLevelCode,
        public string $serviceLevelName,
        public float $totalPriceMxn,
        public int $estimatedDays,
        public ?string $carrierLogoUrl = null,
    ) {}
}

