<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\RoastLevelEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CoffeeBatch extends Model
{
    use HasFactory;

    protected $fillable = [
        'inventory_item_id',
        'parent_green_batch_id',
        'batch_code',
        'batch_type',
        'roast_level',
        'roasted_at',
        'best_before_at',
        'initial_quantity_grams',
        'remaining_quantity_grams',
        'green_input_grams',
        'shrinkage_percent',
        'moisture_percent',
        'roast_profile_notes',
        'roasted_by_user_id',
        'is_exhausted',
    ];

    protected function casts(): array
    {
        return [
            'roast_level' => RoastLevelEnum::class,
            'roasted_at' => 'datetime',
            'best_before_at' => 'date',
            'initial_quantity_grams' => 'decimal:3',
            'remaining_quantity_grams' => 'decimal:3',
            'green_input_grams' => 'decimal:3',
            'shrinkage_percent' => 'decimal:2',
            'moisture_percent' => 'decimal:2',
            'is_exhausted' => 'boolean',
        ];
    }

    public function scopeAvailable(Builder $query): Builder
    {
        return $query->where('is_exhausted', false)
            ->where('remaining_quantity_grams', '>', 0);
    }

    public function scopeFefo(Builder $query): Builder
    {
        return $query->orderBy('roasted_at', 'asc');
    }

    public function scopeFreshFirst(Builder $query): Builder
    {
        return $query->orderBy('roasted_at', 'desc');
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class);
    }

    public function parentGreenBatch(): BelongsTo
    {
        return $this->belongsTo(CoffeeBatch::class, 'parent_green_batch_id');
    }

    public function roastedBatches(): HasMany
    {
        return $this->hasMany(CoffeeBatch::class, 'parent_green_batch_id');
    }

    public function roastedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'roasted_by_user_id');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(InventoryMovement::class);
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'assigned_coffee_batch_id');
    }
}

