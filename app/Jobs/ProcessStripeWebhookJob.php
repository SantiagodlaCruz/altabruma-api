<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Inventory\CommitOrderStockAction;
use App\Enums\OrderStatusEnum;
use App\Enums\PaymentStatusEnum;
use App\Events\OrderPaid;
use App\Models\OrderStatusHistory;
use App\Models\Payment;
use App\Models\WebhookEvent;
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

    public function handle(CommitOrderStockAction $commitOrderStockAction): void
    {
        $event = WebhookEvent::find($this->webhookEventId);
        if (! $event || $event->processing_status === 'processed') {
            return;
        }

        $payload = $event->payload;
        $eventType = $event->event_type;
        $dataObject = $payload['data']['object'] ?? $payload;

        $intentId = $dataObject['id'] ?? null;

        if (in_array($eventType, ['payment_intent.succeeded', 'charge.succeeded'], true) && $intentId) {
            DB::transaction(function () use ($intentId, $event, $dataObject, $commitOrderStockAction) {
                $payment = Payment::where('gateway_payment_intent_id', $intentId)->lockForUpdate()->first();

                if ($payment && $payment->status !== PaymentStatusEnum::Succeeded) {
                    $order = $payment->order;

                    $payment->update([
                        'status' => PaymentStatusEnum::Succeeded,
                        'paid_at' => now(),
                        'gateway_charge_id' => $dataObject['latest_charge'] ?? ($dataObject['charge'] ?? null),
                    ]);

                    $previousStatus = $order->status->value;
                    $order->update([
                        'status' => OrderStatusEnum::PaymentConfirmed,
                        'paid_at' => now(),
                    ]);

                    // Deducción definitiva de inventario físico y asignación de lote FEFO
                    $commitOrderStockAction->execute($order);

                    // Registrar bitácora de estado
                    OrderStatusHistory::create([
                        'order_id' => $order->id,
                        'previous_status' => $previousStatus,
                        'new_status' => OrderStatusEnum::PaymentConfirmed->value,
                        'comment' => 'Pago confirmado exitosamente vía Webhook de Stripe México.',
                        'is_visible_to_customer' => true,
                    ]);

                    // Disparar evento de orden pagada
                    event(new OrderPaid($order, $payment));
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

