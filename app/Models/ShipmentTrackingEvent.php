<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ShipmentStatusEnum;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShipmentTrackingEvent extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $fillable = [
        'shipment_id',
        'status_mapped',
        'carrier_status_code',
        'description',
        'location_city',
        'occurred_at',
        'source',
        'raw_payload',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'status_mapped' => ShipmentStatusEnum::class,
            'occurred_at' => 'datetime',
            'created_at' => 'datetime',
            'raw_payload' => 'array',
        ];
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }
}

