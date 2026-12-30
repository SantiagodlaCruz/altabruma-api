<?php

declare(strict_types=1);

namespace App\Services\Subscriptions;

use App\Actions\Inventory\ReleaseReservedStockAction;
use App\Actions\Inventory\ReserveOrderStockAction;
use App\Actions\Orders\ConfirmOrderPaymentAction;
use App\Actions\Orders\GenerateOrderNumberAction;
use App\Enums\OrderStatusEnum;
use App\Enums\OrderTypeEnum;
use App\Enums\PaymentGatewayEnum;
use App\Enums\PaymentMethodTypeEnum;
use App\Enums\PaymentStatusEnum;
use App\Enums\SubscriptionStatusEnum;
use App\Exceptions\InsufficientCoffeeStockException;
use App\Models\Address;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderSetting;
use App\Models\OrderStatusHistory;
use App\Models\Payment;
use App\Models\Subscription;
use App\Services\Payments\PaymentGatewayManager;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class SubscriptionEngineService
{
    public const int MAX_FAILED_ATTEMPTS = 3;

    public function __construct(
        private readonly GenerateOrderNumberAction $generateOrderNumberAction,
        private readonly ReserveOrderStockAction $reserveOrderStockAction,
        private readonly ReleaseReservedStockAction $releaseReservedStockAction,
        private readonly ConfirmOrderPaymentAction $confirmOrderPaymentAction,
        private readonly PaymentGatewayManager $paymentGatewayManager,
    ) {}

    /**
     * Evalúa y cobra todas las suscripciones activas cuya próxima fecha de cobro venció.
     *
     * @return array{
     *   processed: int,
     *   succeeded: int,
     *   failed: int,
     *   skipped: int,
     *   results: array<int, array<string, mixed>>
     * }
     */
    public function processDueSubscriptions(?CarbonInterface $asOfDate = null): array
    {
        $cutoffDate = ($asOfDate ?? now())->toDateString();

        $dueSubscriptions = Subscription::query()
            ->where('status', SubscriptionStatusEnum::Active)
            ->whereDate('next_billing_date', '<=', $cutoffDate)
            ->orderBy('id')
            ->get();

        $succeeded = 0;
        $failed = 0;
        $skipped = 0;
        $results = [];

        foreach ($dueSubscriptions as $subscription) {
            $result = $this->renewSubscription($subscription);
            $results[] = $result;

            match ($result['status']) {
                'succeeded' => $succeeded++,
                'failed' => $failed++,
                default => $skipped++,
            };
        }

        return [
            'processed' => $dueSubscriptions->count(),
            'succeeded' => $succeeded,
            'failed' => $failed,
            'skipped' => $skipped,
            'results' => $results,
        ];
    }

    /**
     * Genera una orden hija para el siguiente ciclo, reserva inventario y ejecuta el cargo off-session.
     *
     * @return array<string, mixed>
     */
    public function renewSubscription(Subscription $subscription): array
    {
        $subscription->loadMissing([
            'user',
            'items.variant.product',
            'items.variant.grindType',
            'preferredShippingAddress',
            'paymentMethod',
        ]);

        if ($subscription->status !== SubscriptionStatusEnum::Active) {
            return [
                'subscription_id' => $subscription->id,
                'status' => 'skipped_not_active',
            ];
        }

        if ($subscription->items->isEmpty() || ! $subscription->preferredShippingAddress || ! $subscription->paymentMethod) {
            return [
                'subscription_id' => $subscription->id,
                'status' => 'skipped_incomplete_configuration',
            ];
        }

        $nextCycleNumber = ((int) $subscription->completed_cycles_count) + 1;
        $discountStartsAtCycle = max(1, (int) $subscription->discount_starts_at_cycle);
        $applyDiscount = $nextCycleNumber >= $discountStartsAtCycle;

        $calculated = $this->calculateRenewalTotals($subscription, $applyDiscount);

        if (empty($calculated['lines'])) {
            return [
                'subscription_id' => $subscription->id,
                'status' => 'skipped_no_active_items',
            ];
        }

        try {
            $renewalOrder = DB::transaction(function () use ($subscription, $calculated): Order {
                /** @var Address $address */
                $address = $subscription->preferredShippingAddress;
                $orderNumber = $this->generateOrderNumberAction->execute();

                $order = Order::create([
                    'order_number' => $orderNumber,
                    'user_id' => $subscription->user_id,
                    'is_guest_order' => false,
                    'order_type' => OrderTypeEnum::SubscriptionRecurring,
                    'subscription_id' => $subscription->id,
                    'status' => OrderStatusEnum::PendingPayment,
                    'subtotal_mxn' => $calculated['subtotal_mxn'],
                    'discount_total_mxn' => 0.00,
                    'shipping_total_mxn' => $calculated['shipping_total_mxn'],
                    'shipping_tax_mxn' => $calculated['shipping_tax_mxn'],
                    'items_tax_total_mxn' => $calculated['items_tax_total_mxn'],
                    'grand_total_mxn' => $calculated['grand_total_mxn'],
                    'total_weight_grams' => $calculated['total_weight_grams'],
                    'shipping_address_snapshot' => [
                        'recipient_name' => $address->recipient_name,
                        'recipient_phone' => $address->recipient_phone,
                        'street' => $address->street,
                        'ext_number' => $address->ext_number,
                        'int_number' => $address->int_number,
                        'neighborhood' => $address->neighborhood,
                        'city' => $address->city,
                        'municipality' => $address->municipality,
                        'state_code' => $address->state_code,
                        'state_name' => $address->state_name,
                        'postal_code' => $address->postal_code,
                        'country_code' => $address->country_code,
                        'delivery_references' => $address->delivery_references,
                    ],
                    'customer_notes' => 'Renovación automática de suscripción.',
                    'requires_cfdi_invoice' => false,
                ]);

                foreach ($calculated['lines'] as $line) {
                    OrderItem::create([
                        'order_id' => $order->id,
                        'product_id' => $line['product_id'],
                        'product_variant_id' => $line['product_variant_id'],
                        'sku_snapshot' => $line['sku'],
                        'product_name_snapshot' => $line['product_name'],
                        'variant_label_snapshot' => $line['variant_label'],
                        'grind_type_snapshot' => $line['grind_type'],
                        'weight_grams_snapshot' => $line['weight_grams'],
                        'fulfillment_mode_snapshot' => $line['fulfillment_mode'],
                        'is_subscription' => true,
                        'subscription_interval_days' => $subscription->interval_days,
                        'quantity' => $line['quantity'],
                        'unit_price_mxn' => $line['unit_price_mxn'],
                        'tax_rate' => $line['tax_rate'],
                        'tax_amount_mxn' => $line['tax_amount_mxn'],
                        'line_total_mxn' => $line['line_total_mxn'],
                    ]);
                }

                $this->reserveOrderStockAction->execute($order);

                return $order;
            });
        } catch (InsufficientCoffeeStockException $e) {
            return [
                'subscription_id' => $subscription->id,
                'status' => 'skipped_out_of_stock',
                'reason' => $e->getMessage(),
            ];
        }

        $gatewayEnum = $subscription->payment_gateway instanceof PaymentGatewayEnum
            ? $subscription->payment_gateway
            : PaymentGatewayEnum::Stripe;

        $adapter = $this->paymentGatewayManager->resolve($gatewayEnum);
        $chargeResult = $adapter->chargeRecurringSubscription($renewalOrder, $subscription->paymentMethod);

        if ($chargeResult->status === PaymentStatusEnum::Succeeded) {
            $payment = Payment::create([
                'order_id' => $renewalOrder->id,
                'gateway' => $gatewayEnum,
                'payment_method_type' => PaymentMethodTypeEnum::Card,
                'gateway_payment_intent_id' => $chargeResult->gatewayPaymentIntentId,
                'status' => PaymentStatusEnum::Processing,
                'amount_mxn' => $renewalOrder->grand_total_mxn,
                'raw_gateway_response' => $chargeResult->rawResponse,
            ]);

            $this->confirmOrderPaymentAction->execute(
                payment: $payment,
                gatewayChargeId: $chargeResult->rawResponse['charge_id'] ?? null,
                comment: "Renovación automática ciclo #{$nextCycleNumber} cobrada exitosamente."
            );

            $subscription->update([
                'completed_cycles_count' => $nextCycleNumber,
                'failed_attempts_count' => 0,
                'next_billing_date' => now()->addDays((int) $subscription->interval_days)->toDateString(),
            ]);

            return [
                'subscription_id' => $subscription->id,
                'status' => 'succeeded',
                'order_id' => $renewalOrder->id,
                'order_number' => $renewalOrder->order_number,
                'cycle' => $nextCycleNumber,
                'discount_applied' => $applyDiscount,
                'grand_total_mxn' => (float) $renewalOrder->grand_total_mxn,
            ];
        }

        // Fallo de cobro: liberar inventario reservado, cancelar orden hija e incrementar reintentos
        $failureCode = $chargeResult->rawResponse['failure_code'] ?? 'recurring_charge_failed';
        $failureMessage = $chargeResult->rawResponse['failure_message'] ?? 'No se pudo realizar el cargo recurrente.';

        $this->releaseReservedStockAction->execute($renewalOrder, "Fallo en cobro recurrente: {$failureCode}");

        DB::transaction(function () use ($renewalOrder, $gatewayEnum, $chargeResult, $failureCode, $failureMessage, $subscription): void {
            Payment::create([
                'order_id' => $renewalOrder->id,
                'gateway' => $gatewayEnum,
                'payment_method_type' => PaymentMethodTypeEnum::Card,
                'gateway_payment_intent_id' => $chargeResult->gatewayPaymentIntentId,
                'status' => PaymentStatusEnum::Failed,
                'amount_mxn' => $renewalOrder->grand_total_mxn,
                'failure_code' => (string) $failureCode,
                'failure_message' => (string) $failureMessage,
                'raw_gateway_response' => $chargeResult->rawResponse,
            ]);

            $previousOrderStatus = $renewalOrder->status->value;
            $renewalOrder->update([
                'status' => OrderStatusEnum::Cancelled,
                'cancelled_at' => now(),
            ]);

            OrderStatusHistory::create([
                'order_id' => $renewalOrder->id,
                'previous_status' => $previousOrderStatus,
                'new_status' => OrderStatusEnum::Cancelled->value,
                'comment' => "Fallo al cobrar renovación: {$failureMessage}",
                'is_visible_to_customer' => true,
            ]);

            $attempts = ((int) $subscription->failed_attempts_count) + 1;

            if ($attempts >= self::MAX_FAILED_ATTEMPTS) {
                $subscription->update([
                    'status' => SubscriptionStatusEnum::PastDue,
                    'failed_attempts_count' => $attempts,
                ]);
            } else {
                $subscription->update([
                    'failed_attempts_count' => $attempts,
                    'next_billing_date' => now()->addDay()->toDateString(),
                ]);
            }
        });

        $freshSub = $subscription->fresh();

        return [
            'subscription_id' => $subscription->id,
            'status' => 'failed',
            'order_id' => $renewalOrder->id,
            'attempts' => (int) $freshSub->failed_attempts_count,
            'subscription_status' => $freshSub->status->value,
            'failure_code' => $failureCode,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function calculateRenewalTotals(Subscription $subscription, bool $applyDiscount): array
    {
        $lines = [];
        $itemsSubtotal = 0.0;
        $itemsTaxTotal = 0.0;
        $totalWeightGrams = 0.0;

        foreach ($subscription->items as $subItem) {
            $variant = $subItem->variant;
            $product = $variant?->product;

            if (! $variant || ! $variant->is_active || ! $product) {
                continue;
            }

            $basePrice = (float) ($subItem->unit_price_locked_mxn ?? $variant->base_price_mxn);
            $discountPct = $applyDiscount ? (float) $subItem->discount_percent : 0.0;
            $unitPrice = $discountPct > 0
                ? round($basePrice * (1 - ($discountPct / 100)), 2)
                : round($basePrice, 2);

            $quantity = (int) $subItem->quantity;
            $lineSubtotal = round($unitPrice * $quantity, 2);
            $itemsSubtotal += $lineSubtotal;

            $weight = (float) ($variant->weight_grams ?? 0.0);
            $totalWeightGrams += ($weight * $quantity);

            $taxRate = (float) ($product->tax_rate ?? 0.00);
            $lineTax = $taxRate > 0
                ? round($lineSubtotal - ($lineSubtotal / (1 + ($taxRate / 100))), 2)
                : 0.00;
            $itemsTaxTotal += $lineTax;

            $lines[] = [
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
            ];
        }

        $freeShippingThreshold = (float) OrderSetting::get('free_shipping_threshold_mxn', 999.00);
        $baseShipping = (float) OrderSetting::get('base_shipping_cost_mxn', 150.00);
        $isFreeShipping = $itemsSubtotal >= $freeShippingThreshold;
        $shippingTotal = $isFreeShipping ? 0.00 : round($baseShipping, 2);
        $shippingTax = $shippingTotal > 0
            ? round($shippingTotal - ($shippingTotal / 1.16), 2)
            : 0.00;
        $grandTotal = round($itemsSubtotal + $shippingTotal, 2);

        return [
            'lines' => $lines,
            'subtotal_mxn' => round($itemsSubtotal, 2),
            'shipping_total_mxn' => round($shippingTotal, 2),
            'shipping_tax_mxn' => round($shippingTax, 2),
            'items_tax_total_mxn' => round($itemsTaxTotal, 2),
            'grand_total_mxn' => $grandTotal,
            'total_weight_grams' => round($totalWeightGrams, 2),
        ];
    }
}
