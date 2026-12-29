<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\InventoryItemTypeEnum;
use App\Models\Concerns\HasAttachments;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class InventoryItem extends Model
{
    use HasAttachments, HasFactory, SoftDeletes;

    protected $fillable = [
        'warehouse_id',
        'coffee_origin_id',
        'internal_code',
        'name',
        'item_type',
        'unit_of_measure',
        'stock_on_hand',
        'stock_reserved',
        'reorder_threshold',
        'average_unit_cost_mxn',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'item_type' => InventoryItemTypeEnum::class,
            'stock_on_hand' => 'decimal:3',
            'stock_reserved' => 'decimal:3',
            'reorder_threshold' => 'decimal:3',
            'average_unit_cost_mxn' => 'decimal:4',
            'is_active' => 'boolean',
        ];
    }

    protected function availableStock(): Attribute
    {
        return Attribute::make(
            get: fn (): float => max(0.0, (float) $this->stock_on_hand - (float) $this->stock_reserved)
        );
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function coffeeOrigin(): BelongsTo
    {
        return $this->belongsTo(CoffeeOrigin::class);
    }

    public function batches(): HasMany
    {
        return $this->hasMany(CoffeeBatch::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(InventoryMovement::class);
    }

    public function recipes(): HasMany
    {
        return $this->hasMany(VariantInventoryRecipe::class);
    }
}

