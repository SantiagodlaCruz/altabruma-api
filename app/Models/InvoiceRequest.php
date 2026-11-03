<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvoiceRequest extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_id',
        'tax_profile_id',
        'rfc_snapshot',
        'legal_name_snapshot',
        'tax_regime_snapshot',
        'fiscal_postal_code_snapshot',
        'cfdi_use_code',
        'payment_form_sat_code',
        'payment_method_sat_code',
        'status',
        'provider',
        'cfdi_uuid',
        'xml_file_path',
        'pdf_file_path',
        'admin_notes',
        'stamped_at',
        'processed_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'stamped_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function taxProfile(): BelongsTo
    {
        return $this->belongsTo(TaxProfile::class);
    }

    public function processedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'processed_by_user_id');
    }
}

