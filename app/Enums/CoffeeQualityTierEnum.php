<?php

declare(strict_types=1);

namespace App\Enums;

enum CoffeeQualityTierEnum: string
{
    case Specialty85Plus = 'specialty_85_plus';
    case MicroLotReserve = 'micro_lot_reserve';
    case GourmetHouse = 'gourmet_house';
    case CommercialB2B = 'commercial_b2b';

    public function label(): string
    {
        return match ($this) {
            self::Specialty85Plus => 'Especialidad 85+ SCA',
            self::MicroLotReserve => 'Micro-Lote Reserva',
            self::GourmetHouse => 'Gourmet de la Casa',
            self::CommercialB2B => 'Comercial Mayorista B2B',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}

