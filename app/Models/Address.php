<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Address extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'user_id',
        'label',
        'recipient_name',
        'recipient_phone',
        'street',
        'ext_number',
        'int_number',
        'neighborhood',
        'city',
        'municipality',
        'state_code',
        'state_name',
        'postal_code',
        'country_code',
        'delivery_references',
        'is_default_shipping',
    ];

    protected function casts(): array
    {
        return [
            'is_default_shipping' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

