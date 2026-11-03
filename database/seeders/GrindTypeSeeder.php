<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\GrindType;
use Illuminate\Database\Seeder;

class GrindTypeSeeder extends Seeder
{
    public function run(): void
    {
        $types = [
            [
                'code' => 'whole_bean',
                'name' => 'Grano Entero (Sin Moler)',
                'coarse_level' => 10,
                'description' => 'Ideal si cuentas con molino propio en casa o cafetería para máxima frescura.',
                'sort_order' => 1,
            ],
            [
                'code' => 'cold_brew',
                'name' => 'Cold Brew (Muy Gruesa)',
                'coarse_level' => 9,
                'description' => 'Extracción en frío por inmersión prolongada (12 a 24 horas).',
                'sort_order' => 2,
            ],
            [
                'code' => 'french_press',
                'name' => 'Prensa Francesa (Gruesa)',
                'coarse_level' => 8,
                'description' => 'Molienda gruesa para filtrado por émbolo sin sedimentos en taza.',
                'sort_order' => 3,
            ],
            [
                'code' => 'chemex',
                'name' => 'Chemex (Media Gruesa)',
                'coarse_level' => 7,
                'description' => 'Filtro grueso de papel para una taza muy limpia y aromática.',
                'sort_order' => 4,
            ],
            [
                'code' => 'v60',
                'name' => 'V60 / Kalita Wave (Media Fina)',
                'coarse_level' => 6,
                'description' => 'Métodos de goteo cónico que resaltan acidez brillante y notas florales/frutales.',
                'sort_order' => 5,
            ],
            [
                'code' => 'percolator',
                'name' => 'Cafetera de Filtro / Goteo Eléctrica (Media)',
                'coarse_level' => 5,
                'description' => 'El estándar para cafeteras caseras automáticas de filtro plano o cono.',
                'sort_order' => 6,
            ],
            [
                'code' => 'aeropress',
                'name' => 'AeroPress (Fina - Media)',
                'coarse_level' => 4,
                'description' => 'Versatilidad con extracción por presión manual.',
                'sort_order' => 7,
            ],
            [
                'code' => 'moka_pot',
                'name' => 'Cafetera Moka / Italiana (Fina)',
                'coarse_level' => 3,
                'description' => 'Extracción por vapor de agua para un café de cuerpo denso e intenso.',
                'sort_order' => 8,
            ],
            [
                'code' => 'espresso',
                'name' => 'Espresso (Muy Fina)',
                'coarse_level' => 2,
                'description' => 'Molienda fina compactable para máquinas de bomba de 9 a 15 bares.',
                'sort_order' => 9,
            ],
        ];

        foreach ($types as $type) {
            GrindType::updateOrCreate(['code' => $type['code']], $type);
        }
    }
}

