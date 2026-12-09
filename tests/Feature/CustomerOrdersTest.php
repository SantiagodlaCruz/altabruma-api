<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderStatusEnum;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\PermissionAndRoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CustomerOrdersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionAndRoleSeeder::class);
    }

    public function test_guest_cannot_access_customer_orders_endpoint(): void
    {
        $this->getJson('/api/v1/orders')->assertStatus(401);
    }

    public function test_authenticated_user_can_list_only_their_own_orders_including_converted_guest_order(): void
    {
        $trackingToken = (string) Str::uuid();
        $guestOrder = Order::create([
            'order_number' => 'ALT-2026-000101',
            'public_tracking_token' => $trackingToken,
            'is_guest_order' => true,
            'guest_name' => 'Mariana Morales',
            'guest_email' => 'mariana.pedidos@example.com',
            'guest_phone' => '9611234567',
            'status' => OrderStatusEnum::PendingPayment,
            'subtotal_mxn' => 450.00,
            'discount_total_mxn' => 0.00,
            'shipping_total_mxn' => 150.00,
            'shipping_tax_mxn' => 24.00,
            'items_tax_total_mxn' => 0.00,
            'grand_total_mxn' => 624.00,
            'total_weight_grams' => 500,
            'shipping_address_snapshot' => [
                'recipient_name' => 'Mariana Morales',
                'recipient_phone' => '9611234567',
                'street' => 'Av. Central Poniente',
                'ext_number' => '124',
                'neighborhood' => 'Centro',
                'city' => 'Tuxtla Gutiérrez',
                'state_code' => 'CHIS',
                'state_name' => 'Chiapas',
                'postal_code' => '29000',
            ],
        ]);

        // Convertir el pedido de invitado a cuenta con contraseña (crea usuario y retorna token)
        $convertResponse = $this->postJson('/api/v1/auth/convert-guest-order', [
            'public_tracking_token' => $trackingToken,
            'password' => 'Altabruma2026!',
            'password_confirmation' => 'Altabruma2026!',
        ]);

        $convertResponse->assertStatus(201);
        $token = $convertResponse->json('token');
        $this->assertNotEmpty($token);

        // Crear un pedido perteneciente a otro cliente
        $otherUser = User::factory()->create(['email' => 'otro@example.com']);
        $otherUser->assignRole('customer');

        Order::create([
            'order_number' => 'ALT-2026-000102',
            'public_tracking_token' => (string) Str::uuid(),
            'user_id' => $otherUser->id,
            'is_guest_order' => false,
            'status' => OrderStatusEnum::Delivered,
            'subtotal_mxn' => 300.00,
            'grand_total_mxn' => 300.00,
            'shipping_address_snapshot' => [
                'recipient_name' => 'Otro Cliente',
                'recipient_phone' => '5512345678',
                'street' => 'Reforma',
                'ext_number' => '100',
                'neighborhood' => 'Juárez',
                'city' => 'Ciudad de México',
                'state_code' => 'CDMX',
                'state_name' => 'Ciudad de México',
                'postal_code' => '06600',
            ],
        ]);

        $response = $this->withToken($token)->getJson('/api/v1/orders');

        $response->assertStatus(200)
            ->assertJsonCount(1, 'orders')
            ->assertJsonPath('orders.0.order_number', $guestOrder->order_number)
            ->assertJsonPath('orders.0.is_guest_order', false)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('summary.total_orders', 1)
            ->assertJsonPath('summary.pending_payment', 1)
            ->assertJsonPath('summary.in_progress', 0)
            ->assertJsonPath('summary.delivered', 0);
    }

    public function test_authenticated_user_can_filter_orders_by_status(): void
    {
        $user = User::factory()->create(['email' => 'filtros@example.com']);
        $user->assignRole('customer');
        $token = $user->createToken('test')->plainTextToken;

        $baseAddress = [
            'recipient_name' => 'Cliente Filtros',
            'recipient_phone' => '9611234567',
            'street' => 'Calle 1',
            'ext_number' => '10',
            'neighborhood' => 'Centro',
            'city' => 'Tuxtla Gutiérrez',
            'state_code' => 'CHIS',
            'state_name' => 'Chiapas',
            'postal_code' => '29000',
        ];

        Order::create([
            'order_number' => 'ALT-2026-000201',
            'public_tracking_token' => (string) Str::uuid(),
            'user_id' => $user->id,
            'is_guest_order' => false,
            'status' => OrderStatusEnum::PendingPayment,
            'subtotal_mxn' => 250.00,
            'grand_total_mxn' => 424.00,
            'shipping_address_snapshot' => $baseAddress,
        ]);

        Order::create([
            'order_number' => 'ALT-2026-000202',
            'public_tracking_token' => (string) Str::uuid(),
            'user_id' => $user->id,
            'is_guest_order' => false,
            'status' => OrderStatusEnum::Delivered,
            'subtotal_mxn' => 1100.00,
            'grand_total_mxn' => 1100.00,
            'shipping_address_snapshot' => $baseAddress,
        ]);

        $deliveredResponse = $this->withToken($token)->getJson('/api/v1/orders?status=delivered');
        $deliveredResponse->assertStatus(200)
            ->assertJsonCount(1, 'orders')
            ->assertJsonPath('orders.0.order_number', 'ALT-2026-000202')
            ->assertJsonPath('summary.total_orders', 2)
            ->assertJsonPath('summary.pending_payment', 1)
            ->assertJsonPath('summary.delivered', 1);

        $pendingResponse = $this->withToken($token)->getJson('/api/v1/orders?status=pending_payment');
        $pendingResponse->assertStatus(200)
            ->assertJsonCount(1, 'orders')
            ->assertJsonPath('orders.0.order_number', 'ALT-2026-000201');
    }

    public function test_authenticated_user_cannot_view_another_users_order(): void
    {
        $userA = User::factory()->create(['email' => 'clientea@example.com']);
        $userA->assignRole('customer');
        $tokenA = $userA->createToken('test')->plainTextToken;

        $userB = User::factory()->create(['email' => 'clienteb@example.com']);
        $userB->assignRole('customer');

        Order::create([
            'order_number' => 'ALT-2026-000301',
            'public_tracking_token' => (string) Str::uuid(),
            'user_id' => $userB->id,
            'is_guest_order' => false,
            'status' => OrderStatusEnum::PaymentConfirmed,
            'subtotal_mxn' => 500.00,
            'grand_total_mxn' => 500.00,
            'shipping_address_snapshot' => [
                'recipient_name' => 'Cliente B',
                'recipient_phone' => '5511223344',
                'street' => 'Insurgentes',
                'ext_number' => '55',
                'neighborhood' => 'Roma Norte',
                'city' => 'Ciudad de México',
                'state_code' => 'CDMX',
                'state_name' => 'Ciudad de México',
                'postal_code' => '06700',
            ],
        ]);

        $this->withToken($tokenA)
            ->getJson('/api/v1/orders/ALT-2026-000301')
            ->assertStatus(404);
    }
}
