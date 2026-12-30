<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Models\Address;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class ConvertGuestOrderToUserAction
{
    public function execute(string $publicTrackingToken, string $password): array
    {
        return DB::transaction(function () use ($publicTrackingToken, $password) {
            $order = Order::with('payments')->where('public_tracking_token', $publicTrackingToken)->first();

            if (! $order) {
                throw ValidationException::withMessages([
                    'tracking_token' => ['No se encontró ningún pedido con el código proporcionado.'],
                ]);
            }

            if (! $order->is_guest_order || empty($order->guest_email)) {
                throw ValidationException::withMessages([
                    'order' => ['Este pedido ya está vinculado a una cuenta de usuario existente.'],
                ]);
            }

            // Buscar si ya existe un usuario con este correo o crearlo
            $user = User::where('email', $order->guest_email)->first();

            if (! $user) {
                $user = User::create([
                    'name' => $order->guest_name ?: 'Cliente Altabruma',
                    'email' => $order->guest_email,
                    'phone' => $order->guest_phone,
                    'password' => Hash::make($password),
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

                $user->assignRole('customer');
            } else {
                // Si el usuario ya existe, actualizar password si no estaba seteada
                $user->update([
                    'password' => Hash::make($password),
                ]);
            }

            // Vincular stripe_customer_id previo de invitado si el usuario aún no tiene uno
            if (empty($user->stripe_customer_id)) {
                foreach ($order->payments as $payment) {
                    $stripeCustomerId = $payment->raw_gateway_response['customer_id'] ?? null;
                    if (is_string($stripeCustomerId) && str_starts_with($stripeCustomerId, 'cus_')) {
                        $user->update(['stripe_customer_id' => $stripeCustomerId]);
                        break;
                    }
                }
            }

            // Vincular el pedido al usuario
            $order->update([
                'user_id' => $user->id,
                'is_guest_order' => false,
            ]);

            // Guardar dirección de entrega en su libreta de direcciones si tiene snapshot
            if (! empty($order->shipping_address_snapshot)) {
                $snap = $order->shipping_address_snapshot;
                Address::create([
                    'user_id' => $user->id,
                    'label' => 'Dirección de mi primer pedido',
                    'recipient_name' => $snap['recipient_name'] ?? $user->name,
                    'recipient_phone' => $snap['recipient_phone'] ?? ($user->phone ?: ''),
                    'street' => $snap['street'] ?? '',
                    'ext_number' => $snap['ext_number'] ?? '',
                    'int_number' => $snap['int_number'] ?? null,
                    'neighborhood' => $snap['neighborhood'] ?? '',
                    'city' => $snap['city'] ?? '',
                    'municipality' => $snap['municipality'] ?? ($snap['city'] ?? ''),
                    'state_code' => $snap['state_code'] ?? 'CHIS',
                    'state_name' => $snap['state_name'] ?? 'Chiapas',
                    'postal_code' => $snap['postal_code'] ?? '',
                    'country_code' => $snap['country_code'] ?? 'MX',
                    'delivery_references' => $snap['delivery_references'] ?? null,
                    'is_default_shipping' => true,
                ]);
            }

            $token = $user->createToken('spa_auth_token')->plainTextToken;

            return [
                'user' => $user,
                'token' => $token,
                'order' => $order,
            ];
        });
    }
}

