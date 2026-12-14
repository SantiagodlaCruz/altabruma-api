<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\FulfillmentModeEnum;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_id',
        'product_id',
        'product_variant_id',
        'assigned_coffee_batch_id',
        'sku_snapshot',
        'product_name_snapshot',
        'variant_label_snapshot',
        'grind_type_snapshot',
        'weight_grams_snapshot',
        'fulfillment_mode_snapshot',
        'is_subscription',
        'subscription_interval_days',
        'quantity',
        'unit_price_mxn',
        'discount_amount_mxn',
        'tax_rate',
        'tax_amount_mxn',
        'line_total_mxn',
        'is_prepared',
        'prepared_at',
        'prepared_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'fulfillment_mode_snapshot' => FulfillmentModeEnum::class,
            'is_subscription' => 'boolean',
            'subscription_interval_days' => 'integer',
            'quantity' => 'integer',
            'weight_grams_snapshot' => 'decimal:2',
            'unit_price_mxn' => 'decimal:2',
            'discount_amount_mxn' => 'decimal:2',
            'tax_rate' => 'decimal:2',
            'tax_amount_mxn' => 'decimal:2',
            'line_total_mxn' => 'decimal:2',
            'is_prepared' => 'boolean',
            'prepared_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function assignedBatch(): BelongsTo
    {
        return $this->belongsTo(CoffeeBatch::class, 'assigned_coffee_batch_id');
    }

    public function preparedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by_user_id');
    }
}

