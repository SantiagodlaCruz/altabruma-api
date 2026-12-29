<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderStatusEnum;
use App\Enums\ShipmentStatusEnum;
use App\Models\Attachment;
use App\Models\BusinessExpense;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\Shipment;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminShipmentsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Storage::fake('public');
    }

    private function createAdminToken(): string
    {
        $admin = User::factory()->create(['email' => 'logistics-admin-' . uniqid() . '@example.com']);
        $admin->assignRole('admin');

        return $admin->createToken('test')->plainTextToken;
    }

    private function createGuestOrder(string $city = 'Tuxtla Gutiérrez', string $status = 'payment_confirmed'): Order
    {
        $guestToken = 'guest-ship-' . uniqid();
        $coffeeVariant = ProductVariant::where('sku', 'ALT-CHIA-250G-WHL')->firstOrFail();

        $this->withHeader('X-Guest-Cart-Token', $guestToken)
            ->postJson('/api/v1/cart/items', [
                'product_variant_id' => $coffeeVariant->id,
                'quantity' => 2,
            ])
            ->assertCreated();

        $res = $this->withHeader('X-Guest-Cart-Token', $guestToken)
            ->postJson('/api/v1/checkout/place-order', [
                'gateway' => 'stripe',
                'payment_method_type' => 'spei_transfer',
                'guest_name' => 'Cliente Envío',
                'guest_email' => 'cliente-envio-' . uniqid() . '@example.com',
                'guest_phone' => '9611234567',
                'shipping_address' => [
                    'recipient_name' => 'Cliente Envío',
                    'recipient_phone' => '9611234567',
                    'street' => 'Av. Central',
                    'ext_number' => '100',
                    'neighborhood' => 'Centro',
                    'city' => $city,
                    'state_code' => 'CHIS',
                    'state_name' => 'Chiapas',
                    'postal_code' => '29000',
                    'country_code' => 'MX',
                ],
            ])
            ->assertStatus(201);

        $order = Order::findOrFail((int) $res->json('order.id'));
        $order->update([
            'status' => OrderStatusEnum::from($status),
            'paid_at' => $status === 'pending_payment' ? null : now(),
        ]);

        return $order->fresh(['items']);
    }

    public function test_non_admin_users_and_guests_cannot_access_admin_shipments(): void
    {
        $this->getJson('/api/v1/admin/shipments')->assertStatus(401);

        foreach (['customer', 'inventory_manager', 'logistics_supervisor'] as $role) {
            $user = User::factory()->create(['email' => "{$role}-ship@example.com"]);
            $user->assignRole($role);
            $token = $user->createToken('test')->plainTextToken;

            $this->withToken($token)
                ->getJson('/api/v1/admin/shipments')
                ->assertStatus(403);
        }
    }

    public function test_admin_can_list_shipments_by_stage_search_and_view_summary(): void
    {
        $token = $this->createAdminToken();

        $pendingDispatch = $this->createGuestOrder('Tuxtla Gutiérrez', 'payment_confirmed');
        $inTransitOrder = $this->createGuestOrder('Guadalajara', 'shipped');
        $issueOrder = $this->createGuestOrder('Monterrey', 'shipped');
        $deliveredOrder = $this->createGuestOrder('CDMX', 'delivered');

        Shipment::create([
            'order_id' => $inTransitOrder->id,
            'provider_type' => 'manual_external_platform',
            'carrier_code' => 'dhl_express',
            'carrier_name' => 'DHL Express',
            'service_level_name' => 'Paquetería Externa',
            'tracking_number' => 'DHL-111222333',
            'packages_count' => 1,
            'total_weight_kg' => 0.5,
            'actual_label_cost_mxn' => 165.00,
            'dimensions_snapshot' => ['length_cm' => 25, 'width_cm' => 20, 'height_cm' => 15],
            'status' => ShipmentStatusEnum::InTransit,
            'shipped_at' => now(),
        ]);

        Shipment::create([
            'order_id' => $issueOrder->id,
            'provider_type' => 'manual_external_platform',
            'carrier_code' => 'estafeta',
            'carrier_name' => 'Estafeta',
            'service_level_name' => 'Paquetería Externa',
            'tracking_number' => 'EST-ISSUE-999',
            'packages_count' => 1,
            'total_weight_kg' => 0.5,
            'actual_label_cost_mxn' => 140.00,
            'dimensions_snapshot' => ['length_cm' => 25, 'width_cm' => 20, 'height_cm' => 15],
            'status' => ShipmentStatusEnum::DeliveryAttemptFailed,
            'shipped_at' => now(),
        ]);

        // Stage: to_dispatch (default)
        $res = $this->withToken($token)
            ->getJson('/api/v1/admin/shipments')
            ->assertOk()
            ->assertJsonCount(1, 'queue')
            ->assertJsonPath('queue.0.order_id', $pendingDispatch->id)
            ->assertJsonPath('summary.to_dispatch_count', 1)
            ->assertJsonPath('summary.in_transit_count', 2)
            ->assertJsonPath('summary.issues_count', 1)
            ->assertJsonPath('summary.delivered_this_month_count', 1);

        $this->assertEquals(305.0, (float) $res->json('summary.shipping_cost_month_mxn'));

        // Stage: issues
        $this->withToken($token)
            ->getJson('/api/v1/admin/shipments?stage=issues')
            ->assertOk()
            ->assertJsonCount(1, 'queue')
            ->assertJsonPath('queue.0.order_id', $issueOrder->id);

        // Search by tracking number in all
        $this->withToken($token)
            ->getJson('/api/v1/admin/shipments?stage=all&search=DHL-111222333')
            ->assertOk()
            ->assertJsonCount(1, 'queue')
            ->assertJsonPath('queue.0.order_id', $inTransitOrder->id);

        // Search by city in delivered
        $this->withToken($token)
            ->getJson('/api/v1/admin/shipments?stage=delivered&search=CDMX')
            ->assertOk()
            ->assertJsonCount(1, 'queue')
            ->assertJsonPath('queue.0.order_id', $deliveredOrder->id);
    }

    public function test_register_manual_shipment_saves_cost_packages_and_records_expense(): void
    {
        $token = $this->createAdminToken();
        $order = $this->createGuestOrder('San Cristóbal', 'payment_confirmed');

        $res = $this->withToken($token)
            ->postJson("/api/v1/admin/orders/{$order->id}/manual-shipment", [
                'provider_type' => 'manual_external_platform',
                'carrier_name' => 'DHL Express',
                'tracking_number' => 'DHL998877',
                'tracking_url' => 'https://www.dhl.com/mx-es/home/rastreo.html?tracking-id=DHL998877',
                'actual_label_cost_mxn' => 189.50,
                'packages_count' => 2,
                'estimated_delivery_date' => now()->addDays(3)->toDateString(),
                'record_expense' => true,
                'expense_payment_method' => 'transfer',
                'mark_as_shipped' => true,
            ])
            ->assertStatus(201)
            ->assertJsonPath('shipment.packages_count', 2)
            ->assertJsonPath('order.status', 'shipped');

        $this->assertEquals(189.50, (float) $res->json('shipment.actual_label_cost_mxn'));

        $expense = BusinessExpense::where('category', 'envios')->first();
        $this->assertNotNull($expense);
        $this->assertEquals(189.50, (float) $expense->amount_mxn);
        $this->assertEquals('transfer', $expense->payment_method);
        $this->assertStringContainsString('DHL998877', $expense->description);
        $this->assertStringContainsString($order->order_number, $expense->description);
    }

    public function test_updating_shipment_to_delivered_syncs_order_and_history(): void
    {
        $token = $this->createAdminToken();
        $order = $this->createGuestOrder('Mérida', 'shipped');

        $shipment = Shipment::create([
            'order_id' => $order->id,
            'provider_type' => 'manual_external_platform',
            'carrier_code' => 'fedex',
            'carrier_name' => 'FedEx',
            'service_level_name' => 'Paquetería Externa',
            'tracking_number' => 'FDX-445566',
            'packages_count' => 1,
            'total_weight_kg' => 0.5,
            'dimensions_snapshot' => ['length_cm' => 25, 'width_cm' => 20, 'height_cm' => 15],
            'status' => ShipmentStatusEnum::InTransit,
            'shipped_at' => now(),
        ]);

        $this->withToken($token)
            ->patchJson("/api/v1/admin/shipments/{$shipment->id}", [
                'status' => ShipmentStatusEnum::Delivered->value,
                'sync_order_status' => true,
            ])
            ->assertOk()
            ->assertJsonPath('shipment.status', ShipmentStatusEnum::Delivered->value);

        $freshShipment = $shipment->fresh();
        $freshOrder = $order->fresh(['statusHistories']);

        $this->assertNotNull($freshShipment->delivered_at);
        $this->assertSame(OrderStatusEnum::Delivered, $freshOrder->status);
        $this->assertTrue(
            $freshOrder->statusHistories->contains(
                fn ($h) => $h->new_status === OrderStatusEnum::Delivered->value
                    && $h->is_visible_to_customer
                    && str_contains((string) $h->comment, 'FDX-445566')
            )
        );
    }

    public function test_admin_can_upload_and_delete_shipment_label_without_exposing_it_publicly(): void
    {
        $token = $this->createAdminToken();
        $order = $this->createGuestOrder('Puebla', 'shipped');

        $shipment = Shipment::create([
            'order_id' => $order->id,
            'provider_type' => 'manual_external_platform',
            'carrier_code' => 'estafeta',
            'carrier_name' => 'Estafeta',
            'service_level_name' => 'Paquetería Externa',
            'tracking_number' => 'EST-LBL-001',
            'packages_count' => 1,
            'total_weight_kg' => 0.5,
            'actual_label_cost_mxn' => 155.00,
            'dimensions_snapshot' => ['length_cm' => 25, 'width_cm' => 20, 'height_cm' => 15],
            'status' => ShipmentStatusEnum::LabelCreated,
            'shipped_at' => now(),
        ]);

        $this->withToken($token)
            ->postJson("/api/v1/admin/shipments/{$shipment->id}/label", [
                'label' => UploadedFile::fake()->create('guia-estafeta.pdf', 320, 'application/pdf'),
            ])
            ->assertStatus(201)
            ->assertJsonPath('label_attachment.original_filename', 'guia-estafeta.pdf');

        $this->assertSame(1, Attachment::where('collection', 'shipment_label')->count());

        // Verificar que el tracking público NO exponga attachments ni costos internos
        $publicTrack = $this->getJson("/api/v1/orders/track/{$order->public_tracking_token}")
            ->assertOk();

        $publicShipments = $publicTrack->json('shipments');
        $this->assertNotEmpty($publicShipments);
        $this->assertArrayHasKey('status_label', $publicShipments[0]);
        $this->assertArrayNotHasKey('attachments', $publicShipments[0]);
        $this->assertArrayNotHasKey('actual_label_cost_mxn', $publicShipments[0]);

        // Eliminar etiqueta
        $this->withToken($token)
            ->deleteJson("/api/v1/admin/shipments/{$shipment->id}/label")
            ->assertOk();

        $this->assertSame(0, Attachment::where('collection', 'shipment_label')->count());
    }

    public function test_reverting_prep_stage_hides_mistaken_stage_from_public_timeline(): void
    {
        $token = $this->createAdminToken();
        $order = $this->createGuestOrder('Tuxtla Gutiérrez', 'payment_confirmed');

        // Marcar por error como listo para entrega local (visible para el cliente)
        $this->withToken($token)
            ->patchJson("/api/v1/admin/orders/{$order->id}/status", [
                'status' => OrderStatusEnum::ReadyForPickup->value,
                'comment' => 'Pedido empacado y listo para entrega local.',
                'is_visible_to_customer' => true,
            ])
            ->assertOk()
            ->assertJsonPath('order.status', OrderStatusEnum::ReadyForPickup->value);

        // Revertir internamente a pago confirmado
        $this->withToken($token)
            ->patchJson("/api/v1/admin/orders/{$order->id}/status", [
                'status' => OrderStatusEnum::PaymentConfirmed->value,
                'comment' => 'Corrección interna de etapa de preparación.',
                'is_visible_to_customer' => false,
            ])
            ->assertOk()
            ->assertJsonPath('order.status', OrderStatusEnum::PaymentConfirmed->value);

        $publicTrack = $this->getJson("/api/v1/orders/track/{$order->public_tracking_token}")
            ->assertOk();

        $visibleStatuses = collect($publicTrack->json('status_timeline'))
            ->pluck('new_status')
            ->all();

        $this->assertNotContains(OrderStatusEnum::ReadyForPickup->value, $visibleStatuses);
    }
}
