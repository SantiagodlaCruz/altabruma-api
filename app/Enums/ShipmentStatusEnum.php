<?php

declare(strict_types=1);

namespace App\Enums;

enum ShipmentStatusEnum: string
{
    case PendingGeneration = 'pending_generation';
    case LabelCreated = 'label_created';
    case PickupScheduled = 'pickup_scheduled';
    case PickedUp = 'picked_up';
    case InTransit = 'in_transit';
    case OutForDelivery = 'out_for_delivery';
    case Delivered = 'delivered';
    case DeliveryAttemptFailed = 'delivery_attempt_failed';
    case Exception = 'exception';
    case ReturnedToSender = 'returned_to_sender';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::PendingGeneration => 'Pendiente de Generación de Guía',
            self::LabelCreated => 'Guía Creada',
            self::PickupScheduled => 'Recolección Programada',
            self::PickedUp => 'Recolectado por Paquetería',
            self::InTransit => 'En Tránsito',
            self::OutForDelivery => 'En Ruta de Entrega',
            self::Delivered => 'Entregado',
            self::DeliveryAttemptFailed => 'Intento de Entrega Fallido',
            self::Exception => 'Excepción en Envío',
            self::ReturnedToSender => 'Devuelto a Origen',
            self::Cancelled => 'Cancelado',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}

