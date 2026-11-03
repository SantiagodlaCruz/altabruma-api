<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\WholesaleApplicationStatusEnum;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WholesaleApplication extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'business_name',
        'contact_name',
        'email',
        'phone',
        'rfc',
        'city',
        'state',
        'estimated_monthly_consumption_kg',
        'espresso_machine_or_methods',
        'notes',
        'status',
        'assigned_price_list_id',
        'admin_review_notes',
        'reviewed_by_user_id',
        'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => WholesaleApplicationStatusEnum::class,
            'estimated_monthly_consumption_kg' => 'decimal:2',
            'reviewed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function assignedPriceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class, 'assigned_price_list_id');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }
}

