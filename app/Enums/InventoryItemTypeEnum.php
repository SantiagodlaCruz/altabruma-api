<?php

declare(strict_types=1);

namespace App\Enums;

enum InventoryItemTypeEnum: string
{
    case GreenCoffeeBulk = 'green_coffee_bulk';
    case RoastedCoffeeBulk = 'roasted_coffee_bulk';
    case PackagedCoffeeBag = 'packaged_coffee_bag';
    case PackagingSupply = 'packaging_supply';
    case AccessoryUnit = 'accessory_unit';

    public function label(): string
    {
        return match ($this) {
            self::GreenCoffeeBulk => 'Café Verde a Granel (g)',
            self::RoastedCoffeeBulk => 'Café Tostado a Granel (g)',
            self::PackagedCoffeeBag => 'Bolsa de Café Empacada',
            self::PackagingSupply => 'Insumo de Empaque (Bolsa, Válvula, Etiqueta)',
            self::AccessoryUnit => 'Accesorio / Equipamiento',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}

