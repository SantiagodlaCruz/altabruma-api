<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductionCoffeeLot extends Model
{
    use HasFactory;

    protected $fillable = [
        'lot_code',
        'category_label',
        'received_at',
        'green_weight_kg',
        'roasted_weight_kg',
        'remaining_weight_kg',
        'shrinkage_percent',
        'green_total_cost_mxn',
        'extra_cost_mxn',
        'total_cost_mxn',
        'cost_per_kg_mxn',
        'business_expense_id',
        'notes',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'received_at' => 'date',
            'green_weight_kg' => 'decimal:3',
            'roasted_weight_kg' => 'decimal:3',
            'remaining_weight_kg' => 'decimal:3',
            'shrinkage_percent' => 'decimal:2',
            'green_total_cost_mxn' => 'decimal:2',
            'extra_cost_mxn' => 'decimal:2',
            'total_cost_mxn' => 'decimal:2',
            'cost_per_kg_mxn' => 'decimal:2',
        ];
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(BusinessExpense::class, 'business_expense_id');
    }

    public function packedLots(): HasMany
    {
        return $this->hasMany(InventoryCostLot::class, 'production_coffee_lot_id');
    }
}
