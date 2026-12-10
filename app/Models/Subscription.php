<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PaymentGatewayEnum;
use App\Enums\SubscriptionStatusEnum;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Subscription extends Model
{
    use HasFactory;

    protected $fillable = [
        'uuid',
        'user_id',
        'status',
        'interval_days',
        'next_billing_date',
        'preferred_shipping_address_id',
        'payment_gateway',
        'customer_payment_method_id',
        'failed_attempts_count',
        'completed_cycles_count',
        'discount_starts_at_cycle',
        'paused_until',
        'cancelled_at',
        'cancellation_reason',
    ];

    protected static function booted(): void
    {
        static::creating(function (Subscription $sub): void {
            if (empty($sub->uuid)) {
                $sub->uuid = (string) Str::uuid();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'status' => SubscriptionStatusEnum::class,
            'payment_gateway' => PaymentGatewayEnum::class,
            'interval_days' => 'integer',
            'next_billing_date' => 'date',
            'paused_until' => 'date',
            'cancelled_at' => 'datetime',
            'failed_attempts_count' => 'integer',
            'completed_cycles_count' => 'integer',
            'discount_starts_at_cycle' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function preferredShippingAddress(): BelongsTo
    {
        return $this->belongsTo(Address::class, 'preferred_shipping_address_id');
    }

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(CustomerPaymentMethod::class, 'customer_payment_method_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SubscriptionItem::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }
}

