<?php

declare(strict_types=1);

namespace App\Enums;

enum OrderStatusEnum: string
{
    case PendingPayment = 'pending_payment';
    case PaymentConfirmed = 'payment_confirmed';
    case InRoastingGrind = 'in_roasting_grind';
    case ReadyForPickup = 'ready_for_pickup';
    case Shipped = 'shipped';
    case Delivered = 'delivered';
    case Cancelled = 'cancelled';
    case Refunded = 'refunded';

    public function label(): string
    {
        return match ($this) {
            self::PendingPayment => 'Pendiente de Pago',
            self::PaymentConfirmed => 'Pago Confirmado',
            self::InRoastingGrind => 'En Preparación / Tueste y Molienda',
            self::ReadyForPickup => 'Listo para Entrega Local',
            self::Shipped => 'Enviado',
            self::Delivered => 'Entregado',
            self::Cancelled => 'Cancelado',
            self::Refunded => 'Reembolsado',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}

