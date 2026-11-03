<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PriceListVariantTier extends Model
{
    use HasFactory;

    protected $fillable = [
        'price_list_id',
        'product_variant_id',
        'min_quantity',
        'fixed_unit_price_mxn',
    ];

    protected function casts(): array
    {
        return [
            'min_quantity' => 'integer',
            'fixed_unit_price_mxn' => 'decimal:2',
        ];
    }

    public function priceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }
}

