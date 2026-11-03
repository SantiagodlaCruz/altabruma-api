<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PaymentGatewayEnum;
use App\Enums\PaymentMethodTypeEnum;
use App\Enums\PaymentStatusEnum;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Payment extends Model
{
    use HasFactory;

    protected $fillable = [
        'uuid',
        'order_id',
        'gateway',
        'payment_method_type',
        'gateway_payment_intent_id',
        'gateway_charge_id',
        'status',
        'amount_mxn',
        'gateway_fee_mxn',
        'gateway_fee_vat_mxn',
        'net_received_mxn',
        'spei_clabe_reference',
        'spei_bank_name',
        'cash_voucher_reference',
        'cash_voucher_url',
        'expires_at',
        'paid_at',
        'failure_code',
        'failure_message',
        'raw_gateway_response',
    ];

    protected static function booted(): void
    {
        static::creating(function (Payment $payment): void {
            if (empty($payment->uuid)) {
                $payment->uuid = (string) Str::uuid();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'gateway' => PaymentGatewayEnum::class,
            'payment_method_type' => PaymentMethodTypeEnum::class,
            'status' => PaymentStatusEnum::class,
            'amount_mxn' => 'decimal:2',
            'gateway_fee_mxn' => 'decimal:2',
            'gateway_fee_vat_mxn' => 'decimal:2',
            'net_received_mxn' => 'decimal:2',
            'raw_gateway_response' => 'array',
            'expires_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}

