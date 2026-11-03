<?php

declare(strict_types=1);

namespace App\Enums;

enum FulfillmentModeEnum: string
{
    case PrePacked = 'pre_packed';
    case OnDemandFromBulk = 'on_demand_from_bulk';

    public function label(): string
    {
        return match ($this) {
            self::PrePacked => 'Pre-Empacado (Stock Directo)',
            self::OnDemandFromBulk => 'Bajo Demanda (Granel + Molienda/Empaque)',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}

