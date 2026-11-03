<?php

declare(strict_types=1);

namespace App\Enums;

enum PaymentMethodTypeEnum: string
{
    case Card = 'card';
    case SpeiTransfer = 'spei_transfer';
    case CashVoucher = 'cash_voucher';
    case Wallet = 'wallet';

    public function label(): string
    {
        return match ($this) {
            self::Card => 'Tarjeta de Crédito / Débito',
            self::SpeiTransfer => 'Transferencia SPEI',
            self::CashVoucher => 'Pago en Efectivo (OXXO / PayCash)',
            self::Wallet => 'Billetera Digital (Apple Pay / Google Pay)',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}

