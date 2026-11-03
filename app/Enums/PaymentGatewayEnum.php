<?php

declare(strict_types=1);

namespace App\Enums;

enum PaymentGatewayEnum: string
{
    case Stripe = 'stripe';
    case MercadoPago = 'mercadopago';
    case Cheqpay = 'cheqpay';
    case Openpay = 'openpay';
    case ManualSpei = 'manual_spei';

    public function label(): string
    {
        return match ($this) {
            self::Stripe => 'Stripe México',
            self::MercadoPago => 'Mercado Pago',
            self::Cheqpay => 'Cheqpay',
            self::Openpay => 'Openpay',
            self::ManualSpei => 'Transferencia Directa SPEI Manual',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}

