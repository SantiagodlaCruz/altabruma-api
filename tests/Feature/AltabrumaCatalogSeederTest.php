<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\AltabrumaCatalogSeeder;
use Database\Seeders\OrderSettingsSeeder;
use Database\Seeders\PermissionAndRoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AltabrumaCatalogSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_official_catalog_seeder_is_idempotent_and_matches_public_price_list(): void
    {
        $this->seed(PermissionAndRoleSeeder::class);
        $this->seed(OrderSettingsSeeder::class);

        // Ejecutar dos veces para comprobar idempotencia
        $this->seed(AltabrumaCatalogSeeder::class);
        $this->seed(AltabrumaCatalogSeeder::class);

        $response = $this->getJson('/api/v1/catalog/products');

        $response->assertStatus(200)
            ->assertJsonCount(3, 'data');

        $products = collect($response->json('data'))->keyBy('slug');

        $this->assertTrue($products->has('cafe-molido-premium'));
        $this->assertTrue($products->has('cafe-premium-en-grano'));
        $this->assertTrue($products->has('cafe-tradicional'));

        $allVariants = collect($response->json('data'))
            ->flatMap(fn (array $p): array => $p['variants'])
            ->keyBy('sku');

        $this->assertCount(9, $allVariants);

        $expectedPrices = [
            'ALT-PREM-MOL-1000G' => 450.0,
            'ALT-PREM-MOL-500G' => 245.0,
            'ALT-PREM-MOL-250G' => 135.0,
            'ALT-PREM-GRN-1000G' => 435.0,
            'ALT-PREM-GRN-500G' => 230.0,
            'ALT-PREM-GRN-250G' => 120.0,
            'ALT-TRAD-MOL-1000G' => 285.0,
            'ALT-TRAD-MOL-500G' => 150.0,
            'ALT-TRAD-MOL-250G' => 85.0,
        ];

        foreach ($expectedPrices as $sku => $price) {
            $this->assertTrue($allVariants->has($sku), "Falta SKU esperado: {$sku}");
            $this->assertSame($price, (float) $allVariants->get($sku)['pricing']['base_price_mxn']);
        }

        // Verificar que ninguna variante tenga precio $0 (Muestra excluida)
        foreach ($allVariants as $variant) {
            $this->assertGreaterThan(0.0, (float) $variant['pricing']['base_price_mxn']);
        }

        // Verificar que un invitado pueda agregar al carrito y generar orden con inventario sembrado
        $guestToken = (string) Str::uuid();
        $variantId = $allVariants->get('ALT-PREM-GRN-1000G')['id'];

        $this->withHeader('X-Guest-Cart-Token', $guestToken)
            ->postJson('/api/v1/cart/items', [
                'product_variant_id' => $variantId,
                'quantity' => 1,
            ])
            ->assertStatus(201);

        $this->withHeader('X-Guest-Cart-Token', $guestToken)
            ->postJson('/api/v1/checkout/place-order', [
                'gateway' => 'stripe',
                'payment_method_type' => 'spei_transfer',
                'guest_name' => 'Cliente Catálogo',
                'guest_email' => 'catalogo@example.com',
                'guest_phone' => '9611234567',
                'shipping_address' => [
                    'recipient_name' => 'Cliente Catálogo',
                    'recipient_phone' => '9611234567',
                    'street' => 'Av. Central',
                    'ext_number' => '100',
                    'neighborhood' => 'Centro',
                    'city' => 'Tuxtla Gutiérrez',
                    'state_code' => 'CHIS',
                    'state_name' => 'Chiapas',
                    'postal_code' => '29000',
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('order.financials.subtotal_mxn', 435);
    }
}
