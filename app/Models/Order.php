<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\OrderStatusEnum;
use App\Enums\OrderTypeEnum;
use App\Models\Concerns\HasAttachments;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Order extends Model
{
    use HasAttachments, HasFactory, SoftDeletes;

    protected $fillable = [
        'order_number',
        'public_tracking_token',
        'user_id',
        'is_guest_order',
        'guest_name',
        'guest_email',
        'guest_phone',
        'order_type',
        'subscription_id',
        'coupon_id',
        'coupon_code_snapshot',
        'status',
        'subtotal_mxn',
        'discount_total_mxn',
        'shipping_total_mxn',
        'shipping_tax_mxn',
        'items_tax_total_mxn',
        'grand_total_mxn',
        'total_weight_grams',
        'shipping_address_snapshot',
        'customer_notes',
        'internal_admin_notes',
        'requires_cfdi_invoice',
        'stock_reserved_until',
        'paid_at',
        'cancelled_at',
    ];

    protected static function booted(): void
    {
        static::creating(function (Order $order): void {
            if (empty($order->public_tracking_token)) {
                $order->public_tracking_token = (string) Str::uuid();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'order_type' => OrderTypeEnum::class,
            'status' => OrderStatusEnum::class,
            'is_guest_order' => 'boolean',
            'requires_cfdi_invoice' => 'boolean',
            'subtotal_mxn' => 'decimal:2',
            'discount_total_mxn' => 'decimal:2',
            'shipping_total_mxn' => 'decimal:2',
            'shipping_tax_mxn' => 'decimal:2',
            'items_tax_total_mxn' => 'decimal:2',
            'grand_total_mxn' => 'decimal:2',
            'total_weight_grams' => 'decimal:2',
            'shipping_address_snapshot' => 'array',
            'stock_reserved_until' => 'datetime',
            'paid_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class);
    }

    public function invoiceRequest(): HasOne
    {
        return $this->hasOne(InvoiceRequest::class);
    }

    public function isTaxInclusivePricing(): bool
    {
        $totalTax = (float) $this->items_tax_total_mxn + (float) $this->shipping_tax_mxn;
        if ($totalTax <= 0.0001) {
            return true;
        }

        $inclusiveExpected = round(
            ((float) $this->subtotal_mxn - (float) $this->discount_total_mxn) + (float) $this->shipping_total_mxn,
            2
        );

        return abs((float) $this->grand_total_mxn - $inclusiveExpected) <= 0.05;
    }

    public function productsRevenueMxn(): float
    {
        $netItems = (float) $this->subtotal_mxn - (float) $this->discount_total_mxn;

        return $this->isTaxInclusivePricing()
            ? round($netItems, 2)
            : round($netItems + (float) $this->items_tax_total_mxn, 2);
    }

    public function shippingRevenueMxn(): float
    {
        return $this->isTaxInclusivePricing()
            ? round((float) $this->shipping_total_mxn, 2)
            : round((float) $this->shipping_total_mxn + (float) $this->shipping_tax_mxn, 2);
    }

    public function shippingNetBaseMxn(): float
    {
        return $this->isTaxInclusivePricing()
            ? round(max(0.0, (float) $this->shipping_total_mxn - (float) $this->shipping_tax_mxn), 2)
            : round((float) $this->shipping_total_mxn, 2);
    }
}

