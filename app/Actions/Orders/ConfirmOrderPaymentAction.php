<?php

declare(strict_types=1);

namespace App\Actions\Orders;

use App\Actions\Inventory\CommitOrderStockAction;
use App\Actions\Subscriptions\ActivateSubscriptionFromOrderAction;
use App\Enums\OrderStatusEnum;
use App\Enums\PaymentGatewayEnum;
use App\Enums\PaymentStatusEnum;
use App\Events\OrderPaid;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Payment;
use App\Services\Payments\StripeFeeCalculator;
use Illuminate\Support\Facades\DB;

class ConfirmOrderPaymentAction
{
    public function __construct(
        private readonly CommitOrderStockAction $commitOrderStockAction,
        private readonly ActivateSubscriptionFromOrderAction $activateSubscriptionFromOrderAction,
    ) {}

    /**
     * @param  array<string, mixed>|null  $cardDetails
     * @param  array{gateway_fee_mxn: float, gateway_fee_vat_mxn: float, net_received_mxn: float, is_estimated?: bool}|null  $feeBreakdown
     */
    public function execute(
        Payment $payment,
        ?string $gatewayChargeId = null,
        ?array $cardDetails = null,
        string $comment = 'Pago confirmado exitosamente.',
        ?array $feeBreakdown = null,
        bool $isManualOutsideGateway = false,
    ): Order {
        return DB::transaction(function () use ($payment, $gatewayChargeId, $cardDetails, $comment, $feeBreakdown, $isManualOutsideGateway): Order {
            /** @var Payment $lockedPayment */
            $lockedPayment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $order = $lockedPayment->order()->lockForUpdate()->firstOrFail();

            $fees = $this->resolveFees($lockedPayment, $feeBreakdown, $isManualOutsideGateway);
            $isOrderAlreadyConfirmed = $order->paid_at !== null && $order->status !== OrderStatusEnum::PendingPayment;

            if ($lockedPayment->status === PaymentStatusEnum::Succeeded && $isOrderAlreadyConfirmed) {
                if ($feeBreakdown !== null || $lockedPayment->net_received_mxn === null || $lockedPayment->paid_at === null) {
                    $lockedPayment->update([
                        'paid_at' => $lockedPayment->paid_at ?? $order->paid_at ?? now(),
                        'gateway_charge_id' => $gatewayChargeId ?? $lockedPayment->gateway_charge_id,
                        'gateway_fee_mxn' => $fees['gateway_fee_mxn'],
                        'gateway_fee_vat_mxn' => $fees['gateway_fee_vat_mxn'],
                        'net_received_mxn' => $fees['net_received_mxn'],
                    ]);
                }

                if ($order->user_id && $order->subscription_id === null) {
                    $this->activateSubscriptionFromOrderAction->execute($order, $lockedPayment, $cardDetails);
                }

                return $order->fresh(['items', 'payments', 'subscription']);
            }

            $confirmedAt = $lockedPayment->paid_at ?? now();

            $lockedPayment->update([
                'status' => PaymentStatusEnum::Succeeded,
                'paid_at' => $confirmedAt,
                'gateway_charge_id' => $gatewayChargeId ?? $lockedPayment->gateway_charge_id,
                'gateway_fee_mxn' => $fees['gateway_fee_mxn'],
                'gateway_fee_vat_mxn' => $fees['gateway_fee_vat_mxn'],
                'net_received_mxn' => $fees['net_received_mxn'],
            ]);

            if (! $isOrderAlreadyConfirmed) {
                $previousStatus = $order->status->value;
                $order->update([
                    'status' => OrderStatusEnum::PaymentConfirmed,
                    'paid_at' => $order->paid_at ?? $confirmedAt,
                ]);

                // Deducción definitiva de inventario físico y asignación de lote FEFO
                $this->commitOrderStockAction->execute($order);

                OrderStatusHistory::create([
                    'order_id' => $order->id,
                    'previous_status' => $previousStatus,
                    'new_status' => OrderStatusEnum::PaymentConfirmed->value,
                    'comment' => $comment,
                    'is_visible_to_customer' => true,
                ]);

                // Activar suscripción si la orden contiene artículos de suscripción
                $this->activateSubscriptionFromOrderAction->execute($order, $lockedPayment, $cardDetails);

                event(new OrderPaid($order->fresh(), $lockedPayment));
            }

            return $order->fresh(['items', 'payments', 'subscription']);
        });
    }

    /**
     * @param  array{gateway_fee_mxn: float, gateway_fee_vat_mxn: float, net_received_mxn: float, is_estimated?: bool}|null  $feeBreakdown
     * @return array{gateway_fee_mxn: float, gateway_fee_vat_mxn: float, net_received_mxn: float}
     */
    private function resolveFees(Payment $payment, ?array $feeBreakdown, bool $isManualOutsideGateway): array
    {
        if ($feeBreakdown !== null) {
            return [
                'gateway_fee_mxn' => round((float) $feeBreakdown['gateway_fee_mxn'], 2),
                'gateway_fee_vat_mxn' => round((float) $feeBreakdown['gateway_fee_vat_mxn'], 2),
                'net_received_mxn' => round((float) $feeBreakdown['net_received_mxn'], 2),
            ];
        }

        if ($payment->gateway === PaymentGatewayEnum::Stripe) {
            $estimated = StripeFeeCalculator::estimateForStripeMexico(
                $payment->payment_method_type,
                (float) $payment->amount_mxn,
                $isManualOutsideGateway
            );

            return [
                'gateway_fee_mxn' => $estimated['gateway_fee_mxn'],
                'gateway_fee_vat_mxn' => $estimated['gateway_fee_vat_mxn'],
                'net_received_mxn' => $estimated['net_received_mxn'],
            ];
        }

        return [
            'gateway_fee_mxn' => 0.00,
            'gateway_fee_vat_mxn' => 0.00,
            'net_received_mxn' => round((float) $payment->amount_mxn, 2),
        ];
    }
}
