<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Address;
use App\Models\CustomerPaymentMethod;
use App\Models\User;
use Database\Seeders\PermissionAndRoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CustomerAccountTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionAndRoleSeeder::class);
    }

    public function test_user_can_update_profile_and_password(): void
    {
        $user = User::factory()->create([
            'name' => 'Santiago Original',
            'email' => 'santiago@example.com',
            'phone' => '9611234567',
            'password' => Hash::make('Password123!'),
        ]);
        $user->assignRole('customer');
        $token = $user->createToken('test')->plainTextToken;

        $profileResponse = $this->withToken($token)->patchJson('/api/v1/account/profile', [
            'name' => 'Santiago De La Cruz',
            'email' => 'santiago@example.com',
            'phone' => '9617654321',
        ]);

        $profileResponse->assertStatus(200)
            ->assertJsonPath('user.name', 'Santiago De La Cruz')
            ->assertJsonPath('user.phone', '9617654321');

        // Contraseña actual incorrecta -> 422
        $this->withToken($token)->patchJson('/api/v1/account/password', [
            'current_password' => 'WrongPass1!',
            'password' => 'NewPass123!',
            'password_confirmation' => 'NewPass123!',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['current_password']);

        // Contraseña actual correcta -> 200
        $this->withToken($token)->patchJson('/api/v1/account/password', [
            'current_password' => 'Password123!',
            'password' => 'NewPass123!',
            'password_confirmation' => 'NewPass123!',
        ])->assertStatus(200);

        $this->assertTrue(Hash::check('NewPass123!', $user->fresh()->password));
    }

    public function test_user_can_manage_addresses_and_cannot_touch_others(): void
    {
        $userA = User::factory()->create(['email' => 'addr-a@example.com']);
        $userA->assignRole('customer');
        $tokenA = $userA->createToken('test')->plainTextToken;

        $userB = User::factory()->create(['email' => 'addr-b@example.com']);
        $userB->assignRole('customer');

        $otherAddress = Address::create([
            'user_id' => $userB->id,
            'recipient_name' => 'Usuario B',
            'recipient_phone' => '5511223344',
            'street' => 'Reforma',
            'ext_number' => '100',
            'neighborhood' => 'Juárez',
            'city' => 'Ciudad de México',
            'municipality' => 'Cuauhtémoc',
            'state_code' => 'CDMX',
            'state_name' => 'Ciudad de México',
            'postal_code' => '06600',
            'country_code' => 'MX',
            'is_default_shipping' => true,
        ]);

        // Primera dirección se vuelve predeterminada automáticamente
        $firstRes = $this->withToken($tokenA)->postJson('/api/v1/account/addresses', [
            'label' => 'Casa',
            'recipient_name' => 'Santiago',
            'recipient_phone' => '9611234567',
            'street' => 'Av. Central',
            'ext_number' => '124',
            'neighborhood' => 'Centro',
            'city' => 'Tuxtla Gutiérrez',
            'state_code' => 'CHIS',
            'state_name' => 'Chiapas',
            'postal_code' => '29000',
        ]);

        $firstRes->assertStatus(201)->assertJsonPath('address.is_default_shipping', true);
        $firstId = $firstRes->json('address.id');

        // Segunda marcada como predeterminada desmarca la primera
        $secondRes = $this->withToken($tokenA)->postJson('/api/v1/account/addresses', [
            'label' => 'Oficina',
            'recipient_name' => 'Santiago',
            'recipient_phone' => '9611234567',
            'street' => 'Blvd. Belisario Domínguez',
            'ext_number' => '900',
            'neighborhood' => 'Chapultepec',
            'city' => 'Tuxtla Gutiérrez',
            'state_code' => 'CHIS',
            'state_name' => 'Chiapas',
            'postal_code' => '29030',
            'is_default_shipping' => true,
        ]);

        $secondRes->assertStatus(201)->assertJsonPath('address.is_default_shipping', true);
        $secondId = $secondRes->json('address.id');
        $this->assertFalse(Address::findOrFail($firstId)->is_default_shipping);

        // Actualizar dirección
        $this->withToken($tokenA)->patchJson("/api/v1/account/addresses/{$firstId}", [
            'label' => 'Casa Tuxtla',
            'recipient_name' => 'Santiago',
            'recipient_phone' => '9611234567',
            'street' => 'Av. Central Norte',
            'ext_number' => '125',
            'neighborhood' => 'Centro',
            'city' => 'Tuxtla Gutiérrez',
            'state_code' => 'CHIS',
            'state_name' => 'Chiapas',
            'postal_code' => '29000',
        ])->assertStatus(200)->assertJsonPath('address.label', 'Casa Tuxtla');

        // Eliminar predeterminada promueve la restante
        $this->withToken($tokenA)->deleteJson("/api/v1/account/addresses/{$secondId}")->assertStatus(200);
        $this->assertTrue(Address::findOrFail($firstId)->is_default_shipping);

        // No puede tocar dirección de otro usuario
        $this->withToken($tokenA)->deleteJson("/api/v1/account/addresses/{$otherAddress->id}")->assertStatus(404);
    }

    public function test_user_can_manage_tokenized_payment_cards(): void
    {
        $userA = User::factory()->create(['email' => 'card-a@example.com']);
        $userA->assignRole('customer');
        $tokenA = $userA->createToken('test')->plainTextToken;

        $userB = User::factory()->create(['email' => 'card-b@example.com']);
        $userB->assignRole('customer');

        $otherCard = CustomerPaymentMethod::create([
            'user_id' => $userB->id,
            'gateway' => 'stripe',
            'gateway_customer_id' => 'cus_other',
            'gateway_payment_method_id' => 'pm_other_card',
            'card_brand' => 'visa',
            'card_last_four' => '1111',
            'exp_month' => 12,
            'exp_year' => (int) now()->year + 2,
            'is_default' => true,
        ]);

        // Rechaza mes vencido en año actual
        if ((int) now()->month > 1) {
            $this->withToken($tokenA)->postJson('/api/v1/account/payment-methods', [
                'card_brand' => 'visa',
                'card_last_four' => '4242',
                'exp_month' => (int) now()->month - 1,
                'exp_year' => (int) now()->year,
            ])->assertStatus(422)
                ->assertJsonValidationErrors(['exp_month']);
        }

        $futureYear = (int) now()->year + 2;

        $card1 = $this->withToken($tokenA)->postJson('/api/v1/account/payment-methods', [
            'card_brand' => 'visa',
            'card_last_four' => '4242',
            'exp_month' => 11,
            'exp_year' => $futureYear,
        ]);
        $card1->assertStatus(201)->assertJsonPath('payment_method.is_default', true);
        $card1Id = $card1->json('payment_method.id');

        $card2 = $this->withToken($tokenA)->postJson('/api/v1/account/payment-methods', [
            'card_brand' => 'mastercard',
            'card_last_four' => '5555',
            'exp_month' => 8,
            'exp_year' => $futureYear + 1,
        ]);
        $card2->assertStatus(201)->assertJsonPath('payment_method.is_default', false);
        $card2Id = $card2->json('payment_method.id');

        // Cambiar principal
        $this->withToken($tokenA)
            ->postJson("/api/v1/account/payment-methods/{$card2Id}/default")
            ->assertStatus(200)
            ->assertJsonPath('payment_method.is_default', true);

        $this->assertFalse(CustomerPaymentMethod::findOrFail($card1Id)->is_default);

        // Eliminar principal promueve la restante
        $this->withToken($tokenA)->deleteJson("/api/v1/account/payment-methods/{$card2Id}")->assertStatus(200);
        $this->assertTrue(CustomerPaymentMethod::findOrFail($card1Id)->is_default);

        // No puede eliminar tarjeta de otro usuario
        $this->withToken($tokenA)->deleteJson("/api/v1/account/payment-methods/{$otherCard->id}")->assertStatus(404);
    }
}
