<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Storefront;

use App\Enums\OrderStatusEnum;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Order\OrderResource;
use App\Models\Attachment;
use App\Models\Order;
use App\Models\Shipment;
use App\Services\Storage\AttachmentService;
use App\Support\Uploads\AttachmentRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrderTrackingController extends Controller
{
    public function show(string $publicTrackingToken): JsonResponse
    {
        $order = Order::with([
            'items.assignedBatch',
            'payments',
            'shipments.trackingEvents',
            'statusHistories',
            'attachments' => fn ($q) => $q->where('collection', 'payment_receipt')->orderByDesc('id'),
        ])
            ->where('public_tracking_token', $publicTrackingToken)
            ->firstOrFail();

        return response()->json([
            'order' => new OrderResource($order),
            'shipments' => $order->shipments
                ->sortByDesc('id')
                ->map(fn (Shipment $s): array => [
                    'id' => $s->id,
                    'provider_type' => $s->provider_type->value,
                    'carrier_name' => $s->carrier_name,
                    'service_level_name' => $s->service_level_name,
                    'tracking_number' => $s->tracking_number,
                    'tracking_url' => $s->tracking_url,
                    'status' => $s->status->value,
                    'status_label' => $s->status->label(),
                    'packages_count' => (int) ($s->packages_count ?? 1),
                    'estimated_delivery_date' => $s->estimated_delivery_date?->toDateString(),
                    'shipped_at' => $s->shipped_at?->toIso8601String(),
                    'delivered_at' => $s->delivered_at?->toIso8601String(),
                ])
                ->values(),
            'status_timeline' => $order->statusHistories()->where('is_visible_to_customer', true)->get(),
            'payment_receipts' => $order->attachments
                ->where('collection', 'payment_receipt')
                ->map(fn (Attachment $a): array => [
                    'id' => $a->id,
                    'original_filename' => $a->original_filename,
                    'created_at' => $a->created_at?->toIso8601String(),
                ])
                ->values(),
        ]);
    }

    /**
     * Permite adjuntar un comprobante de pago (ej. captura de transferencia SPEI manual)
     * a un pedido usando su token público de seguimiento, sin requerir cuenta ni sesión.
     * Solo se permite mientras el pedido siga pendiente de pago y hasta un máximo definido.
     */
    public function uploadPaymentReceipt(
        Request $request,
        string $publicTrackingToken,
        AttachmentService $attachments
    ): JsonResponse {
        $order = Order::where('public_tracking_token', $publicTrackingToken)->firstOrFail();

        if ($order->status !== OrderStatusEnum::PendingPayment) {
            return response()->json([
                'message' => 'Solo puedes adjuntar comprobantes cuando el pedido está pendiente de pago.',
            ], 422);
        }

        if ($order->attachmentsIn('payment_receipt')->count() >= AttachmentRules::MAX_ORDER_RECEIPTS) {
            return response()->json([
                'message' => 'Ya alcanzaste el límite máximo de ' . AttachmentRules::MAX_ORDER_RECEIPTS . ' comprobantes para este pedido.',
            ], 422);
        }

        $validated = $request->validate([
            'receipt' => AttachmentRules::receipt(),
        ]);

        $attachment = $attachments->store(
            file: $validated['receipt'],
            attachable: $order,
            collection: 'payment_receipt',
            visibility: 'private',
            uploadedByUserId: $request->user()?->id,
        );

        return response()->json([
            'message' => 'Comprobante de pago recibido. Lo revisaremos a la brevedad.',
            'receipt' => [
                'id' => $attachment->id,
                'original_filename' => $attachment->original_filename,
                'created_at' => $attachment->created_at?->toIso8601String(),
            ],
        ], 201);
    }
}
