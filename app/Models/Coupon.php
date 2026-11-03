<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Coupon extends Model
{
    use HasFactory;

    protected $fillable = [
        'code',
        'description',
        'discount_type',
        'discount_value',
        'min_subtotal_mxn',
        'max_discount_mxn',
        'applies_to_subscriptions',
        'applies_to_wholesale',
        'usage_limit_total',
        'usage_limit_per_user',
        'times_used',
        'starts_at',
        'expires_at',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'discount_value' => 'decimal:2',
            'min_subtotal_mxn' => 'decimal:2',
            'max_discount_mxn' => 'decimal:2',
            'applies_to_subscriptions' => 'boolean',
            'applies_to_wholesale' => 'boolean',
            'usage_limit_total' => 'integer',
            'usage_limit_per_user' => 'integer',
            'times_used' => 'integer',
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function isValid(?float $subtotal = null): bool
    {
        if (! $this->is_active) {
            return false;
        }

        $now = now();
        if ($this->starts_at && $now->lt($this->starts_at)) {
            return false;
        }

        if ($this->expires_at && $now->gt($this->expires_at)) {
            return false;
        }

        if ($this->usage_limit_total && $this->times_used >= $this->usage_limit_total) {
            return false;
        }

        if ($subtotal !== null && $subtotal < (float) $this->min_subtotal_mxn) {
            return false;
        }

        return true;
    }
}

