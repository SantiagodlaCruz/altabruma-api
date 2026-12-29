<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class PermissionAndRoleSeeder extends Seeder
{
    public function run(): void
    {
        // Reset cached roles and permissions
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        // 1. Definición de Permisos Atómicos por Módulo
        $permissions = [
            // Catálogo
            'catalog.view_admin',
            'catalog.create',
            'catalog.update',
            'catalog.delete',
            'catalog.manage_origins',
            'catalog.manage_grinds',

            // Inventario y Tueste
            'inventory.view',
            'inventory.register_green_purchase',
            'inventory.record_roast_batch',
            'inventory.package_bulk_coffee',
            'inventory.adjust_stock',
            'inventory.manage_recipes',

            // Pedidos
            'orders.view_all',
            'orders.update_status',
            'orders.mark_prepared',
            'orders.cancel',
            'orders.manage_settings',

            // Logística y Envíos
            'shipping.view',
            'shipping.quote_api',
            'shipping.generate_envia_label',
            'shipping.register_manual_guide',
            'shipping.update_tracking',

            // Mayoristas (B2B)
            'wholesale.access_b2b_catalog',
            'wholesale.review_applications',
            'wholesale.manage_price_lists',

            // Facturación y Finanzas
            'billing.view_payments',
            'billing.process_refunds',
            'billing.manage_cfdi_invoices',

            // Seguridad y Accesos
            'access.manage_users',
            'access.manage_roles_permissions',
        ];

        foreach ($permissions as $permissionName) {
            Permission::firstOrCreate(['name' => $permissionName, 'guard_name' => 'web']);
        }

        // 2. Creación de Roles Base
        $superAdminRole = Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $inventoryManagerRole = Role::firstOrCreate(['name' => 'inventory_manager', 'guard_name' => 'web']);
        $logisticsSupervisorRole = Role::firstOrCreate(['name' => 'logistics_supervisor', 'guard_name' => 'web']);
        $coffeeShopOwnerRole = Role::firstOrCreate(['name' => 'coffee_shop_owner', 'guard_name' => 'web']);
        $customerRole = Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

        // 3. Asignación de Permisos a Roles
        $adminPermissions = array_diff($permissions, [
            'access.manage_roles_permissions',
        ]);
        $adminRole->syncPermissions($adminPermissions);

        $inventoryManagerRole->syncPermissions([
            'catalog.view_admin',
            'inventory.view',
            'inventory.register_green_purchase',
            'inventory.record_roast_batch',
            'inventory.package_bulk_coffee',
            'inventory.adjust_stock',
            'inventory.manage_recipes',
            'orders.mark_prepared',
        ]);

        $logisticsSupervisorRole->syncPermissions([
            'orders.view_all',
            'orders.update_status',
            'shipping.view',
            'shipping.quote_api',
            'shipping.generate_envia_label',
            'shipping.register_manual_guide',
            'shipping.update_tracking',
        ]);

        $coffeeShopOwnerRole->syncPermissions([
            'wholesale.access_b2b_catalog',
        ]);

        // 4. Usuario Super Administrador Inicial
        $superAdmin = User::firstOrCreate(
            ['email' => 'admin@altabruma.mx'],
            [
                'name' => 'Super Administrador Altabruma',
                'password' => Hash::make('AltabrumaAdmin2026!'),
                'is_active' => true,
                'email_verified_at' => now(),
            ]
        );

        $superAdmin->assignRole($superAdminRole);

        // 5. Usuario Administrador Operativo Inicial
        $adminUser = User::firstOrCreate(
            ['email' => 'operador@altabruma.mx'],
            [
                'name' => 'Administrador Altabruma',
                'password' => Hash::make('AltabrumaAdmin2026!'),
                'is_active' => true,
                'email_verified_at' => now(),
            ]
        );

        $adminUser->assignRole($adminRole);

        // 6. Usuario Cliente Demo Inicial
        $demoCustomer = User::firstOrCreate(
            ['email' => 'cliente@altabruma.mx'],
            [
                'name' => 'Santiago De La Cruz (Demo)',
                'password' => Hash::make('Password123!'),
                'phone' => '5512345678',
                'is_active' => true,
                'email_verified_at' => now(),
            ]
        );

        $demoCustomer->assignRole($customerRole);
    }
}

