<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\PostalCodeSampleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PostalCodeLookupTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_lookup_existing_postal_code_with_multiple_neighborhoods(): void
    {
        $this->seed(PostalCodeSampleSeeder::class);

        $response = $this->getJson('/api/v1/catalog/postal-codes/29000');

        $response->assertStatus(200)
            ->assertJson([
                'postal_code' => '29000',
                'state_code' => 'CHIS',
                'state_name' => 'Chiapas',
                'municipality' => 'Tuxtla Gutiérrez',
                'city' => 'Tuxtla Gutiérrez',
            ])
            ->assertJsonStructure([
                'postal_code',
                'state_code',
                'state_name',
                'municipality',
                'city',
                'neighborhoods',
                'settlements' => [
                    '*' => ['name', 'type', 'zone'],
                ],
            ]);

        $this->assertGreaterThan(1, count($response->json('neighborhoods')));
        $this->assertContains('Tuxtla Gutiérrez Centro', $response->json('neighborhoods'));
    }

    public function test_returns_404_when_postal_code_is_not_found(): void
    {
        $response = $this->getJson('/api/v1/catalog/postal-codes/99999');

        $response->assertStatus(404)
            ->assertJsonStructure(['message']);
    }

    public function test_returns_422_for_invalid_postal_code_format(): void
    {
        $response = $this->getJson('/api/v1/catalog/postal-codes/2900a');

        $response->assertStatus(422)
            ->assertJsonStructure(['message', 'errors' => ['postal_code']]);
    }

    public function test_sepomex_import_command_parses_latin1_file_and_invalidates_cache(): void
    {
        $this->seed(PostalCodeSampleSeeder::class);

        // Warm cache on existing postal code
        $this->getJson('/api/v1/catalog/postal-codes/29000')->assertStatus(200);

        $tmpFile = tempnam(sys_get_temp_dir(), 'sepomex_test_');
        $this->assertNotFalse($tmpFile);

        $utf8Content = implode("\n", [
            'El Catálogo Nacional de Códigos Postales, es elaborado por Correos de México.',
            'd_codigo|d_asenta|d_tipo_asenta|D_mnpio|d_estado|d_ciudad|d_CP|c_estado|c_oficina|c_CP|c_tipo_asenta|c_mnpio|id_asenta_cpcons|d_zona|c_cve_ciudad',
            '29200|San Cristóbal Centro|Colonia|San Cristóbal de las Casas|Chiapas|San Cristóbal de las Casas|29201|07|29201||09|078|0001|Urbano|03',
            '29200|Barrio de Guadalupe|Barrio|San Cristóbal de las Casas|Chiapas|San Cristóbal de las Casas|29201|07|29201||02|078|0002|Urbano|03',
        ])."\n";

        $latin1Content = mb_convert_encoding($utf8Content, 'Windows-1252', 'UTF-8');
        file_put_contents($tmpFile, $latin1Content);

        try {
            $this->artisan('sepomex:import', [
                'file' => $tmpFile,
                '--fresh' => true,
            ])->assertExitCode(0);

            // Cache should be invalidated after --fresh import so old CP disappears
            $this->getJson('/api/v1/catalog/postal-codes/29000')->assertStatus(404);

            // Newly imported Latin-1 CP should return properly converted UTF-8
            $this->getJson('/api/v1/catalog/postal-codes/29200')
                ->assertStatus(200)
                ->assertJson([
                    'postal_code' => '29200',
                    'state_code' => 'CHIS',
                    'state_name' => 'Chiapas',
                    'city' => 'San Cristóbal de las Casas',
                ]);

            $neighborhoods = $this->getJson('/api/v1/catalog/postal-codes/29200')->json('neighborhoods');
            $this->assertContains('San Cristóbal Centro', $neighborhoods);
            $this->assertContains('Barrio de Guadalupe', $neighborhoods);
        } finally {
            @unlink($tmpFile);
        }
    }
}
