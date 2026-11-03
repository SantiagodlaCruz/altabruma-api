<?php

declare(strict_types=1);

namespace App\DTOs\Shipping;

readonly class ShipmentLabelResultDTO
{
    public function __construct(
        public string $carrierCode,
        public string $carrierName,
        public string $serviceLevelName,
        public string $trackingNumber,
        public ?string $trackingUrl,
        public ?string $labelFileUrl,
        public ?string $externalShipmentId = null,
        public float $actualLabelCostMxn = 0.0,
        public ?string $estimatedDeliveryDate = null,
    ) {}
}

