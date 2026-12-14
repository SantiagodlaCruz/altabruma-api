<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderStatusEnum;
use App\Enums\SubscriptionStatusEnum;
use App\Models\Address;
use App\Models\CustomerPaymentMethod;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminCustomersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_non_admin_users_and_guests_cannot_access_admin_customers(): void
    {
        $this->getJson('/api/v1/admin/customers')->assertStatus(401);

        foreach (['customer', 'inventory_manager', 'logistics_supervisor'] as $role) {
            $user = User::factory()->create(['email' => "{$role}@example.com"]);
            $user->assignRole($role);
            $token = $user->createToken('test')->plainTextToken;

            $this->withToken($token)
                ->getJson('/api/v1/admin/customers')
                ->assertStatus(403);
        }
    }

    public function test_admin_can_list_filter_customers_and_view_guest_buyers(): void
    {
        $guestToken = 'guest-buyer-list-token';
        $coffeeVariant = ProductVariant::where('sku', 'ALT-CHIA-250G-WHL')->firstOrFail();

        $this->withHeader('X-Guest-Cart-Token', $guestToken)
            ->postJson('/api/v1/cart/items', [
                'product_variant_id' => $coffeeVariant->id,
                'quantity' => 1,
            ])
            ->assertCreated();

        $orderRes = $this->withHeader('X-Guest-Cart-Token', $guestToken)
            ->postJson('/api/v1/checkout/place-order', [
                'gateway' => 'stripe',
                'payment_method_type' => 'spei_transfer',
                'guest_name' => 'Mariana Invitada',
                'guest_email' => 'mariana.invitada@example.com',
                'guest_phone' => '9611112233',
                'shipping_address' => [
                    'recipient_name' => 'Mariana Invitada',
                    'recipient_phone' => '9611112233',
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

        Order::whereKey((int) $orderRes->json('order.id'))->update([
            'status' => OrderStatusEnum::PaymentConfirmed->value,
            'paid_at' => now(),
        ]);

        $admin = User::factory()->create(['email' => 'crm-admin@example.com']);
        $admin->assignRole('admin');
        $adminToken = $admin->createToken('test')->plainTextToken;

        $listRes = $this->withToken($adminToken)
            ->getJson('/api/v1/admin/customers?role=customer&search=cliente@altabruma.mx')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('customers.0.email', 'cliente@altabruma.mx');

        $this->assertEquals(1, (int) $listRes->json('summary.guest_buyers_count'));

        $this->withToken($adminToken)
            ->getJson('/api/v1/admin/customers/guests?search=mariana')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('guests.0.guest_email', 'mariana.invitada@example.com')
            ->assertJsonPath('guests.0.orders_count', 1)
            ->assertJsonPath('guests.0.paid_orders_count', 1);
    }

    public function test_admin_can_view_customer_detail_with_orders_and_eligibility(): void
    {
        $customer = User::factory()->create(['email' => 'detalle-crm@example.com']);
        $customer->assignRole('customer');

        $address = Address::create([
            'user_id' => $customer->id,
            'label' => 'Oficina',
            'recipient_name' => $customer->name,
            'recipient_phone' => '9611234567',
            'street' => 'Blvd. Belisario',
            'ext_number' => '200',
            'neighborhood' => 'Terán',
            'city' => 'Tuxtla Gutiérrez',
            'municipality' => 'Tuxtla Gutiérrez',
            'state_code' => 'CHIS',
            'state_name' => 'Chiapas',
            'postal_code' => '29050',
            'country_code' => 'MX',
            'is_default_shipping' => true,
        ]);

        $card = CustomerPaymentMethod::create([
            'user_id' => $customer->id,
            'gateway' => 'stripe',
            'gateway_customer_id' => 'cus_sim_crm',
            'gateway_payment_method_id' => 'pm_sim_crm',
            'card_brand' => 'visa',
            'card_last_four' => '4242',
            'exp_month' => 12,
            'exp_year' => (int) now()->year + 2,
            'is_default' => true,
        ]);

        Subscription::create([
            'user_id' => $customer->id,
            'status' => SubscriptionStatusEnum::Cancelled,
            'interval_days' => 30,
            'next_billing_date' => now()->addDays(30)->toDateString(),
            'preferred_shipping_address_id' => $address->id,
            'payment_gateway' => 'stripe',
            'customer_payment_method_id' => $card->id,
            'completed_cycles_count' => 0,
            'discount_starts_at_cycle' => 1,
            'cancelled_at' => now(),
        ]);

        $admin = User::factory()->create(['email' => 'viewer-admin@example.com']);
        $admin->assignRole('admin');
        $adminToken = $admin->createToken('test')->plainTextToken;

        $this->withToken($adminToken)
            ->getJson("/api/v1/admin/customers/{$customer->id}")
            ->assertOk()
            ->assertJsonPath('customer.email', 'detalle-crm@example.com')
            ->assertJsonPath('customer.has_first_cycle_discount', false)
            ->assertJsonPath('customer.early_cancellations_count', 1)
            ->assertJsonCount(1, 'customer.addresses')
            ->assertJsonCount(1, 'customer.subscriptions');
    }

    public function test_admin_can_toggle_customer_status_and_update_role_with_safety_guards(): void
    {
        $customer = User::factory()->create([
            'email' => 'toggle-target@example.com',
            'password' => 'SecretPass123!',
            'is_active' => true,
        ]);
        $customer->assignRole('customer');
        $customer->createToken('mobile');

        $admin = User::factory()->create(['email' => 'role-admin@example.com']);
        $admin->assignRole('admin');
        $adminToken = $admin->createToken('test')->plainTextToken;

        // 1. Desactivar usuario revoca tokens y bloquea nuevo login
        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/customers/{$customer->id}/status", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('customer.is_active', false);

        $this->assertEquals(0, $customer->tokens()->count());

        $this->postJson('/api/v1/auth/login', [
            'email' => 'toggle-target@example.com',
            'password' => 'SecretPass123!',
        ])->assertStatus(403);

        // 2. Reactivar usuario
        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/customers/{$customer->id}/status", ['is_active' => true])
            ->assertOk()
            ->assertJsonPath('customer.is_active', true);

        // 3. Cambiar rol de customer -> coffee_shop_owner
        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/customers/{$customer->id}/role", ['role' => 'coffee_shop_owner'])
            ->assertOk()
            ->assertJsonPath('customer.roles.0', 'coffee_shop_owner');

        // 4. Protecciones: no modificarse a sí mismo (422) ni al super_admin (403)
        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/customers/{$admin->id}/status", ['is_active' => false])
            ->assertStatus(422);

        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/customers/{$admin->id}/role", ['role' => 'customer'])
            ->assertStatus(422);

        $superAdmin = User::where('email', 'admin@altabruma.mx')->firstOrFail();

        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/customers/{$superAdmin->id}/status", ['is_active' => false])
            ->assertStatus(403);

        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/customers/{$superAdmin->id}/role", ['role' => 'customer'])
            ->assertStatus(403);
    }
}
