<?php

declare(strict_types=1);

namespace App\DTOs\Inventory;

use App\Enums\InventoryMovementTypeEnum;

readonly class StockAdjustmentDTO
{
    public function __construct(
        public int $inventoryItemId,
        public float $quantityDelta,
        public InventoryMovementTypeEnum $movementType,
        public ?int $coffeeBatchId = null,
        public ?float $unitCostMxn = null,
        public ?string $notes = null,
        public ?int $userId = null,
    ) {}
}

