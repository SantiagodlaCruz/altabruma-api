<?php

declare(strict_types=1);

namespace App\Enums;

enum RoastLevelEnum: string
{
    case Light = 'light';
    case MediumLight = 'medium_light';
    case Medium = 'medium';
    case MediumDark = 'medium_dark';
    case Dark = 'dark';

    public function label(): string
    {
        return match ($this) {
            self::Light => 'Tueste Claro',
            self::MediumLight => 'Tueste Medio Claro',
            self::Medium => 'Tueste Medio',
            self::MediumDark => 'Tueste Medio Oscuro',
            self::Dark => 'Tueste Oscuro',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}

