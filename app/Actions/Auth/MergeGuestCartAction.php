<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class MergeGuestCartAction
{
    public function execute(User $user, ?string $guestToken): ?Cart
    {
        if (empty($guestToken)) {
            return Cart::where('user_id', $user->id)->latest()->first();
        }

        return DB::transaction(function () use ($user, $guestToken) {
            $guestCart = Cart::with('items')->where('guest_token', $guestToken)->first();

            if (! $guestCart || $guestCart->items->isEmpty()) {
                return Cart::where('user_id', $user->id)->latest()->first();
            }

            $userCart = Cart::with('items')->where('user_id', $user->id)->latest()->first();

            // Si el usuario no tiene carrito previo, simplemente le asignamos el del invitado
            if (! $userCart) {
                $guestCart->update([
                    'user_id' => $user->id,
                    'guest_token' => null,
                ]);

                return $guestCart;
            }

            // Si ambos carritos existen, fusionamos los ítems en el carrito del usuario
            foreach ($guestCart->items as $guestItem) {
                $existingItem = CartItem::where('cart_id', $userCart->id)
                    ->where('product_variant_id', $guestItem->product_variant_id)
                    ->where('is_subscription', $guestItem->is_subscription)
                    ->where('subscription_interval_days', $guestItem->subscription_interval_days)
                    ->first();

                if ($existingItem) {
                    $existingItem->increment('quantity', $guestItem->quantity);
                } else {
                    $guestItem->update(['cart_id' => $userCart->id]);
                }
            }

            // Eliminar el carrito invitado antiguo
            $guestCart->delete();

            return $userCart->fresh(['items.variant.product']);
        });
    }
}

