<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Services\PostalCodeLookupService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PostalCodeSampleSeeder extends Seeder
{
    public function run(): void
    {
        $now = now()->toDateTimeString();

        $samples = [
            // 29000 - Tuxtla Gutiérrez, Chiapas (múltiples colonias)
            ['29000', '0001', 'Tuxtla Gutiérrez Centro', 'Colonia', 'Tuxtla Gutiérrez', 'Tuxtla Gutiérrez', '07', 'Urbano'],
            ['29000', '0002', 'Santo Domingo', 'Barrio', 'Tuxtla Gutiérrez', 'Tuxtla Gutiérrez', '07', 'Urbano'],
            ['29000', '0003', 'Guadalupe', 'Barrio', 'Tuxtla Gutiérrez', 'Tuxtla Gutiérrez', '07', 'Urbano'],
            ['29000', '0004', 'San Marcos', 'Barrio', 'Tuxtla Gutiérrez', 'Tuxtla Gutiérrez', '07', 'Urbano'],
            ['29000', '0005', 'Niño de Atocha', 'Barrio', 'Tuxtla Gutiérrez', 'Tuxtla Gutiérrez', '07', 'Urbano'],

            // 29030 - Tuxtla Gutiérrez, Chiapas (múltiples colonias)
            ['29030', '0011', 'Chapultepec', 'Colonia', 'Tuxtla Gutiérrez', 'Tuxtla Gutiérrez', '07', 'Urbano'],
            ['29030', '0012', 'Arboledas', 'Fraccionamiento', 'Tuxtla Gutiérrez', 'Tuxtla Gutiérrez', '07', 'Urbano'],
            ['29030', '0013', 'Moctezuma', 'Colonia', 'Tuxtla Gutiérrez', 'Tuxtla Gutiérrez', '07', 'Urbano'],

            // 29960 - Jaltenango de la Paz (Ángel Albino Corzo), Chiapas (colonia única)
            ['29960', '0021', 'Jaltenango de la Paz Centro', 'Colonia', 'Ángel Albino Corzo', 'Jaltenango de la Paz', '07', 'Semiurbano'],

            // 06600 - Cuauhtémoc, Ciudad de México
            ['06600', '0101', 'Juárez', 'Colonia', 'Cuauhtémoc', 'Ciudad de México', '09', 'Urbano'],

            // 06700 - Cuauhtémoc, Ciudad de México
            ['06700', '0102', 'Roma Norte', 'Colonia', 'Cuauhtémoc', 'Ciudad de México', '09', 'Urbano'],

            // 44100 - Guadalajara, Jalisco
            ['44100', '0201', 'Guadalajara Centro', 'Colonia', 'Guadalajara', 'Guadalajara', '14', 'Urbano'],

            // 64000 - Monterrey, Nuevo León
            ['64000', '0301', 'Monterrey Centro', 'Colonia', 'Monterrey', 'Monterrey', '19', 'Urbano'],

            // 68000 - Oaxaca de Juárez, Oaxaca
            ['68000', '0401', 'Oaxaca Centro', 'Colonia', 'Oaxaca de Juárez', 'Oaxaca de Juárez', '20', 'Urbano'],
        ];

        $rows = [];
        foreach ($samples as [$cp, $settlementId, $neighborhood, $type, $municipality, $city, $sepomexStateId, $zone]) {
            $state = PostalCodeLookupService::resolveState($sepomexStateId, '');
            $rows[] = [
                'postal_code' => $cp,
                'sepomex_settlement_id' => $settlementId,
                'neighborhood' => $neighborhood,
                'settlement_type' => $type,
                'municipality' => $municipality,
                'city' => $city,
                'state_code' => $state['code'],
                'state_name' => $state['name'],
                'sepomex_state_id' => $sepomexStateId,
                'zone' => $zone,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('postal_codes')->upsert(
            $rows,
            ['postal_code', 'sepomex_settlement_id'],
            [
                'neighborhood',
                'settlement_type',
                'municipality',
                'city',
                'state_code',
                'state_name',
                'sepomex_state_id',
                'zone',
                'updated_at',
            ]
        );

        app(PostalCodeLookupService::class)->invalidateCache();
    }
}
