<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\FulfillmentModeEnum;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class ProductVariant extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'product_id',
        'sku',
        'barcode',
        'grind_type_id',
        'weight_grams',
        'presentation_label',
        'custom_attributes',
        'fulfillment_mode',
        'base_price_mxn',
        'compare_at_price_mxn',
        'cost_estimate_mxn',
        'min_purchase_qty',
        'max_purchase_qty',
        'shipping_weight_kg',
        'length_cm',
        'width_cm',
        'height_cm',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'fulfillment_mode' => FulfillmentModeEnum::class,
            'weight_grams' => 'decimal:2',
            'base_price_mxn' => 'decimal:2',
            'compare_at_price_mxn' => 'decimal:2',
            'cost_estimate_mxn' => 'decimal:2',
            'shipping_weight_kg' => 'decimal:3',
            'length_cm' => 'decimal:2',
            'width_cm' => 'decimal:2',
            'height_cm' => 'decimal:2',
            'custom_attributes' => 'array',
            'min_purchase_qty' => 'integer',
            'max_purchase_qty' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function grindType(): BelongsTo
    {
        return $this->belongsTo(GrindType::class);
    }

    public function recipes(): HasMany
    {
        return $this->hasMany(VariantInventoryRecipe::class);
    }

    public function priceListTiers(): HasMany
    {
        return $this->hasMany(PriceListVariantTier::class);
    }

    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class);
    }
}

