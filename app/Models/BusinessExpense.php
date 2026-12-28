<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class BusinessExpense extends Model
{
    use HasFactory, SoftDeletes;

    public const ENTRY_TYPES = [
        'expense' => 'Gasto Operativo',
        'capital_contribution' => 'Aporte de Capital',
        'withdrawal' => 'Retiro',
    ];

    public const CATEGORIES = [
        'cafe' => 'Café',
        'insumos' => 'Insumos',
        'pasajes' => 'Pasajes',
        'equipo' => 'Equipo',
        'envios' => 'Envíos',
        'digital' => 'Digital',
        'otros' => 'Otros',
    ];

    public const PAYMENT_METHODS = [
        'cash' => 'Efectivo',
        'transfer' => 'Transferencia',
        'card' => 'Tarjeta',
    ];

    protected $fillable = [
        'spent_at',
        'entry_type',
        'category',
        'responsible_label',
        'responsible_user_id',
        'description',
        'amount_mxn',
        'payment_method',
        'inventory_movement_id',
        'notes',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'spent_at' => 'date',
            'amount_mxn' => 'decimal:2',
        ];
    }

    public function responsibleUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_user_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function inventoryMovement(): BelongsTo
    {
        return $this->belongsTo(InventoryMovement::class);
    }
}
