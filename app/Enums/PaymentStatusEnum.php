<?php

declare(strict_types=1);

namespace App\Enums;

enum PaymentStatusEnum: string
{
    case Pending = 'pending';
    case RequiresCustomerAction = 'requires_customer_action';
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case Refunded = 'refunded';
    case PartiallyRefunded = 'partially_refunded';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pendiente',
            self::RequiresCustomerAction => 'Acción Requerida (3D Secure / Referencia)',
            self::Processing => 'En Proceso',
            self::Succeeded => 'Exitoso / Pagado',
            self::Failed => 'Fallido / Declinado',
            self::Cancelled => 'Cancelado',
            self::Refunded => 'Reembolsado',
            self::PartiallyRefunded => 'Parcialmente Reembolsado',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}

