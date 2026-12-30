<?php

declare(strict_types=1);

namespace App\Actions\Orders;

use App\Enums\PaymentMethodTypeEnum;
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

    public function execute(
        Cart $cart,
        ?User $user = null,
        ?float $quotedShippingCost = null,
        ?PaymentMethodTypeEnum $paymentMethodType = null,
    ): array {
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

            // Regla fiscal México: precios mostrados ya incluyen IVA (Café 0%, Accesorios 16% incl.)
            $taxRate = (float) ($product->tax_rate ?? 0.00);
            $lineTax = $taxRate > 0
                ? round($lineSubtotal - ($lineSubtotal / (1 + ($taxRate / 100))), 2)
                : 0.00;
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
                'line_total_mxn' => $lineSubtotal,
                'is_subscription' => $item->is_subscription,
                'subscription_interval_days' => $item->subscription_interval_days,
            ];
        }

        // 2. Descuentos por cupón
        $coupon = $cart->coupon;
        $couponDiscount = 0.0;
        $freeShippingFromCoupon = false;

        if ($coupon && $coupon->isValid($itemsSubtotal)) {
            if ($coupon->discount_type === 'percentage') {
                $couponDiscount = round($itemsSubtotal * ((float) $coupon->discount_value / 100), 2);
            } elseif ($coupon->discount_type === 'fixed_amount') {
                $couponDiscount = min($itemsSubtotal, (float) $coupon->discount_value);
            } elseif ($coupon->discount_type === 'free_shipping') {
                $freeShippingFromCoupon = true;
            }

            if ($coupon->max_discount_mxn && $couponDiscount > (float) $coupon->max_discount_mxn) {
                $couponDiscount = (float) $coupon->max_discount_mxn;
            }
        }

        // 2b. Incentivo opcional por pago con Transferencia SPEI (configurable desde Admin -> Costos y Tarifas)
        $hasSubscription = collect($lines)->contains(fn (array $l): bool => (bool) ($l['is_subscription'] ?? false));
        $speiDiscountPercent = max(0.0, min(50.0, (float) OrderSetting::get('spei_discount_percent', 0.0)));
        $afterCouponSubtotal = max(0.0, $itemsSubtotal - $couponDiscount);
        $speiPotentialDiscount = (! $hasSubscription && $speiDiscountPercent > 0)
            ? round($afterCouponSubtotal * ($speiDiscountPercent / 100), 2)
            : 0.0;
        $speiAppliedDiscount = ($paymentMethodType === PaymentMethodTypeEnum::SpeiTransfer)
            ? $speiPotentialDiscount
            : 0.0;

        $discountTotal = min($itemsSubtotal, round($couponDiscount + $speiAppliedDiscount, 2));

        if ($itemsTaxTotal > 0 && $discountTotal > 0 && $itemsSubtotal > 0) {
            $discountRatio = max(0.0, ($itemsSubtotal - $discountTotal) / $itemsSubtotal);
            $itemsTaxTotal = round($itemsTaxTotal * $discountRatio, 2);
        }

        // 3. Costo y regla de envío gratis (precios en México con IVA incluido)
        $defaultBaseShipping = (float) OrderSetting::get('base_shipping_cost_mxn', 150.00);
        $freeShippingThreshold = (float) OrderSetting::get('free_shipping_threshold_mxn', 999.00);
        $isFreeShipping = $freeShippingFromCoupon || ($itemsSubtotal >= $freeShippingThreshold);

        $baseShipping = $quotedShippingCost !== null ? $quotedShippingCost : $defaultBaseShipping;
        $shippingTotal = $isFreeShipping ? 0.00 : round((float) $baseShipping, 2);

        // Desglose informativo del 16% de IVA ya incluido en el envío
        $shippingTax = $shippingTotal > 0
            ? round($shippingTotal - ($shippingTotal / 1.16), 2)
            : 0.00;

        // 4. Gran Total (IVA ya incluido en precios y envío)
        $grandTotal = max(0.00, round(($itemsSubtotal - $discountTotal) + $shippingTotal, 2));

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
            'free_shipping_threshold_mxn' => round($freeShippingThreshold, 2),
            'spei_discount_percent' => $speiDiscountPercent,
            'spei_potential_discount_mxn' => $speiPotentialDiscount,
            'spei_discount_applied_mxn' => $speiAppliedDiscount,
            'coupon_applied' => $coupon ? [
                'code' => $coupon->code,
                'discount_type' => $coupon->discount_type,
                'discount_value' => (float) $coupon->discount_value,
            ] : null,
        ];
    }
}

