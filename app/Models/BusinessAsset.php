<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasAttachments;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class BusinessAsset extends Model
{
    use HasAttachments, HasFactory, SoftDeletes;

    public const CATEGORIES = [
        'empaque_produccion' => 'Empaque y Producción',
        'contenido_foto_video' => 'Contenido (Foto / Audio / Video)',
        'eventos_stand' => 'Eventos y Stand',
        'computo_oficina' => 'Cómputo y Oficina',
        'otros' => 'Otros',
    ];

    public const STATUSES = [
        'active' => 'En uso',
        'maintenance' => 'En mantenimiento',
        'retired' => 'Dado de baja',
    ];

    protected $fillable = [
        'asset_code',
        'name',
        'category',
        'brand_model',
        'serial_number',
        'quantity',
        'unit_cost_mxn',
        'total_cost_mxn',
        'acquired_at',
        'status',
        'location_or_holder',
        'responsible_user_id',
        'business_expense_id',
        'notes',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_cost_mxn' => 'decimal:2',
            'total_cost_mxn' => 'decimal:2',
            'acquired_at' => 'date',
        ];
    }

    public static function generateAssetCode(): string
    {
        $next = ((int) static::withTrashed()->max('id')) + 1;
        do {
            $code = 'EQP-' . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
            $exists = static::withTrashed()->where('asset_code', $code)->exists();
            $next++;
        } while ($exists);

        return $code;
    }

    public function responsibleUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_user_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function businessExpense(): BelongsTo
    {
        return $this->belongsTo(BusinessExpense::class, 'business_expense_id');
    }
}
