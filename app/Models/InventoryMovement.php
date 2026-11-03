<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\InventoryMovementTypeEnum;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class InventoryMovement extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $fillable = [
        'inventory_item_id',
        'coffee_batch_id',
        'movement_type',
        'quantity_delta',
        'stock_before',
        'stock_after',
        'unit_cost_mxn',
        'reference_type',
        'reference_id',
        'notes',
        'created_by_user_id',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'movement_type' => InventoryMovementTypeEnum::class,
            'quantity_delta' => 'decimal:3',
            'stock_before' => 'decimal:3',
            'stock_after' => 'decimal:3',
            'unit_cost_mxn' => 'decimal:4',
            'created_at' => 'datetime',
        ];
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class);
    }

    public function coffeeBatch(): BelongsTo
    {
        return $this->belongsTo(CoffeeBatch::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function reference(): MorphTo
    {
        return $this->morphTo();
    }
}

