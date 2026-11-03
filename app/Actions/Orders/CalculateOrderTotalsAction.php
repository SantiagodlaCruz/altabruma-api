<?php

declare(strict_types=1);

namespace App\Actions\Orders;

use App\Models\Cart;
use App\Models\Coupon;
use App\Models\OrderSetting;
use App\Models\User;
use App\Services\Catalog\PricingService;

class CalculateOrderTotalsAction
{
    public function __construct(
        protected PricingService $pricingService
    ) {}

    public function execute(Cart $cart, ?User $user = null, ?float $quotedShippingCost = null): array
    {
        $cart->loadMissing(['items.variant.product', 'coupon']);

        $lines = [];
        $itemsSubtotal = 0.0;
        $itemsTaxTotal = 0.0;
        $totalWeightGrams = 0.0;

        foreach ($cart->items as $item) {
            $variant = $item->variant;
            if (! $variant) {
                continue;
            }

            $product = $variant->product;
            $quantity = $item->quantity;

            // Precio resuelto según B2C o B2B
            $pricing = $this->pricingService->resolveVariantPrice(
                variant: $variant,
                user: $user,
                quantity: $quantity,
                isSubscription: $item->is_subscription
            );

            $unitPrice = $pricing['unit_price_mxn'];
            $lineSubtotal = round($unitPrice * $quantity, 2);
            $itemsSubtotal += $lineSubtotal;

            // Peso acumulado
            $weight = (float) ($variant->weight_grams ?? 0.0);
            $totalWeightGrams += ($weight * $quantity);

            // Regla fiscal: Café 0% IVA, Accesorios 16% IVA
            $taxRate = (float) ($product->tax_rate ?? 0.00);
            $lineTax = $taxRate > 0 ? round($lineSubtotal * ($taxRate / 100), 2) : 0.00;
            $itemsTaxTotal += $lineTax;

            $lines[] = [
                'cart_item_id' => $item->id,
                'product_id' => $product->id,
                'product_variant_id' => $variant->id,
                'product_name' => $product->name,
                'variant_label' => $variant->presentation_label,
                'sku' => $variant->sku,
                'grind_type' => $variant->grindType?->name,
                'weight_grams' => $weight,
                'fulfillment_mode' => $variant->fulfillment_mode,
                'quantity' => $quantity,
                'unit_price_mxn' => $unitPrice,
                'tax_rate' => $taxRate,
                'tax_amount_mxn' => $lineTax,
                'line_total_mxn' => round($lineSubtotal + $lineTax, 2),
                'is_subscription' => $item->is_subscription,
                'subscription_interval_days' => $item->subscription_interval_days,
            ];
        }

        // 2. Descuentos por cupón
        $coupon = $cart->coupon;
        $discountTotal = 0.0;
        $freeShippingFromCoupon = false;

        if ($coupon && $coupon->isValid($itemsSubtotal)) {
            if ($coupon->discount_type === 'percentage') {
                $discountTotal = round($itemsSubtotal * ((float) $coupon->discount_value / 100), 2);
            } elseif ($coupon->discount_type === 'fixed_amount') {
                $discountTotal = min($itemsSubtotal, (float) $coupon->discount_value);
            } elseif ($coupon->discount_type === 'free_shipping') {
                $freeShippingFromCoupon = true;
            }

            if ($coupon->max_discount_mxn && $discountTotal > (float) $coupon->max_discount_mxn) {
                $discountTotal = (float) $coupon->max_discount_mxn;
            }
        }

        // 3. Costo y regla de envío gratis
        $freeShippingThreshold = (float) OrderSetting::get('free_shipping_threshold_mxn', 999.00);
        $isFreeShipping = $freeShippingFromCoupon || ($itemsSubtotal >= $freeShippingThreshold);

        $baseShipping = $quotedShippingCost !== null ? $quotedShippingCost : 150.00;
        $shippingTotal = $isFreeShipping ? 0.00 : $baseShipping;
        
        // El envío causa 16% de IVA en México si tiene costo
        $shippingTax = $shippingTotal > 0 ? round($shippingTotal * 0.16, 2) : 0.00;

        // 4. Gran Total
        $grandTotal = max(0.00, round(($itemsSubtotal - $discountTotal) + $itemsTaxTotal + $shippingTotal + $shippingTax, 2));

        return [
            'lines' => $lines,
            'subtotal_mxn' => round($itemsSubtotal, 2),
            'discount_total_mxn' => round($discountTotal, 2),
            'shipping_total_mxn' => round($shippingTotal, 2),
            'shipping_tax_mxn' => round($shippingTax, 2),
            'items_tax_total_mxn' => round($itemsTaxTotal, 2),
            'grand_total_mxn' => $grandTotal,
            'total_weight_grams' => round($totalWeightGrams, 2),
            'is_free_shipping' => $isFreeShipping,
            'coupon_applied' => $coupon ? [
                'code' => $coupon->code,
                'discount_type' => $coupon->discount_type,
                'discount_value' => (float) $coupon->discount_value,
            ] : null,
        ];
    }
}

