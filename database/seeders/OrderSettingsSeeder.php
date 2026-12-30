<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\OrderSetting;
use Illuminate\Database\Seeder;

class OrderSettingsSeeder extends Seeder
{
    public function run(): void
    {
        $settings = [
            [
                'setting_key' => 'base_shipping_cost_mxn',
                'setting_value' => ['value' => 150.00],
                'description' => 'Costo estándar de envío nacional con IVA incluido en MXN.',
            ],
            [
                'setting_key' => 'free_shipping_threshold_mxn',
                'setting_value' => ['value' => 999.00],
                'description' => 'Monto mínimo de compra para envío gratuito nacional en MXN.',
            ],
            [
                'setting_key' => 'spei_discount_percent',
                'setting_value' => ['value' => 0.0],
                'description' => 'Porcentaje de descuento incentivo al pagar por transferencia SPEI (0 = desactivado).',
            ],
            [
                'setting_key' => 'spei_reservation_hours',
                'setting_value' => ['value' => 24],
                'description' => 'Horas de vigencia para pagar una transferencia SPEI antes de liberar stock.',
            ],
            [
                'setting_key' => 'oxxo_reservation_hours',
                'setting_value' => ['value' => 48],
                'description' => 'Horas de vigencia para pagar un voucher en efectivo antes de liberar stock.',
            ],
            [
                'setting_key' => 'allowed_subscription_intervals',
                'setting_value' => ['value' => [7, 14, 21, 30]],
                'description' => 'Frecuencias permitidas en días para suscripciones de café.',
            ],
            [
                'setting_key' => 'default_origin_postal_code',
                'setting_value' => ['value' => '29000'],
                'description' => 'Código postal del almacén de origen para cotización de envíos.',
            ],
            [
                'setting_key' => 'auto_reserve_stock_on_checkout',
                'setting_value' => ['value' => true],
                'description' => 'Reserva automática de inventario al iniciar el proceso de checkout.',
            ],
        ];

        foreach ($settings as $setting) {
            OrderSetting::firstOrCreate(
                ['setting_key' => $setting['setting_key']],
                [
                    'setting_value' => $setting['setting_value'],
                    'description' => $setting['description'],
                ]
            );
        }
    }
}

