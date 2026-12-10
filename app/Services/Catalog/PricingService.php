<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use App\Models\PriceListVariantTier;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Subscriptions\SubscriptionEligibilityService;

class PricingService
{
    public function resolveVariantPrice(
        ProductVariant $variant,
        ?User $user = null,
        int $quantity = 1,
        bool $isSubscription = false
    ): array {
        $basePrice = (float) $variant->base_price_mxn;
        $unitPrice = $basePrice;
        $discountPercent = 0.0;
        $isB2bPrice = false;
        $pricingTierApplied = null;

        // 1. Evaluación de Mayorista B2B
        if ($user && $user->price_list_id && $user->wholesale_approved_at) {
            $priceList = $user->priceList;

            if ($priceList && $priceList->is_active) {
                $isB2bPrice = true;

                // Buscar escala de volumen (Tier)
                $tier = PriceListVariantTier::where('price_list_id', $priceList->id)
                    ->where('product_variant_id', $variant->id)
                    ->where('min_quantity', '<=', $quantity)
                    ->orderBy('min_quantity', 'desc')
                    ->first();

                if ($tier) {
                    $unitPrice = (float) $tier->fixed_unit_price_mxn;
                    $discountPercent = $basePrice > 0 ? round((($basePrice - $unitPrice) / $basePrice) * 100, 2) : 0.0;
                    $pricingTierApplied = [
                        'min_quantity' => $tier->min_quantity,
                        'fixed_unit_price_mxn' => $unitPrice,
                    ];
                } else {
                    // Descuento global de la lista mayorista
                    $globalDiscount = (float) $priceList->global_discount_percent;
                    if ($globalDiscount > 0) {
                        $discountPercent = $globalDiscount;
                        $unitPrice = round($basePrice * (1 - ($globalDiscount / 100)), 2);
                    }
                }
            }
        }

        // 2. Si no es B2B y es suscripción recurrente, aplicar descuento de suscripción del producto solo si es elegible en 1.ª entrega
        if (! $isB2bPrice && $isSubscription && $variant->product) {
            $eligibleForFirstCycleDiscount = app(SubscriptionEligibilityService::class)
                ->isEligibleForFirstCycleDiscount($user);

            if ($eligibleForFirstCycleDiscount) {
                $subDiscount = (float) $variant->product->subscription_discount_percent;
                if ($subDiscount > 0) {
                    $discountPercent = $subDiscount;
                    $unitPrice = round($basePrice * (1 - ($subDiscount / 100)), 2);
                }
            }
        }

        $totalPrice = round($unitPrice * $quantity, 2);

        return [
            'base_price_mxn' => $basePrice,
            'unit_price_mxn' => $unitPrice,
            'total_price_mxn' => $totalPrice,
            'discount_percent' => $discountPercent,
            'discount_amount_per_unit' => round($basePrice - $unitPrice, 2),
            'is_b2b_price' => $isB2bPrice,
            'pricing_tier_applied' => $pricingTierApplied,
        ];
    }
}

