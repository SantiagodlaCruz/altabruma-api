<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderStatusEnum;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminOrdersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_non_admin_users_and_guests_cannot_access_admin_orders(): void
    {
        $this->getJson('/api/v1/admin/orders')->assertStatus(401);

        foreach (['customer', 'inventory_manager', 'logistics_supervisor'] as $role) {
            $user = User::factory()->create(['email' => "{$role}@example.com"]);
            $user->assignRole($role);
            $token = $user->createToken('test')->plainTextToken;

            $this->withToken($token)
                ->getJson('/api/v1/admin/orders')
                ->assertStatus(403);
        }
    }

    public function test_admin_and_super_admin_can_list_filter_and_view_order_details(): void
    {
        $order = $this->createGuestSpeiOrder('guest-list@example.com');

        $admin = User::factory()->create(['email' => 'ops-admin@example.com']);
        $admin->assignRole('admin');
        $adminToken = $admin->createToken('test')->plainTextToken;

        $listRes = $this->withToken($adminToken)
            ->getJson("/api/v1/admin/orders?status=pending_payment&search={$order->order_number}")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('orders.0.order_number', $order->order_number)
            ->assertJsonPath('summary.pending_payment', 1);

        $this->assertEquals(1, (int) $listRes->json('summary.total_orders'));

        $this->withToken($adminToken)
            ->getJson("/api/v1/admin/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('order.id', $order->id)
            ->assertJsonPath('order.customer.email', 'guest-list@example.com')
            ->assertJsonCount(1, 'order.items');

        $superAdmin = User::where('email', 'admin@altabruma.mx')->firstOrFail();
        $superToken = $superAdmin->createToken('super')->plainTextToken;

        $this->withToken($superToken)
            ->getJson('/api/v1/admin/orders')
            ->assertOk();
    }

    public function test_admin_can_confirm_pending_payment_and_commit_stock_fefo(): void
    {
        $coffeeVariant = ProductVariant::with('recipes.inventoryItem')
            ->where('sku', 'ALT-CHIA-250G-WHL')
            ->firstOrFail();
        $recipe = $coffeeVariant->recipes->first();
        $initialStockOnHand = $recipe ? (float) $recipe->inventoryItem->stock_on_hand : null;

        $order = $this->createGuestSpeiOrder('confirm-spei@example.com');

        $admin = User::factory()->create(['email' => 'confirm-admin@example.com']);
        $admin->assignRole('admin');
        $token = $admin->createToken('test')->plainTextToken;

        $this->withToken($token)
            ->patchJson("/api/v1/admin/orders/{$order->id}/status", [
                'status' => OrderStatusEnum::PaymentConfirmed->value,
                'comment' => 'Depósito SPEI conciliado en estado de cuenta.',
                'is_visible_to_customer' => true,
            ])
            ->assertOk()
            ->assertJsonPath('order.status', OrderStatusEnum::PaymentConfirmed->value);

        $freshOrder = Order::with(['payments', 'statusHistories'])->findOrFail($order->id);
        $this->assertNotNull($freshOrder->paid_at);
        $this->assertEquals('succeeded', $freshOrder->payments->first()->status->value);
        $this->assertEquals($admin->id, $freshOrder->statusHistories->last()->changed_by_user_id);

        if ($recipe) {
            $freshItem = $recipe->inventoryItem->fresh();
            $this->assertEquals(
                $initialStockOnHand - (float) $recipe->quantity_required,
                (float) $freshItem->stock_on_hand
            );
            $this->assertEquals(0.0, (float) $freshItem->stock_reserved);
        }
    }

    public function test_admin_can_register_manual_shipment_and_advance_order_to_shipped(): void
    {
        $order = $this->createGuestSpeiOrder('ship-admin@example.com');

        $admin = User::factory()->create(['email' => 'shipper@example.com']);
        $admin->assignRole('admin');
        $token = $admin->createToken('test')->plainTextToken;

        $this->withToken($token)
            ->postJson("/api/v1/admin/orders/{$order->id}/manual-shipment", [
                'provider_type' => 'manual_external_platform',
                'carrier_name' => 'Estafeta',
                'tracking_number' => 'EST9988776655',
                'tracking_url' => 'https://www.estafeta.com/rastreo?guia=EST9988776655',
                'notes' => 'Empacado con bolsa térmica.',
                'mark_as_shipped' => true,
            ])
            ->assertStatus(201)
            ->assertJsonPath('shipment.carrier_name', 'Estafeta')
            ->assertJsonPath('shipment.tracking_number', 'EST9988776655')
            ->assertJsonPath('order.status', OrderStatusEnum::Shipped->value);

        $fresh = Order::with(['shipments', 'statusHistories'])->findOrFail($order->id);
        $this->assertCount(1, $fresh->shipments);
        $this->assertEquals('EST9988776655', $fresh->shipments->first()->tracking_number);
        $this->assertTrue(
            $fresh->statusHistories->contains(
                fn ($h) => str_contains((string) $h->comment, 'EST9988776655')
            )
        );
    }

    public function test_admin_cancelling_pending_order_releases_reserved_stock(): void
    {
        $coffeeVariant = ProductVariant::with('recipes.inventoryItem')
            ->where('sku', 'ALT-CHIA-250G-WHL')
            ->firstOrFail();
        $recipe = $coffeeVariant->recipes->first();
        $initialStockOnHand = $recipe ? (float) $recipe->inventoryItem->stock_on_hand : null;

        $order = $this->createGuestSpeiOrder('cancel-admin@example.com');

        $admin = User::factory()->create(['email' => 'canceller@example.com']);
        $admin->assignRole('admin');
        $token = $admin->createToken('test')->plainTextToken;

        $this->withToken($token)
            ->patchJson("/api/v1/admin/orders/{$order->id}/status", [
                'status' => OrderStatusEnum::Cancelled->value,
                'comment' => 'Solicitado por el cliente vía WhatsApp.',
            ])
            ->assertOk()
            ->assertJsonPath('order.status', OrderStatusEnum::Cancelled->value);

        $freshOrder = Order::with('payments')->findOrFail($order->id);
        $this->assertNotNull($freshOrder->cancelled_at);
        $this->assertEquals('cancelled', $freshOrder->payments->first()->status->value);

        if ($recipe) {
            $freshItem = $recipe->inventoryItem->fresh();
            $this->assertEquals($initialStockOnHand, (float) $freshItem->stock_on_hand);
            $this->assertEquals(0.0, (float) $freshItem->stock_reserved);
        }
    }

    private function createGuestSpeiOrder(string $email): Order
    {
        $guestToken = 'guest-admin-order-' . uniqid();
        $coffeeVariant = ProductVariant::where('sku', 'ALT-CHIA-250G-WHL')->firstOrFail();

        $this->withHeader('X-Guest-Cart-Token', $guestToken)
            ->postJson('/api/v1/cart/items', [
                'product_variant_id' => $coffeeVariant->id,
                'quantity' => 1,
            ])
            ->assertCreated();

        $res = $this->withHeader('X-Guest-Cart-Token', $guestToken)
            ->postJson('/api/v1/checkout/place-order', [
                'gateway' => 'stripe',
                'payment_method_type' => 'spei_transfer',
                'guest_name' => 'Cliente Pedido Admin',
                'guest_email' => $email,
                'guest_phone' => '9611234567',
                'shipping_address' => [
                    'recipient_name' => 'Cliente Pedido Admin',
                    'recipient_phone' => '9611234567',
                    'street' => 'Av. Central',
                    'ext_number' => '100',
                    'neighborhood' => 'Centro',
                    'city' => 'Tuxtla Gutiérrez',
                    'state_code' => 'CHIS',
                    'state_name' => 'Chiapas',
                    'postal_code' => '29000',
                    'country_code' => 'MX',
                ],
            ])
            ->assertStatus(201);

        return Order::findOrFail((int) $res->json('order.id'));
    }
}
