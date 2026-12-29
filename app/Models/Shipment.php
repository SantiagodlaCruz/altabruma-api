<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ShipmentProviderTypeEnum;
use App\Enums\ShipmentStatusEnum;
use App\Models\Concerns\HasAttachments;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Shipment extends Model
{
    use HasAttachments, HasFactory;

    protected $hidden = [
        'attachments',
    ];

    protected $fillable = [
        'uuid',
        'order_id',
        'provider_type',
        'carrier_code',
        'carrier_name',
        'service_level_name',
        'external_shipment_id',
        'tracking_number',
        'tracking_url',
        'label_file_url',
        'quoted_cost_mxn',
        'actual_label_cost_mxn',
        'packages_count',
        'total_weight_kg',
        'dimensions_snapshot',
        'status',
        'estimated_delivery_date',
        'shipped_at',
        'delivered_at',
        'created_by_user_id',
        'notes',
    ];

    protected static function booted(): void
    {
        static::creating(function (Shipment $shipment): void {
            if (empty($shipment->uuid)) {
                $shipment->uuid = (string) Str::uuid();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'provider_type' => ShipmentProviderTypeEnum::class,
            'status' => ShipmentStatusEnum::class,
            'quoted_cost_mxn' => 'decimal:2',
            'actual_label_cost_mxn' => 'decimal:2',
            'packages_count' => 'integer',
            'total_weight_kg' => 'decimal:3',
            'dimensions_snapshot' => 'array',
            'estimated_delivery_date' => 'date',
            'shipped_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function trackingEvents(): HasMany
    {
        return $this->hasMany(ShipmentTrackingEvent::class)->orderBy('occurred_at', 'desc');
    }
}

