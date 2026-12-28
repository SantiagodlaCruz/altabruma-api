<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DirectSaleItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'direct_sale_id',
        'tariff_id',
        'product_variant_id',
        'inventory_cost_lot_id',
        'lot_code_snapshot',
        'product_name_snapshot',
        'category_snapshot',
        'weight_grams',
        'quantity',
        'unit_price_mxn',
        'unit_cost_mxn',
        'line_total_mxn',
        'line_cost_mxn',
        'line_profit_mxn',
    ];

    protected function casts(): array
    {
        return [
            'weight_grams' => 'integer',
            'quantity' => 'integer',
            'unit_price_mxn' => 'decimal:2',
            'unit_cost_mxn' => 'decimal:2',
            'line_total_mxn' => 'decimal:2',
            'line_cost_mxn' => 'decimal:2',
            'line_profit_mxn' => 'decimal:2',
        ];
    }

    public function directSale(): BelongsTo
    {
        return $this->belongsTo(DirectSale::class);
    }

    public function tariff(): BelongsTo
    {
        return $this->belongsTo(AdminProductTariff::class, 'tariff_id');
    }

    public function productVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }

    public function costLot(): BelongsTo
    {
        return $this->belongsTo(InventoryCostLot::class, 'inventory_cost_lot_id');
    }
}
