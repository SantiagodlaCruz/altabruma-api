<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdminProductTariff extends Model
{
    use HasFactory;

    protected $fillable = [
        'code',
        'product_variant_id',
        'inventory_item_id',
        'display_name',
        'category_label',
        'weight_grams',
        'is_sample',
        'coffee_cost_mxn',
        'bag_cost_mxn',
        'label_cost_mxn',
        'commission_cost_mxn',
        'unit_cost_mxn',
        'public_price_mxn',
        'wholesale_5kg_price_mxn',
        'wholesale_10kg_price_mxn',
        'wholesale_20kg_price_mxn',
        'reseller_price_mxn',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'weight_grams' => 'integer',
            'is_sample' => 'boolean',
            'coffee_cost_mxn' => 'decimal:2',
            'bag_cost_mxn' => 'decimal:2',
            'label_cost_mxn' => 'decimal:2',
            'commission_cost_mxn' => 'decimal:2',
            'unit_cost_mxn' => 'decimal:2',
            'public_price_mxn' => 'decimal:2',
            'wholesale_5kg_price_mxn' => 'decimal:2',
            'wholesale_10kg_price_mxn' => 'decimal:2',
            'wholesale_20kg_price_mxn' => 'decimal:2',
            'reseller_price_mxn' => 'decimal:2',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function productVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class);
    }

    public function activeCostLots()
    {
        return $this->hasMany(InventoryCostLot::class, 'tariff_id')
            ->where('remaining_quantity', '>', 0)
            ->orderBy('received_at')
            ->orderBy('id');
    }

    public function getCoffeeCostPerKgAttribute(): float
    {
        if ($this->weight_grams <= 0) {
            return 0.0;
        }

        return round(((float) $this->coffee_cost_mxn * 1000) / $this->weight_grams, 2);
    }

    public function resolvePriceForTier(string $pricingTier, ?string $wholesaleTier = null): float
    {
        if ($this->is_sample || $pricingTier === 'sample_gift') {
            return 0.00;
        }

        return match ($pricingTier) {
            'reseller' => (float) $this->reseller_price_mxn,
            'wholesale' => match ($wholesaleTier) {
                'gt_20kg' => (float) $this->wholesale_20kg_price_mxn,
                'gt_10kg' => (float) $this->wholesale_10kg_price_mxn,
                'gt_5kg' => (float) $this->wholesale_5kg_price_mxn,
                default => (float) $this->public_price_mxn,
            },
            default => (float) $this->public_price_mxn,
        };
    }

    public function marginPercent(float $price): float
    {
        if ($price <= 0) {
            return 0.0;
        }

        $cost = (float) $this->unit_cost_mxn;

        return round((($price - $cost) / $price) * 100, 1);
    }
}
