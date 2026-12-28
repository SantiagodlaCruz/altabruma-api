<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CashRegisterCut extends Model
{
    use HasFactory;

    public const CUT_TYPES = [
        'weekly' => 'Semanal',
        'monthly' => 'Mensual',
        'custom' => 'Personalizado',
    ];

    public const STATUS_LABELS = [
        'balanced' => 'Cuadrada',
        'surplus' => 'Sobrante',
        'shortage' => 'Faltante',
    ];

    protected $fillable = [
        'cut_number',
        'cut_type',
        'period_start',
        'period_end',
        'opening_balance_mxn',
        'online_revenue_mxn',
        'direct_sales_revenue_mxn',
        'capital_contributions_mxn',
        'total_expenses_mxn',
        'withdrawals_mxn',
        'expected_balance_mxn',
        'actual_counted_mxn',
        'difference_mxn',
        'status',
        'notes',
        'closed_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'opening_balance_mxn' => 'decimal:2',
            'online_revenue_mxn' => 'decimal:2',
            'direct_sales_revenue_mxn' => 'decimal:2',
            'capital_contributions_mxn' => 'decimal:2',
            'total_expenses_mxn' => 'decimal:2',
            'withdrawals_mxn' => 'decimal:2',
            'expected_balance_mxn' => 'decimal:2',
            'actual_counted_mxn' => 'decimal:2',
            'difference_mxn' => 'decimal:2',
        ];
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by_user_id');
    }

    public static function generateCutNumber(?int $year = null): string
    {
        $year = $year ?? (int) now()->format('Y');
        $prefix = "CRT-{$year}-";

        $lastNumber = static::where('cut_number', 'like', "{$prefix}%")
            ->orderByDesc('id')
            ->value('cut_number');

        $nextSeq = 1;
        if (is_string($lastNumber) && preg_match('/-(\d+)$/', $lastNumber, $matches)) {
            $nextSeq = ((int) $matches[1]) + 1;
        }

        return sprintf('%s%05d', $prefix, $nextSeq);
    }
}
