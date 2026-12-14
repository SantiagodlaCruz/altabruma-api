<?php

declare(strict_types=1);

namespace App\Actions\Orders;

use App\Actions\Inventory\CommitOrderStockAction;
use App\Actions\Subscriptions\ActivateSubscriptionFromOrderAction;
use App\Enums\OrderStatusEnum;
use App\Enums\PaymentStatusEnum;
use App\Events\OrderPaid;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;

class ConfirmOrderPaymentAction
{
    public function __construct(
        private readonly CommitOrderStockAction $commitOrderStockAction,
        private readonly ActivateSubscriptionFromOrderAction $activateSubscriptionFromOrderAction,
    ) {}

    public function execute(
        Payment $payment,
        ?string $gatewayChargeId = null,
        ?array $cardDetails = null,
        string $comment = 'Pago confirmado exitosamente.'
    ): Order {
        return DB::transaction(function () use ($payment, $gatewayChargeId, $cardDetails, $comment): Order {
            /** @var Payment $lockedPayment */
            $lockedPayment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $order = $lockedPayment->order()->lockForUpdate()->firstOrFail();

            if ($lockedPayment->status === PaymentStatusEnum::Succeeded) {
                if ($order->user_id && $order->subscription_id === null) {
                    $this->activateSubscriptionFromOrderAction->execute($order, $lockedPayment, $cardDetails);
                }

                return $order->fresh(['items', 'payments', 'subscription']);
            }

            $lockedPayment->update([
                'status' => PaymentStatusEnum::Succeeded,
                'paid_at' => now(),
                'gateway_charge_id' => $gatewayChargeId ?? $lockedPayment->gateway_charge_id,
            ]);

            $previousStatus = $order->status->value;
            $order->update([
                'status' => OrderStatusEnum::PaymentConfirmed,
                'paid_at' => now(),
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

            return $order->fresh(['items', 'payments', 'subscription']);
        });
    }
}
