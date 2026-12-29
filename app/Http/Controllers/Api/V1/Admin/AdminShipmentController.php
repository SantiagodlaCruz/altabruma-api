<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\OrderStatusEnum;
use App\Enums\ShipmentStatusEnum;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Shipment;
use App\Services\Storage\AttachmentService;
use App\Support\Uploads\AttachmentRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AdminShipmentController extends Controller
{
    private const ISSUE_SHIPMENT_STATUSES = [
        ShipmentStatusEnum::DeliveryAttemptFailed->value,
        ShipmentStatusEnum::Exception->value,
        ShipmentStatusEnum::ReturnedToSender->value,
    ];

    private const TO_DISPATCH_ORDER_STATUSES = [
        OrderStatusEnum::PaymentConfirmed->value,
        OrderStatusEnum::InRoastingGrind->value,
        OrderStatusEnum::ReadyForPickup->value,
    ];

    public function index(Request $request): JsonResponse
    {
        $stage = (string) $request->string('stage', 'to_dispatch');

        $query = Order::query()
            ->with([
                'user',
                'items.assignedBatch',
                'shipments' => fn ($q) => $q
                    ->with(['attachments' => fn ($aq) => $aq->where('collection', 'shipment_label')])
                    ->orderByDesc('id'),
            ]);

        match ($stage) {
            'in_transit' => $query
                ->where('status', OrderStatusEnum::Shipped->value)
                ->orderByDesc('updated_at')
                ->orderByDesc('id'),
            'issues' => $query
                ->whereNotIn('status', [OrderStatusEnum::Cancelled->value, OrderStatusEnum::Refunded->value])
                ->whereHas('shipments', fn ($sq) => $sq->whereIn('status', self::ISSUE_SHIPMENT_STATUSES))
                ->orderByDesc('updated_at'),
            'delivered' => $query
                ->where('status', OrderStatusEnum::Delivered->value)
                ->orderByDesc('updated_at')
                ->orderByDesc('id'),
            'all' => $query
                ->whereIn('status', [
                    OrderStatusEnum::PaymentConfirmed->value,
                    OrderStatusEnum::InRoastingGrind->value,
                    OrderStatusEnum::ReadyForPickup->value,
                    OrderStatusEnum::Shipped->value,
                    OrderStatusEnum::Delivered->value,
                ])
                ->orderByDesc('id'),
            default => $query
                ->whereIn('status', self::TO_DISPATCH_ORDER_STATUSES)
                ->orderBy('paid_at')
                ->orderBy('id'),
        };

        if ($request->filled('prep_status')) {
            $prepStatus = OrderStatusEnum::tryFrom((string) $request->string('prep_status'));
            if ($prepStatus && in_array($prepStatus->value, self::TO_DISPATCH_ORDER_STATUSES, true)) {
                $query->where('status', $prepStatus->value);
            }
        }

        if ($request->filled('carrier')) {
            $carrier = trim((string) $request->string('carrier'));
            if ($carrier === 'local_own_delivery') {
                $query->whereHas('shipments', fn ($sq) => $sq->where('provider_type', 'local_own_delivery'));
            } elseif ($carrier !== '') {
                $query->whereHas('shipments', function ($sq) use ($carrier): void {
                    $sq->where('carrier_code', $carrier)
                        ->orWhere('carrier_name', 'like', "%{$carrier}%");
                });
            }
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->string('search'));
            $query->where(function ($q) use ($search): void {
                $q->where('order_number', 'like', "%{$search}%")
                    ->orWhere('guest_name', 'like', "%{$search}%")
                    ->orWhere('guest_email', 'like', "%{$search}%")
                    ->orWhere('guest_phone', 'like', "%{$search}%")
                    ->orWhere('shipping_address_snapshot', 'like', "%{$search}%")
                    ->orWhereHas('user', function ($uq) use ($search): void {
                        $uq->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    })
                    ->orWhereHas('shipments', function ($sq) use ($search): void {
                        $sq->where('tracking_number', 'like', "%{$search}%")
                            ->orWhere('carrier_name', 'like', "%{$search}%");
                    });
            });
        }

        $perPage = min(max((int) $request->integer('per_page', 20), 1), 50);
        $paginated = $query->paginate($perPage);

        $queue = collect($paginated->items())
            ->map(fn (Order $order): array => $this->formatQueueItem($order))
            ->values();

        $startOfMonth = now()->startOfMonth();

        return response()->json([
            'queue' => $queue,
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
            ],
            'summary' => [
                'to_dispatch_count' => Order::whereIn('status', self::TO_DISPATCH_ORDER_STATUSES)->count(),
                'payment_confirmed_count' => Order::where('status', OrderStatusEnum::PaymentConfirmed->value)->count(),
                'in_prep_count' => Order::whereIn('status', [
                    OrderStatusEnum::InRoastingGrind->value,
                    OrderStatusEnum::ReadyForPickup->value,
                ])->count(),
                'in_transit_count' => Order::where('status', OrderStatusEnum::Shipped->value)->count(),
                'issues_count' => Order::whereNotIn('status', [
                    OrderStatusEnum::Cancelled->value,
                    OrderStatusEnum::Refunded->value,
                ])->whereHas('shipments', fn ($sq) => $sq->whereIn('status', self::ISSUE_SHIPMENT_STATUSES))->count(),
                'delivered_this_month_count' => Order::where('status', OrderStatusEnum::Delivered->value)
                    ->where('updated_at', '>=', $startOfMonth)
                    ->count(),
                'delivered_total_count' => Order::where('status', OrderStatusEnum::Delivered->value)->count(),
                'shipping_cost_month_mxn' => (float) Shipment::where('created_at', '>=', $startOfMonth)
                    ->sum('actual_label_cost_mxn'),
            ],
        ]);
    }

    public function update(Request $request, Shipment $shipment): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['sometimes', Rule::in(ShipmentStatusEnum::values())],
            'carrier_name' => ['sometimes', 'required', 'string', 'max:80'],
            'tracking_number' => ['sometimes', 'required', 'string', 'max:120'],
            'tracking_url' => ['nullable', 'url', 'max:500'],
            'actual_label_cost_mxn' => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'packages_count' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'estimated_delivery_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
            'sync_order_status' => ['sometimes', 'boolean'],
        ], [
            'status.in' => 'El estado de envío seleccionado no es válido.',
            'carrier_name.required' => 'Ingresa el nombre de la paquetería o mensajería.',
            'tracking_number.required' => 'Ingresa el número de guía.',
            'tracking_url.url' => 'El enlace de rastreo debe ser una URL válida (https://...).',
        ]);

        $syncOrderStatus = (bool) ($validated['sync_order_status'] ?? true);
        $adminUser = $request->user();

        DB::transaction(function () use ($shipment, $validated, $syncOrderStatus, $adminUser): void {
            /** @var Shipment $locked */
            $locked = Shipment::with('order')->whereKey($shipment->id)->lockForUpdate()->firstOrFail();

            if (array_key_exists('carrier_name', $validated)) {
                $carrierName = trim((string) $validated['carrier_name']);
                $locked->carrier_name = $carrierName;
                $locked->carrier_code = Str::slug($carrierName, '_') ?: 'manual';
            }

            if (array_key_exists('tracking_number', $validated)) {
                $locked->tracking_number = trim((string) $validated['tracking_number']);
            }

            if (array_key_exists('tracking_url', $validated)) {
                $locked->tracking_url = ! empty($validated['tracking_url'])
                    ? trim((string) $validated['tracking_url'])
                    : null;
            }

            if (array_key_exists('actual_label_cost_mxn', $validated)) {
                $locked->actual_label_cost_mxn = $validated['actual_label_cost_mxn'] !== null && $validated['actual_label_cost_mxn'] !== ''
                    ? round((float) $validated['actual_label_cost_mxn'], 2)
                    : null;
            }

            if (array_key_exists('packages_count', $validated)) {
                $locked->packages_count = (int) $validated['packages_count'];
            }

            if (array_key_exists('estimated_delivery_date', $validated)) {
                $locked->estimated_delivery_date = $validated['estimated_delivery_date'] ?: null;
            }

            if (array_key_exists('notes', $validated)) {
                $locked->notes = $validated['notes'] !== null
                    ? trim((string) $validated['notes'])
                    : null;
            }

            if (array_key_exists('status', $validated)) {
                $newStatus = ShipmentStatusEnum::from((string) $validated['status']);
                $locked->status = $newStatus;

                if ($newStatus === ShipmentStatusEnum::Delivered) {
                    $locked->delivered_at = $locked->delivered_at ?? now();

                    $order = $locked->order;
                    if ($syncOrderStatus && $order && ! in_array($order->status, [
                        OrderStatusEnum::Delivered,
                        OrderStatusEnum::Cancelled,
                        OrderStatusEnum::Refunded,
                    ], true)) {
                        $previousOrderStatus = $order->status->value;
                        $order->update(['status' => OrderStatusEnum::Delivered]);

                        OrderStatusHistory::create([
                            'order_id' => $order->id,
                            'previous_status' => $previousOrderStatus,
                            'new_status' => OrderStatusEnum::Delivered->value,
                            'comment' => "Pedido entregado ({$locked->carrier_name} · Guía: {$locked->tracking_number}).",
                            'is_visible_to_customer' => true,
                            'changed_by_user_id' => $adminUser?->id,
                        ]);
                    }
                }
            }

            $locked->save();
        });

        $fresh = $shipment->fresh([
            'attachments' => fn ($aq) => $aq->where('collection', 'shipment_label'),
        ]);

        return response()->json([
            'message' => 'Envío actualizado correctamente.',
            'shipment' => AdminOrderController::formatShipment($fresh),
        ]);
    }

    public function uploadLabel(
        Request $request,
        Shipment $shipment,
        AttachmentService $attachments
    ): JsonResponse {
        $validated = $request->validate([
            'label' => AttachmentRules::receipt(),
        ]);

        $attachment = $attachments->store(
            file: $validated['label'],
            attachable: $shipment,
            collection: 'shipment_label',
            replace: true,
            visibility: 'private',
            uploadedByUserId: $request->user()?->id,
        );

        return response()->json([
            'message' => 'Etiqueta de guía guardada.',
            'label_attachment' => [
                'id' => $attachment->id,
                'url' => $attachment->url(),
                'original_filename' => $attachment->original_filename,
                'mime_type' => $attachment->mime_type,
                'created_at' => $attachment->created_at?->toIso8601String(),
            ],
        ], 201);
    }

    public function deleteLabel(Shipment $shipment, AttachmentService $attachments): JsonResponse
    {
        $labels = $shipment->attachmentsIn('shipment_label')->get();
        foreach ($labels as $label) {
            $attachments->delete($label);
        }

        return response()->json([
            'message' => 'Etiqueta de guía eliminada.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatQueueItem(Order $order): array
    {
        $weightGrams = AdminOrderController::resolveOrderWeightGrams($order);
        $formattedShipments = $order->shipments
            ->sortByDesc('id')
            ->map(fn (Shipment $s): array => AdminOrderController::formatShipment($s))
            ->values();

        return [
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'public_tracking_token' => $order->public_tracking_token,
            'status' => $order->status->value,
            'status_label' => $order->status->label(),
            'is_guest_order' => (bool) $order->is_guest_order,
            'paid_at' => $order->paid_at?->toIso8601String(),
            'created_at' => $order->created_at?->toIso8601String(),
            'customer' => [
                'name' => $order->is_guest_order ? $order->guest_name : $order->user?->name,
                'email' => $order->is_guest_order ? $order->guest_email : $order->user?->email,
                'phone' => $order->is_guest_order ? $order->guest_phone : $order->user?->phone,
            ],
            'shipping_address' => $order->shipping_address_snapshot ?? [],
            'customer_notes' => $order->customer_notes,
            'internal_admin_notes' => $order->internal_admin_notes,
            'packing' => [
                'items_count' => (int) $order->items->sum('quantity'),
                'total_weight_grams' => $weightGrams,
                'total_weight_kg' => round($weightGrams / 1000, 3),
                'shipping_charged_mxn' => (float) $order->shipping_total_mxn,
                'grand_total_mxn' => (float) $order->grand_total_mxn,
                'items' => $order->items->map(fn (OrderItem $item): array => [
                    'id' => $item->id,
                    'sku' => $item->sku_snapshot,
                    'product_name' => $item->product_name_snapshot,
                    'variant_label' => $item->variant_label_snapshot,
                    'grind_type' => $item->grind_type_snapshot,
                    'weight_grams' => $item->weight_grams_snapshot ? (float) $item->weight_grams_snapshot : null,
                    'quantity' => (int) $item->quantity,
                    'is_subscription' => (bool) $item->is_subscription,
                    'batch_code' => $item->assignedBatch?->batch_code,
                ])->values(),
            ],
            'latest_shipment' => $formattedShipments->first(),
            'shipments' => $formattedShipments,
        ];
    }
}
