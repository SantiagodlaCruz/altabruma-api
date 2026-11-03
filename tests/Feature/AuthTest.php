<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use Database\Seeders\PermissionAndRoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionAndRoleSeeder::class);
    }

    public function test_can_register_new_customer(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Carlos Barista',
            'email' => 'carlos@cafeteria.com',
            'phone' => '9611234567',
            'password' => 'Secreto1234!',
            'password_confirmation' => 'Secreto1234!',
        ]);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'message',
                'user' => ['id', 'uuid', 'name', 'email', 'roles', 'permissions'],
                'token',
            ]);

        $this->assertDatabaseHas('users', ['email' => 'carlos@cafeteria.com']);
        $user = User::where('email', 'carlos@cafeteria.com')->first();
        $this->assertTrue($user->hasRole('customer'));
    }

    public function test_can_login_and_access_me_endpoint(): void
    {
        $user = User::factory()->create([
            'email' => 'maria@especialidad.com',
            'password' => bcrypt('Password123!'),
        ]);
        $user->assignRole('customer');

        $loginResponse = $this->postJson('/api/v1/auth/login', [
            'email' => 'maria@especialidad.com',
            'password' => 'Password123!',
        ]);

        $loginResponse->assertStatus(200)
            ->assertJsonStructure(['token', 'user']);

        $token = $loginResponse->json('token');

        $meResponse = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/auth/me');

        $meResponse->assertStatus(200)
            ->assertJsonPath('user.email', 'maria@especialidad.com')
            ->assertJsonPath('user.roles.0', 'customer');
    }

    public function test_can_convert_guest_order_to_registered_user(): void
    {
        $order = Order::create([
            'order_number' => 'CAF-2026-99999',
            'public_tracking_token' => (string) Str::uuid(),
            'is_guest_order' => true,
            'guest_name' => 'Invitado Juan',
            'guest_email' => 'juan.invitado@gmail.com',
            'guest_phone' => '9619876543',
            'subtotal_mxn' => 450.00,
            'grand_total_mxn' => 450.00,
            'shipping_address_snapshot' => [
                'recipient_name' => 'Juan Invitado',
                'street' => 'Av Central 123',
                'ext_number' => '12',
                'neighborhood' => 'Centro',
                'city' => 'Tuxtla Gutiérrez',
                'state_code' => 'CHIS',
                'state_name' => 'Chiapas',
                'postal_code' => '29000',
                'country_code' => 'MX',
            ],
        ]);

        $response = $this->postJson('/api/v1/auth/convert-guest-order', [
            'public_tracking_token' => $order->public_tracking_token,
            'password' => 'NuevaPassword123!',
            'password_confirmation' => 'NuevaPassword123!',
        ]);

        $response->assertStatus(201)
            ->assertJsonStructure(['message', 'user', 'token', 'order_number']);

        $this->assertDatabaseHas('users', ['email' => 'juan.invitado@gmail.com']);
        $this->assertDatabaseHas('addresses', [
            'street' => 'Av Central 123',
            'postal_code' => '29000',
        ]);

        $order->refresh();
        $this->assertFalse($order->is_guest_order);
        $this->assertNotNull($order->user_id);
    }
}

