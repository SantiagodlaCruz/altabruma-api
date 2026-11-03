<?php

declare(strict_types=1);

namespace App\DTOs\Inventory;

use App\Enums\RoastLevelEnum;

readonly class RoastBatchDTO
{
    public function __construct(
        public int $greenInventoryItemId,
        public int $roastedInventoryItemId,
        public ?int $parentGreenBatchId,
        public string $batchCode,
        public RoastLevelEnum $roastLevel,
        public float $greenInputGrams,
        public float $roastedOutputGrams,
        public ?float $moisturePercent = null,
        public ?string $roastProfileNotes = null,
        public ?int $roastedByUserId = null,
    ) {}

    public function calculateShrinkagePercent(): float
    {
        if ($this->greenInputGrams <= 0) {
            return 0.0;
        }

        $loss = $this->greenInputGrams - $this->roastedOutputGrams;
        return round(($loss / $this->greenInputGrams) * 100, 2);
    }
}

