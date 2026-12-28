<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class DirectSale extends Model
{
    use HasFactory, SoftDeletes;

    public const PRICING_TIERS = [
        'public' => 'Público General',
        'wholesale' => 'Mayoreo',
        'reseller' => 'Revendedor',
        'special' => 'Precio Especial',
        'sample_gift' => 'Muestra / Regalo',
    ];

    public const WHOLESALE_TIERS = [
        'base' => 'Base (≤ 5 kg)',
        'gt_5kg' => 'Mayoreo (> 5 kg)',
        'gt_10kg' => 'Mayoreo (> 10 kg)',
        'gt_20kg' => 'Mayoreo (> 20 kg)',
    ];

    public const PAYMENT_STATUSES = [
        'paid' => 'Pagado',
        'pending' => 'Pendiente de cobro',
        'sample_gift' => 'Muestra / Regalo',
    ];

    public const PAYMENT_METHODS = [
        'cash' => 'Efectivo',
        'transfer' => 'Transferencia',
        'card' => 'Tarjeta',
        'none' => 'Sin cobro',
    ];

    public const DELIVERY_STATUSES = [
        'pending' => 'Pendiente de entrega',
        'delivered' => 'Entregado',
    ];

    protected $fillable = [
        'sale_number',
        'sold_at',
        'customer_name',
        'user_id',
        'pricing_tier',
        'wholesale_tier_applied',
        'payment_status',
        'payment_method',
        'paid_at',
        'delivery_status',
        'delivered_at',
        'total_weight_grams',
        'subtotal_mxn',
        'total_cost_mxn',
        'gross_profit_mxn',
        'deducted_inventory',
        'notes',
        'registered_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'sold_at' => 'date',
            'paid_at' => 'date',
            'delivered_at' => 'datetime',
            'total_weight_grams' => 'integer',
            'subtotal_mxn' => 'decimal:2',
            'total_cost_mxn' => 'decimal:2',
            'gross_profit_mxn' => 'decimal:2',
            'deducted_inventory' => 'boolean',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(DirectSaleItem::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function registeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by_user_id');
    }

    public static function generateSaleNumber(?int $year = null): string
    {
        $year = $year ?? (int) now()->format('Y');
        $prefix = "VTA-{$year}-";

        $lastNumber = static::withTrashed()
            ->where('sale_number', 'like', "{$prefix}%")
            ->orderByDesc('id')
            ->value('sale_number');

        $nextSeq = 1;
        if (is_string($lastNumber) && preg_match('/-(\d+)$/', $lastNumber, $matches)) {
            $nextSeq = ((int) $matches[1]) + 1;
        }

        return sprintf('%s%05d', $prefix, $nextSeq);
    }
}
