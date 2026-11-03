<?php

declare(strict_types=1);

namespace App\Enums;

enum ProductTypeEnum: string
{
    case Coffee = 'coffee';
    case Accessory = 'accessory';
    case Bundle = 'bundle';

    public function label(): string
    {
        return match ($this) {
            self::Coffee => 'Café de Especialidad',
            self::Accessory => 'Accesorio / Equipamiento',
            self::Bundle => 'Kit / Paquete',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}

