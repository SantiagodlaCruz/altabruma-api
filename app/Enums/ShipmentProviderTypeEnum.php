<?php

declare(strict_types=1);

namespace App\Enums;

enum ShipmentProviderTypeEnum: string
{
    case EnviaComApi = 'envia_com_api';
    case EnviatodoApi = 'enviatodo_api';
    case SkydropxApi = 'skydropx_api';
    case ManualExternalPlatform = 'manual_external_platform';
    case LocalOwnDelivery = 'local_own_delivery';

    public function label(): string
    {
        return match ($this) {
            self::EnviaComApi => 'Envia.com API',
            self::EnviatodoApi => 'Enviatodo.com API',
            self::SkydropxApi => 'Skydropx API',
            self::ManualExternalPlatform => 'Guía Manual (Plataforma Externa)',
            self::LocalOwnDelivery => 'Entrega Local Propia',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}

