<?php

declare(strict_types=1);

namespace App\Enums;

enum OrderTypeEnum: string
{
    case SingleB2C = 'single_b2c';
    case SubscriptionRecurring = 'subscription_recurring';
    case WholesaleB2B = 'wholesale_b2b';

    public function label(): string
    {
        return match ($this) {
            self::SingleB2C => 'Venta Única B2C',
            self::SubscriptionRecurring => 'Suscripción Recurrente',
            self::WholesaleB2B => 'Pedido Mayorista B2B',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}

