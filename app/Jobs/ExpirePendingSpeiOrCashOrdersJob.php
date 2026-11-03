<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Inventory\ReleaseReservedStockAction;
use App\Enums\OrderStatusEnum;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ExpirePendingSpeiOrCashOrdersJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(ReleaseReservedStockAction $releaseStockAction): void
    {
        $expiredOrders = Order::where('status', OrderStatusEnum::PendingPayment)
            ->whereNotNull('stock_reserved_until')
            ->where('stock_reserved_until', '<', now())
            ->get();

        foreach ($expiredOrders as $order) {
            $releaseStockAction->execute($order, 'Vigencia de pago por transferencia SPEI o voucher expirada.');

            $order->update([
                'status' => OrderStatusEnum::Cancelled,
                'cancelled_at' => now(),
            ]);

            OrderStatusHistory::create([
                'order_id' => $order->id,
                'previous_status' => OrderStatusEnum::PendingPayment->value,
                'new_status' => OrderStatusEnum::Cancelled->value,
                'comment' => 'Pedido cancelado automáticamente por falta de pago dentro de la ventana de tiempo estipulada.',
                'is_visible_to_customer' => true,
            ]);
        }
    }
}

