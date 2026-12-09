<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\PostalCode;
use Illuminate\Support\Facades\Cache;

class PostalCodeLookupService
{
    public const CACHE_VERSION_KEY = 'postal_code_cache_version';

    /**
     * Mapeo oficial de c_estado (SEPOMEX 01..32) hacia códigos de estado usados en Altabruma.
     */
    public const SEPOMEX_STATES = [
        '01' => ['code' => 'AGS', 'name' => 'Aguascalientes'],
        '02' => ['code' => 'BC', 'name' => 'Baja California'],
        '03' => ['code' => 'BCS', 'name' => 'Baja California Sur'],
        '04' => ['code' => 'CAMP', 'name' => 'Campeche'],
        '05' => ['code' => 'COAH', 'name' => 'Coahuila'],
        '06' => ['code' => 'COL', 'name' => 'Colima'],
        '07' => ['code' => 'CHIS', 'name' => 'Chiapas'],
        '08' => ['code' => 'CHIH', 'name' => 'Chihuahua'],
        '09' => ['code' => 'CDMX', 'name' => 'Ciudad de México'],
        '10' => ['code' => 'DGO', 'name' => 'Durango'],
        '11' => ['code' => 'GTO', 'name' => 'Guanajuato'],
        '12' => ['code' => 'GRO', 'name' => 'Guerrero'],
        '13' => ['code' => 'HGO', 'name' => 'Hidalgo'],
        '14' => ['code' => 'JAL', 'name' => 'Jalisco'],
        '15' => ['code' => 'MEX', 'name' => 'Estado de México'],
        '16' => ['code' => 'MICH', 'name' => 'Michoacán'],
        '17' => ['code' => 'MOR', 'name' => 'Morelos'],
        '18' => ['code' => 'NAY', 'name' => 'Nayarit'],
        '19' => ['code' => 'NL', 'name' => 'Nuevo León'],
        '20' => ['code' => 'OAX', 'name' => 'Oaxaca'],
        '21' => ['code' => 'PUE', 'name' => 'Puebla'],
        '22' => ['code' => 'QRO', 'name' => 'Querétaro'],
        '23' => ['code' => 'QROO', 'name' => 'Quintana Roo'],
        '24' => ['code' => 'SLP', 'name' => 'San Luis Potosí'],
        '25' => ['code' => 'SIN', 'name' => 'Sinaloa'],
        '26' => ['code' => 'SON', 'name' => 'Sonora'],
        '27' => ['code' => 'TAB', 'name' => 'Tabasco'],
        '28' => ['code' => 'TAMPS', 'name' => 'Tamaulipas'],
        '29' => ['code' => 'TLAX', 'name' => 'Tlaxcala'],
        '30' => ['code' => 'VER', 'name' => 'Veracruz'],
        '31' => ['code' => 'YUC', 'name' => 'Yucatán'],
        '32' => ['code' => 'ZAC', 'name' => 'Zacatecas'],
    ];

    /**
     * Traduce el c_estado de SEPOMEX a state_code y state_name normalizados.
     *
     * @return array{code: string, name: string}
     */
    public static function resolveState(string $sepomexStateId, string $fallbackName): array
    {
        $padded = str_pad(trim($sepomexStateId), 2, '0', STR_PAD_LEFT);

        if (isset(self::SEPOMEX_STATES[$padded])) {
            return self::SEPOMEX_STATES[$padded];
        }

        $cleanFallback = trim($fallbackName);
        $fallbackCode = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $cleanFallback) ?: 'MX', 0, 4));

        return [
            'code' => $fallbackCode,
            'name' => $cleanFallback !== '' ? $cleanFallback : 'México',
        ];
    }

    /**
     * Invalida todas las entradas en caché incrementando la versión de caché de códigos postales.
     */
    public function invalidateCache(): void
    {
        if (! Cache::has(self::CACHE_VERSION_KEY)) {
            Cache::forever(self::CACHE_VERSION_KEY, 1);
        }

        Cache::increment(self::CACHE_VERSION_KEY);
    }

    /**
     * Consulta un código postal de 5 dígitos en la base local de SEPOMEX.
     */
    public function lookup(string $postalCode): ?array
    {
        $normalized = trim($postalCode);
        $version = (int) Cache::get(self::CACHE_VERSION_KEY, 1);
        $cacheKey = "postal_code:v{$version}:{$normalized}";

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $rows = PostalCode::where('postal_code', $normalized)
            ->orderBy('neighborhood')
            ->get();

        if ($rows->isEmpty()) {
            return null;
        }

        $first = $rows->first();

        $result = [
            'postal_code' => $first->postal_code,
            'state_code' => $first->state_code,
            'state_name' => $first->state_name,
            'municipality' => $first->municipality,
            'city' => $first->city ?: $first->municipality,
            'neighborhoods' => $rows->pluck('neighborhood')->unique()->values()->all(),
            'settlements' => $rows->map(fn (PostalCode $row): array => [
                'name' => $row->neighborhood,
                'type' => $row->settlement_type,
                'zone' => $row->zone,
            ])->values()->all(),
        ];

        Cache::put($cacheKey, $result, now()->addHours(24));

        return $result;
    }
}
