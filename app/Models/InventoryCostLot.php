<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryCostLot extends Model
{
    use HasFactory;

    protected $fillable = [
        'lot_code',
        'inventory_item_id',
        'tariff_id',
        'production_coffee_lot_id',
        'received_at',
        'initial_quantity',
        'remaining_quantity',
        'coffee_cost_per_kg_mxn',
        'bag_cost_mxn',
        'label_cost_mxn',
        'commission_cost_mxn',
        'unit_cost_mxn',
        'notes',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'received_at' => 'date',
            'initial_quantity' => 'decimal:3',
            'remaining_quantity' => 'decimal:3',
            'coffee_cost_per_kg_mxn' => 'decimal:2',
            'bag_cost_mxn' => 'decimal:2',
            'label_cost_mxn' => 'decimal:2',
            'commission_cost_mxn' => 'decimal:2',
            'unit_cost_mxn' => 'decimal:2',
        ];
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class);
    }

    public function tariff(): BelongsTo
    {
        return $this->belongsTo(AdminProductTariff::class, 'tariff_id');
    }

    public function productionLot(): BelongsTo
    {
        return $this->belongsTo(ProductionCoffeeLot::class, 'production_coffee_lot_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public static function generateLotCode(?string $date = null): string
    {
        if ($date !== null && $date !== '') {
            $timestamp = strtotime($date);
            if ($timestamp !== false) {
                return date('dmY', $timestamp);
            }
        }

        return now()->format('dmY');
    }
}
