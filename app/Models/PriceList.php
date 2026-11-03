<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PriceList extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'code',
        'global_discount_percent',
        'min_order_total_mxn',
        'min_order_weight_kg',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'global_discount_percent' => 'decimal:2',
            'min_order_total_mxn' => 'decimal:2',
            'min_order_weight_kg' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function variantTiers(): HasMany
    {
        return $this->hasMany(PriceListVariantTier::class);
    }

    public function wholesaleApplications(): HasMany
    {
        return $this->hasMany(WholesaleApplication::class, 'assigned_price_list_id');
    }
}

