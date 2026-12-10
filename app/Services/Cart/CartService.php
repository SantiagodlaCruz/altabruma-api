<?php

declare(strict_types=1);

namespace App\Services\Cart;

use App\Actions\Orders\CalculateOrderTotalsAction;
use App\DTOs\Cart\AddCartItemDTO;
use App\Exceptions\InsufficientCoffeeStockException;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Coupon;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CartService
{
    public function __construct(
        protected CalculateOrderTotalsAction $calculateOrderTotalsAction
    ) {}

    public function resolveCart(?User $user = null, ?string $guestToken = null): Cart
    {
        if ($user) {
            $cart = Cart::where('user_id', $user->id)
                ->whereNull('converted_order_id')
                ->latest()
                ->first();
            if ($cart) {
                return $cart->loadMissing(['items.variant.product.coffeeOrigin', 'items.variant.grindType', 'coupon']);
            }

            return Cart::create([
                'user_id' => $user->id,
                'currency' => 'MXN',
            ]);
        }

        if ($guestToken) {
            $cart = Cart::where('guest_token', $guestToken)
                ->whereNull('converted_order_id')
                ->latest()
                ->first();
            if ($cart) {
                return $cart->loadMissing(['items.variant.product.coffeeOrigin', 'items.variant.grindType', 'coupon']);
            }
        }

        return Cart::create([
            'guest_token' => $guestToken ?: (string) Str::uuid(),
            'currency' => 'MXN',
            'expires_at' => now()->addDays(14),
        ]);
    }

    public function addItem(Cart $cart, AddCartItemDTO $dto, ?User $user = null): Cart
    {
        $variant = ProductVariant::with(['recipes.inventoryItem', 'product'])->findOrFail($dto->productVariantId);

        if (! $variant->is_active) {
            throw ValidationException::withMessages(['variant' => ['Esta presentación de café no está disponible actualmente.']]);
        }

        if ($dto->isSubscription) {
            if (! $user) {
                throw ValidationException::withMessages([
                    'subscription' => ['Las suscripciones requieren iniciar sesión o crear una cuenta en ALTABRUMA.'],
                ]);
            }

            if (! $variant->product?->allow_subscription) {
                throw ValidationException::withMessages([
                    'subscription' => ['Este producto no está disponible para compra por suscripción.'],
                ]);
            }
        }

        // Validar stock disponible preliminar
        foreach ($variant->recipes as $recipe) {
            $item = $recipe->inventoryItem;
            $required = (float) $recipe->quantity_required * $dto->quantity;
            if ($item && $item->available_stock < $required) {
                throw new InsufficientCoffeeStockException(
                    "Lo sentimos, no hay suficientes existencias de [{$variant->presentation_label}]."
                );
            }
        }

        DB::transaction(function () use ($cart, $dto) {
            $existing = CartItem::where('cart_id', $cart->id)
                ->where('product_variant_id', $dto->productVariantId)
                ->where('is_subscription', $dto->isSubscription)
                ->where('subscription_interval_days', $dto->subscriptionIntervalDays)
                ->first();

            if ($existing) {
                $existing->increment('quantity', $dto->quantity);
            } else {
                CartItem::create([
                    'cart_id' => $cart->id,
                    'product_variant_id' => $dto->productVariantId,
                    'quantity' => $dto->quantity,
                    'is_subscription' => $dto->isSubscription,
                    'subscription_interval_days' => $dto->subscriptionIntervalDays,
                ]);
            }
        });

        return $cart->fresh(['items.variant.product.coffeeOrigin', 'items.variant.grindType', 'coupon']);
    }

    public function updateItemQuantity(Cart $cart, int $itemId, int $quantity): Cart
    {
        $item = CartItem::where('cart_id', $cart->id)->where('id', $itemId)->firstOrFail();

        if ($quantity <= 0) {
            $item->delete();
        } else {
            $item->update(['quantity' => $quantity]);
        }

        return $cart->fresh(['items.variant.product.coffeeOrigin', 'items.variant.grindType', 'coupon']);
    }

    public function removeItem(Cart $cart, int $itemId): Cart
    {
        CartItem::where('cart_id', $cart->id)->where('id', $itemId)->delete();

        return $cart->fresh(['items.variant.product.coffeeOrigin', 'items.variant.grindType', 'coupon']);
    }

    public function applyCoupon(Cart $cart, string $couponCode): Cart
    {
        $coupon = Coupon::where('code', strtoupper(trim($couponCode)))->first();

        if (! $coupon) {
            throw ValidationException::withMessages(['coupon' => ['El código de cupón no existe.']]);
        }

        $totals = $this->calculateOrderTotalsAction->execute($cart);
        if (! $coupon->isValid($totals['subtotal_mxn'])) {
            throw ValidationException::withMessages(['coupon' => ['El cupón no es válido o no cumple con el monto mínimo.']]);
        }

        $cart->update(['coupon_id' => $coupon->id]);

        return $cart->fresh(['items.variant.product.coffeeOrigin', 'items.variant.grindType', 'coupon']);
    }

    public function removeCoupon(Cart $cart): Cart
    {
        $cart->update(['coupon_id' => null]);

        return $cart->fresh(['items.variant.product.coffeeOrigin', 'items.variant.grindType', 'coupon']);
    }

    public function getCalculatedTotals(Cart $cart, ?User $user = null): array
    {
        return $this->calculateOrderTotalsAction->execute($cart, $user);
    }
}

