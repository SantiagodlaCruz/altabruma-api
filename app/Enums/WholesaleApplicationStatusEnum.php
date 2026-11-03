<?php

declare(strict_types=1);

namespace App\Enums;

enum WholesaleApplicationStatusEnum: string
{
    case Pending = 'pending';
    case UnderReview = 'under_review';
    case Approved = 'approved';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pendiente de Revisión',
            self::UnderReview => 'En Evaluación',
            self::Approved => 'Aprobada',
            self::Rejected => 'Rechazada',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}

