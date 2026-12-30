<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Inventory\CommitOrderStockAction;
use App\Actions\Inventory\ReleaseReservedStockAction;
use App\Actions\Orders\ConfirmOrderPaymentAction;
use App\Enums\OrderStatusEnum;
use App\Enums\PaymentStatusEnum;
use App\Models\OrderStatusHistory;
use App\Models\Payment;
use App\Models\WebhookEvent;
use App\Services\Payments\Gateways\StripeGatewayService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

class ProcessStripeWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public readonly int $webhookEventId
    ) {}

    public function handle(?CommitOrderStockAction $commitOrderStockAction = null): void
    {
        $confirmOrderPaymentAction = app(ConfirmOrderPaymentAction::class);

        $event = WebhookEvent::find($this->webhookEventId);
        if (! $event || $event->processing_status === 'processed') {
            return;
        }

        $payload = $event->payload;
        $eventType = $event->event_type;
        $dataObject = $payload['data']['object'] ?? $payload;

        $intentId = $eventType === 'charge.succeeded'
            ? ($dataObject['payment_intent'] ?? ($dataObject['id'] ?? null))
            : ($dataObject['id'] ?? null);

        if (in_array($eventType, ['payment_intent.succeeded', 'charge.succeeded'], true) && $intentId) {
            DB::transaction(function () use ($intentId, $event, $eventType, $dataObject, $confirmOrderPaymentAction) {
                $payment = Payment::where('gateway_payment_intent_id', $intentId)->lockForUpdate()->first();

                if ($payment) {
                    $chargeId = $eventType === 'charge.succeeded'
                        ? ($dataObject['id'] ?? ($dataObject['charge'] ?? null))
                        : ($dataObject['latest_charge'] ?? ($dataObject['charge'] ?? null));
                    if (is_array($chargeId)) {
                        $chargeId = $chargeId['id'] ?? null;
                    }

                    $card = $dataObject['charges']['data'][0]['payment_method_details']['card']
                        ?? $dataObject['payment_method_details']['card']
                        ?? null;

                    $cardDetails = null;
                    if (is_array($card) || ! empty($dataObject['payment_method'])) {
                        $cardDetails = [
                            'gateway_payment_method_id' => $dataObject['payment_method'] ?? null,
                            'card_brand' => isset($card['brand']) ? strtolower((string) $card['brand']) : null,
                            'card_last_four' => $card['last4'] ?? null,
                            'exp_month' => isset($card['exp_month']) ? (int) $card['exp_month'] : null,
                            'exp_year' => isset($card['exp_year']) ? (int) $card['exp_year'] : null,
                        ];
                    }

                    $feeBreakdown = app(StripeGatewayService::class)->tryFetchChargeFeeBreakdown(
                        is_string($chargeId) ? $chargeId : null,
                        (float) $payment->amount_mxn,
                        is_array($dataObject) ? $dataObject : null
                    );

                    $confirmOrderPaymentAction->execute(
                        payment: $payment,
                        gatewayChargeId: is_string($chargeId) ? $chargeId : null,
                        cardDetails: $cardDetails,
                        comment: 'Pago confirmado exitosamente vía Webhook de Stripe México.',
                        feeBreakdown: $feeBreakdown,
                    );
                }

                $event->update([
                    'processing_status' => 'processed',
                    'processed_at' => now(),
                ]);
            });
        } elseif ($eventType === 'payment_intent.partially_funded' && $intentId) {
            DB::transaction(function () use ($intentId, $event, $dataObject) {
                $payment = Payment::where('gateway_payment_intent_id', $intentId)->lockForUpdate()->first();

                if ($payment && $payment->status !== PaymentStatusEnum::Succeeded) {
                    $order = $payment->order;
                    $amountReceivedMxn = isset($dataObject['amount_received'])
                        ? number_format(((float) $dataObject['amount_received']) / 100, 2)
                        : '0.00';

                    OrderStatusHistory::create([
                        'order_id' => $order->id,
                        'previous_status' => $order->status->value,
                        'new_status' => $order->status->value,
                        'comment' => "Depósito parcial recibido vía SPEI por \${$amountReceivedMxn} MXN. Esperando el saldo restante para confirmar el pedido.",
                        'is_visible_to_customer' => true,
                    ]);
                }

                $event->update([
                    'processing_status' => 'processed',
                    'processed_at' => now(),
                ]);
            });
        } elseif ($eventType === 'payment_intent.canceled' && $intentId) {
            DB::transaction(function () use ($intentId, $event) {
                $payment = Payment::where('gateway_payment_intent_id', $intentId)->lockForUpdate()->first();

                if ($payment && $payment->status !== PaymentStatusEnum::Succeeded) {
                    $order = $payment->order()->lockForUpdate()->firstOrFail();
                    $previousStatus = $order->status->value;

                    $payment->update([
                        'status' => PaymentStatusEnum::Cancelled,
                    ]);

                    if ($order->status !== OrderStatusEnum::Cancelled) {
                        app(ReleaseReservedStockAction::class)->execute(
                            $order,
                            'Intento de pago cancelado o expirado vía webhook de Stripe.'
                        );

                        $order->update([
                            'status' => OrderStatusEnum::Cancelled,
                            'cancelled_at' => now(),
                        ]);

                        OrderStatusHistory::create([
                            'order_id' => $order->id,
                            'previous_status' => $previousStatus,
                            'new_status' => OrderStatusEnum::Cancelled->value,
                            'comment' => 'Referencia de pago cancelada o expirada; inventario reservado liberado.',
                            'is_visible_to_customer' => true,
                        ]);
                    }
                }

                $event->update([
                    'processing_status' => 'processed',
                    'processed_at' => now(),
                ]);
            });
        } elseif ($eventType === 'payment_intent.payment_failed' && $intentId) {
            DB::transaction(function () use ($intentId, $event, $dataObject) {
                $payment = Payment::where('gateway_payment_intent_id', $intentId)->lockForUpdate()->first();

                if ($payment && $payment->status !== PaymentStatusEnum::Succeeded) {
                    $lastError = $dataObject['last_payment_error'] ?? [];
                    $payment->update([
                        'status' => PaymentStatusEnum::Failed,
                        'failure_code' => $lastError['code'] ?? 'payment_failed',
                        'failure_message' => $lastError['message'] ?? 'El cargo con tarjeta no fue autorizado.',
                    ]);
                }

                $event->update([
                    'processing_status' => 'processed',
                    'processed_at' => now(),
                ]);
            });
        } else {
            $event->update([
                'processing_status' => 'ignored',
                'processed_at' => now(),
            ]);
        }
    }
}
