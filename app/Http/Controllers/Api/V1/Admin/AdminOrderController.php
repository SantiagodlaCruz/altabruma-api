<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Inventory\CommitOrderStockAction;
use App\Actions\Inventory\ReleaseReservedStockAction;
use App\Actions\Orders\ConfirmOrderPaymentAction;
use App\Enums\OrderStatusEnum;
use App\Enums\PaymentMethodTypeEnum;
use App\Enums\PaymentStatusEnum;
use App\Enums\ShipmentProviderTypeEnum;
use App\Enums\ShipmentStatusEnum;
use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\BusinessExpense;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Payment;
use App\Models\Shipment;
use App\Services\Payments\StripeFeeCalculator;
use App\Services\Storage\AttachmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AdminOrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Order::query()
            ->with(['user', 'items', 'payments', 'shipments', 'subscription'])
            ->latest('id');

        if ($request->filled('status')) {
            $status = OrderStatusEnum::tryFrom((string) $request->string('status'));
            if ($status) {
                $query->where('status', $status->value);
            }
        }

        if ($request->filled('payment_method_type')) {
            $methodType = PaymentMethodTypeEnum::tryFrom((string) $request->string('payment_method_type'));
            if ($methodType) {
                $query->whereHas('payments', fn ($q) => $q->where('payment_method_type', $methodType->value));
            }
        }

        if ($request->filled('order_type')) {
            $query->where('order_type', (string) $request->string('order_type'));
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->string('search'));
            $query->where(function ($q) use ($search): void {
                $q->where('order_number', 'like', "%{$search}%")
                    ->orWhere('guest_name', 'like', "%{$search}%")
                    ->orWhere('guest_email', 'like', "%{$search}%")
                    ->orWhereHas('user', function ($uq) use ($search): void {
                        $uq->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    });
            });
        }

        $perPage = min(max((int) $request->integer('per_page', 15), 1), 50);
        $paginated = $query->paginate($perPage);

        $orders = collect($paginated->items())
            ->map(fn (Order $order): array => $this->formatOrderListItem($order))
            ->values();

        return response()->json([
            'orders' => $orders,
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
            ],
            'summary' => [
                'total_orders' => Order::count(),
                'pending_payment' => Order::where('status', OrderStatusEnum::PendingPayment->value)->count(),
                'in_progress' => Order::whereIn('status', [
                    OrderStatusEnum::PaymentConfirmed->value,
                    OrderStatusEnum::InRoastingGrind->value,
                    OrderStatusEnum::ReadyForPickup->value,
                ])->count(),
                'shipped' => Order::where('status', OrderStatusEnum::Shipped->value)->count(),
                'delivered' => Order::where('status', OrderStatusEnum::Delivered->value)->count(),
                'cancelled' => Order::whereIn('status', [
                    OrderStatusEnum::Cancelled->value,
                    OrderStatusEnum::Refunded->value,
                ])->count(),
                'gross_revenue_paid_mxn' => (float) Order::whereNotNull('paid_at')
                    ->whereNotIn('status', [OrderStatusEnum::Cancelled->value, OrderStatusEnum::Refunded->value])
                    ->sum('grand_total_mxn'),
            ],
        ]);
    }

    public function show(Order $order): JsonResponse
    {
        $this->loadOrderDetailRelations($order);

        return response()->json([
            'order' => $this->formatOrderDetail($order),
        ]);
    }

    public function destroyPaymentReceipt(Order $order, Attachment $attachment, AttachmentService $attachments): JsonResponse
    {
        abort_if(
            $attachment->attachable_type !== Order::class || $attachment->attachable_id !== $order->id,
            404
        );

        $attachments->delete($attachment);

        return response()->json([
            'message' => 'Comprobante eliminado.',
        ]);
    }

    public function updateStatus(
        Request $request,
        Order $order,
        ConfirmOrderPaymentAction $confirmPaymentAction,
        ReleaseReservedStockAction $releaseStockAction,
        CommitOrderStockAction $commitStockAction,
    ): JsonResponse {
        $validated = $request->validate([
            'status' => ['required', Rule::in(OrderStatusEnum::values())],
            'comment' => ['nullable', 'string', 'max:500'],
            'is_visible_to_customer' => ['sometimes', 'boolean'],
            'internal_admin_notes' => ['nullable', 'string', 'max:2000'],
        ], [
            'status.required' => 'Selecciona un estado válido para el pedido.',
            'status.in' => 'El estado seleccionado no es válido.',
        ]);

        $newStatus = OrderStatusEnum::from((string) $validated['status']);
        $isVisible = (bool) ($validated['is_visible_to_customer'] ?? true);
        $comment = ! empty($validated['comment']) ? trim((string) $validated['comment']) : null;
        $adminUser = $request->user();

        DB::transaction(function () use (
            $order,
            $newStatus,
            $comment,
            $isVisible,
            $validated,
            $adminUser,
            $confirmPaymentAction,
            $releaseStockAction,
            $commitStockAction,
        ): void {
            /** @var Order $lockedOrder */
            $lockedOrder = Order::with(['items', 'payments'])->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $previousStatus = $lockedOrder->status;

            if (array_key_exists('internal_admin_notes', $validated)) {
                $lockedOrder->internal_admin_notes = $validated['internal_admin_notes'] !== null
                    ? trim((string) $validated['internal_admin_notes'])
                    : null;
            }

            if ($previousStatus === OrderStatusEnum::PendingPayment && $newStatus === OrderStatusEnum::PaymentConfirmed) {
                if ($lockedOrder->internal_admin_notes !== $order->internal_admin_notes) {
                    $lockedOrder->save();
                }

                /** @var Payment|null $pendingPayment */
                $pendingPayment = $lockedOrder->payments()
                    ->where('status', '!=', PaymentStatusEnum::Succeeded->value)
                    ->latest('id')
                    ->first();

                if ($pendingPayment) {
                    $isManualOutsideGateway = $pendingPayment->payment_method_type === PaymentMethodTypeEnum::SpeiTransfer
                        && (($pendingPayment->raw_gateway_response['mode'] ?? 'sandbox') !== 'stripe');

                    $confirmPaymentAction->execute(
                        payment: $pendingPayment,
                        gatewayChargeId: $pendingPayment->gateway_charge_id ?? ('adm_' . Str::lower(Str::random(12))),
                        comment: $comment ?? 'Pago confirmado manualmente por administración.',
                        isManualOutsideGateway: $isManualOutsideGateway,
                    );

                    $latestHistory = OrderStatusHistory::where('order_id', $lockedOrder->id)->latest('id')->first();
                    if ($latestHistory && $adminUser) {
                        $latestHistory->update([
                            'is_visible_to_customer' => $isVisible,
                            'changed_by_user_id' => $adminUser->id,
                        ]);
                    }

                    return;
                }

                $lockedOrder->update([
                    'status' => OrderStatusEnum::PaymentConfirmed,
                    'paid_at' => $lockedOrder->paid_at ?? now(),
                ]);
                $commitStockAction->execute($lockedOrder);

                OrderStatusHistory::create([
                    'order_id' => $lockedOrder->id,
                    'previous_status' => $previousStatus->value,
                    'new_status' => $newStatus->value,
                    'comment' => $comment ?? 'Pago confirmado manualmente por administración.',
                    'is_visible_to_customer' => $isVisible,
                    'changed_by_user_id' => $adminUser?->id,
                ]);

                return;
            }

            if ($newStatus === OrderStatusEnum::Cancelled && $previousStatus === OrderStatusEnum::PendingPayment) {
                $releaseStockAction->execute(
                    $lockedOrder,
                    $comment ?? 'Pedido cancelado manualmente por administración.'
                );

                $lockedOrder->payments()
                    ->whereIn('status', [
                        PaymentStatusEnum::Pending->value,
                        PaymentStatusEnum::RequiresCustomerAction->value,
                        PaymentStatusEnum::Processing->value,
                    ])
                    ->update(['status' => PaymentStatusEnum::Cancelled->value]);

                $lockedOrder->update([
                    'status' => OrderStatusEnum::Cancelled,
                    'cancelled_at' => now(),
                ]);

                OrderStatusHistory::create([
                    'order_id' => $lockedOrder->id,
                    'previous_status' => $previousStatus->value,
                    'new_status' => $newStatus->value,
                    'comment' => $comment ?? 'Pedido cancelado por administración.',
                    'is_visible_to_customer' => $isVisible,
                    'changed_by_user_id' => $adminUser?->id,
                ]);

                return;
            }

            $postPaymentStatuses = [
                OrderStatusEnum::PaymentConfirmed,
                OrderStatusEnum::InRoastingGrind,
                OrderStatusEnum::ReadyForPickup,
                OrderStatusEnum::Shipped,
                OrderStatusEnum::Delivered,
            ];

            $updates = [
                'status' => $newStatus,
            ];

            if ($newStatus === OrderStatusEnum::Cancelled && ! $lockedOrder->cancelled_at) {
                $updates['cancelled_at'] = now();
            }

            if (in_array($newStatus, $postPaymentStatuses, true) && ! $lockedOrder->paid_at) {
                $updates['paid_at'] = now();
            }

            $lockedOrder->update($updates);

            $prepStageOrder = [
                OrderStatusEnum::PaymentConfirmed->value => 1,
                OrderStatusEnum::InRoastingGrind->value => 2,
                OrderStatusEnum::ReadyForPickup->value => 3,
            ];

            // Si se revierte internamente una etapa de preparación (p. ej. "Listo Local" -> "Pago Confirmado"),
            // ocultar del seguimiento público los eventos posteriores que quedaron revertidos.
            if (
                ! $isVisible
                && isset($prepStageOrder[$previousStatus->value], $prepStageOrder[$newStatus->value])
                && $prepStageOrder[$newStatus->value] < $prepStageOrder[$previousStatus->value]
            ) {
                $stagesToHide = array_keys(array_filter(
                    $prepStageOrder,
                    fn (int $rank): bool => $rank > $prepStageOrder[$newStatus->value]
                ));

                OrderStatusHistory::where('order_id', $lockedOrder->id)
                    ->whereIn('new_status', $stagesToHide)
                    ->where('is_visible_to_customer', true)
                    ->update(['is_visible_to_customer' => false]);
            }

            OrderStatusHistory::create([
                'order_id' => $lockedOrder->id,
                'previous_status' => $previousStatus->value,
                'new_status' => $newStatus->value,
                'comment' => $comment ?? ("Estado actualizado a: {$newStatus->label()}."),
                'is_visible_to_customer' => $isVisible,
                'changed_by_user_id' => $adminUser?->id,
            ]);
        });

        $fresh = $this->loadOrderDetailRelations($order->fresh());

        return response()->json([
            'message' => 'Estado del pedido actualizado correctamente.',
            'order' => $this->formatOrderDetail($fresh),
        ]);
    }

    public function updateNotes(Request $request, Order $order): JsonResponse
    {
        $validated = $request->validate([
            'internal_admin_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $order->update([
            'internal_admin_notes' => isset($validated['internal_admin_notes'])
                ? trim((string) $validated['internal_admin_notes'])
                : null,
        ]);

        return response()->json([
            'message' => 'Notas internas actualizadas.',
            'internal_admin_notes' => $order->internal_admin_notes,
        ]);
    }

    public function registerManualShipment(Request $request, Order $order): JsonResponse
    {
        $validated = $request->validate([
            'provider_type' => [
                'required',
                Rule::in([
                    ShipmentProviderTypeEnum::ManualExternalPlatform->value,
                    ShipmentProviderTypeEnum::LocalOwnDelivery->value,
                ]),
            ],
            'carrier_name' => ['required', 'string', 'max:80'],
            'tracking_number' => ['required', 'string', 'max:120'],
            'tracking_url' => ['nullable', 'url', 'max:500'],
            'notes' => ['nullable', 'string', 'max:500'],
            'mark_as_shipped' => ['sometimes', 'boolean'],
            'actual_label_cost_mxn' => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'packages_count' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'estimated_delivery_date' => ['nullable', 'date'],
            'record_expense' => ['sometimes', 'boolean'],
            'expense_payment_method' => ['sometimes', Rule::in(['cash', 'transfer', 'card'])],
        ], [
            'provider_type.required' => 'Selecciona el tipo de envío.',
            'carrier_name.required' => 'Ingresa el nombre de la paquetería o mensajería.',
            'tracking_number.required' => 'Ingresa el número de guía o referencia de rastreo.',
            'tracking_url.url' => 'El enlace de rastreo debe ser una URL válida (https://...).',
            'actual_label_cost_mxn.numeric' => 'El costo de la guía debe ser un número válido.',
            'packages_count.integer' => 'El número de paquetes debe ser un entero.',
        ]);

        $markAsShipped = (bool) ($validated['mark_as_shipped'] ?? true);
        $adminUser = $request->user();

        $shipment = DB::transaction(function () use ($order, $validated, $markAsShipped, $adminUser): Shipment {
            /** @var Order $lockedOrder */
            $lockedOrder = Order::with('items')->whereKey($order->id)->lockForUpdate()->firstOrFail();

            $weightGrams = self::resolveOrderWeightGrams($lockedOrder);
            $actualLabelCost = isset($validated['actual_label_cost_mxn']) && $validated['actual_label_cost_mxn'] !== null && $validated['actual_label_cost_mxn'] !== ''
                ? round((float) $validated['actual_label_cost_mxn'], 2)
                : null;

            $createdShipment = Shipment::create([
                'order_id' => $lockedOrder->id,
                'provider_type' => $validated['provider_type'],
                'carrier_code' => Str::slug((string) $validated['carrier_name'], '_') ?: 'manual',
                'carrier_name' => trim((string) $validated['carrier_name']),
                'service_level_name' => $validated['provider_type'] === ShipmentProviderTypeEnum::LocalOwnDelivery->value
                    ? 'Entrega Local'
                    : 'Paquetería Externa',
                'tracking_number' => trim((string) $validated['tracking_number']),
                'tracking_url' => ! empty($validated['tracking_url']) ? trim((string) $validated['tracking_url']) : null,
                'actual_label_cost_mxn' => $actualLabelCost,
                'packages_count' => (int) ($validated['packages_count'] ?? 1),
                'total_weight_kg' => round($weightGrams / 1000, 3),
                'dimensions_snapshot' => [
                    'length_cm' => 25,
                    'width_cm' => 20,
                    'height_cm' => 15,
                ],
                'status' => ShipmentStatusEnum::InTransit,
                'estimated_delivery_date' => $validated['estimated_delivery_date'] ?? null,
                'shipped_at' => now(),
                'created_by_user_id' => $adminUser?->id,
                'notes' => ! empty($validated['notes']) ? trim((string) $validated['notes']) : null,
            ]);

            if (! empty($validated['record_expense']) && $actualLabelCost !== null && $actualLabelCost > 0) {
                BusinessExpense::create([
                    'spent_at' => now()->toDateString(),
                    'entry_type' => 'expense',
                    'category' => 'envios',
                    'responsible_label' => $adminUser?->name ?? 'Administración',
                    'responsible_user_id' => $adminUser?->id,
                    'description' => "Guía {$createdShipment->carrier_name} ({$createdShipment->tracking_number}) · {$lockedOrder->order_number}",
                    'amount_mxn' => $actualLabelCost,
                    'payment_method' => $validated['expense_payment_method'] ?? 'transfer',
                    'notes' => $createdShipment->notes,
                    'created_by_user_id' => $adminUser?->id,
                ]);
            }

            if ($markAsShipped && ! in_array($lockedOrder->status, [
                OrderStatusEnum::Delivered,
                OrderStatusEnum::Cancelled,
                OrderStatusEnum::Refunded,
            ], true)) {
                $previousStatus = $lockedOrder->status->value;
                $lockedOrder->update([
                    'status' => OrderStatusEnum::Shipped,
                    'paid_at' => $lockedOrder->paid_at ?? now(),
                ]);

                OrderStatusHistory::create([
                    'order_id' => $lockedOrder->id,
                    'previous_status' => $previousStatus,
                    'new_status' => OrderStatusEnum::Shipped->value,
                    'comment' => "Pedido enviado vía {$createdShipment->carrier_name} (Guía: {$createdShipment->tracking_number}).",
                    'is_visible_to_customer' => true,
                    'changed_by_user_id' => $adminUser?->id,
                ]);
            }

            return $createdShipment;
        });

        $freshOrder = $this->loadOrderDetailRelations($order->fresh());

        return response()->json([
            'message' => 'Guía de envío registrada correctamente.',
            'shipment' => self::formatShipment($shipment),
            'order' => $this->formatOrderDetail($freshOrder),
        ], 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatOrderListItem(Order $order): array
    {
        /** @var Payment|null $latestPayment */
        $latestPayment = $order->payments->sortByDesc('id')->first();
        /** @var Shipment|null $latestShipment */
        $latestShipment = $order->shipments->sortByDesc('id')->first();

        return [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'public_tracking_token' => $order->public_tracking_token,
            'status' => $order->status->value,
            'status_label' => $order->status->label(),
            'order_type' => $order->order_type->value,
            'is_guest_order' => (bool) $order->is_guest_order,
            'subscription_id' => $order->subscription_id,
            'has_subscription_items' => $order->items->contains(fn (OrderItem $item): bool => (bool) $item->is_subscription),
            'customer' => [
                'name' => $order->is_guest_order ? $order->guest_name : $order->user?->name,
                'email' => $order->is_guest_order ? $order->guest_email : $order->user?->email,
                'phone' => $order->is_guest_order ? $order->guest_phone : $order->user?->phone,
            ],
            'payment_summary' => $latestPayment ? [
                'gateway' => $latestPayment->gateway->value,
                'method_type' => $latestPayment->payment_method_type->value,
                'status' => $latestPayment->status->value,
                'paid_at' => $latestPayment->paid_at?->toIso8601String(),
            ] : null,
            'latest_shipment' => $latestShipment ? [
                'carrier_name' => $latestShipment->carrier_name,
                'tracking_number' => $latestShipment->tracking_number,
                'status' => $latestShipment->status->value,
            ] : null,
            'items_count' => (int) $order->items->sum('quantity'),
            'grand_total_mxn' => (float) $order->grand_total_mxn,
            'paid_at' => $order->paid_at?->toIso8601String(),
            'created_at' => $order->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatOrderDetail(Order $order): array
    {
        $productsRevenue = round(
            (float) $order->subtotal_mxn - (float) $order->discount_total_mxn + (float) $order->items_tax_total_mxn,
            2
        );
        $shippingCharged = round((float) $order->shipping_total_mxn + (float) $order->shipping_tax_mxn, 2);

        $succeededPayments = $order->payments->where('status', PaymentStatusEnum::Succeeded);
        if ($succeededPayments->isNotEmpty()) {
            $feeBase = round((float) $succeededPayments->sum('gateway_fee_mxn'), 2);
            $feeVat = round((float) $succeededPayments->sum('gateway_fee_vat_mxn'), 2);
            $isFeeEstimated = false;
        } else {
            /** @var Payment|null $latestPayment */
            $latestPayment = $order->payments->sortByDesc('id')->first();
            if ($latestPayment && $latestPayment->gateway->value === 'stripe') {
                $isManualOutsideGateway = $latestPayment->payment_method_type === PaymentMethodTypeEnum::SpeiTransfer
                    && (($latestPayment->raw_gateway_response['mode'] ?? 'sandbox') !== 'stripe');
                $est = StripeFeeCalculator::estimateForStripeMexico(
                    $latestPayment->payment_method_type,
                    (float) $order->grand_total_mxn,
                    $isManualOutsideGateway
                );
                $feeBase = $est['gateway_fee_mxn'];
                $feeVat = $est['gateway_fee_vat_mxn'];
                $isFeeEstimated = $est['is_estimated'];
            } else {
                $feeBase = 0.0;
                $feeVat = 0.0;
                $isFeeEstimated = false;
            }
        }

        $feeTotal = round($feeBase + $feeVat, 2);
        $hasLabelCost = $order->shipments->contains(fn (Shipment $s): bool => $s->actual_label_cost_mxn !== null);
        $labelCost = $hasLabelCost
            ? round((float) $order->shipments->sum(fn (Shipment $s): float => (float) ($s->actual_label_cost_mxn ?? 0)), 2)
            : null;
        $netAfterAll = round((float) $order->grand_total_mxn - $feeTotal - ($labelCost ?? 0.0), 2);

        return [
            ...$this->formatOrderListItem($order),
            'total_weight_grams' => self::resolveOrderWeightGrams($order),
            'financials' => [
                'subtotal_mxn' => (float) $order->subtotal_mxn,
                'discount_total_mxn' => (float) $order->discount_total_mxn,
                'shipping_total_mxn' => (float) $order->shipping_total_mxn,
                'shipping_tax_mxn' => (float) $order->shipping_tax_mxn,
                'items_tax_total_mxn' => (float) $order->items_tax_total_mxn,
                'grand_total_mxn' => (float) $order->grand_total_mxn,
                'coupon_code' => $order->coupon_code_snapshot,
            ],
            'net_breakdown' => [
                'products_revenue_mxn' => $productsRevenue,
                'shipping_charged_mxn' => $shippingCharged,
                'gateway_fee_base_mxn' => $feeBase,
                'gateway_fee_vat_mxn' => $feeVat,
                'gateway_fee_total_mxn' => $feeTotal,
                'is_fee_estimated' => $isFeeEstimated,
                'shipping_label_cost_mxn' => $labelCost,
                'shipping_balance_mxn' => $labelCost !== null ? round($shippingCharged - $labelCost, 2) : null,
                'net_after_fees_and_shipping_mxn' => $netAfterAll,
            ],
            'shipping_address' => $order->shipping_address_snapshot,
            'payment_receipts' => $order->relationLoaded('attachments')
                ? $order->attachments
                    ->where('collection', 'payment_receipt')
                    ->map(fn (Attachment $a): array => [
                        'id' => $a->id,
                        'url' => $a->url(),
                        'original_filename' => $a->original_filename,
                        'created_at' => $a->created_at?->toIso8601String(),
                    ])
                    ->values()
                : [],
            'customer_notes' => $order->customer_notes,
            'internal_admin_notes' => $order->internal_admin_notes,
            'requires_cfdi_invoice' => (bool) $order->requires_cfdi_invoice,
            'cancelled_at' => $order->cancelled_at?->toIso8601String(),
            'items' => $order->items->map(fn (OrderItem $item): array => [
                'id' => $item->id,
                'sku' => $item->sku_snapshot,
                'product_name' => $item->product_name_snapshot,
                'variant_label' => $item->variant_label_snapshot,
                'grind_type' => $item->grind_type_snapshot,
                'weight_grams' => $item->weight_grams_snapshot ? (float) $item->weight_grams_snapshot : null,
                'is_subscription' => (bool) $item->is_subscription,
                'subscription_interval_days' => $item->subscription_interval_days,
                'quantity' => $item->quantity,
                'unit_price_mxn' => (float) $item->unit_price_mxn,
                'tax_rate' => (float) $item->tax_rate,
                'tax_amount_mxn' => (float) $item->tax_amount_mxn,
                'line_total_mxn' => (float) $item->line_total_mxn,
                'assigned_batch' => $item->assignedBatch ? [
                    'batch_code' => $item->assignedBatch->batch_code,
                    'roasted_at' => $item->assignedBatch->roasted_at?->toIso8601String(),
                    'roast_level' => $item->assignedBatch->roast_level?->label(),
                ] : null,
            ])->values(),
            'payments' => $order->payments->map(fn (Payment $p): array => [
                'id' => $p->id,
                'uuid' => $p->uuid,
                'gateway' => $p->gateway->value,
                'method_type' => $p->payment_method_type->value,
                'payment_intent_id' => $p->gateway_payment_intent_id,
                'status' => $p->status->value,
                'amount_mxn' => (float) $p->amount_mxn,
                'gateway_fee_mxn' => (float) $p->gateway_fee_mxn,
                'gateway_fee_vat_mxn' => (float) $p->gateway_fee_vat_mxn,
                'gateway_fee_total_mxn' => round((float) $p->gateway_fee_mxn + (float) $p->gateway_fee_vat_mxn, 2),
                'net_received_mxn' => $p->net_received_mxn !== null ? (float) $p->net_received_mxn : null,
                'spei_clabe' => $p->spei_clabe_reference,
                'spei_bank' => $p->spei_bank_name,
                'failure_code' => $p->failure_code,
                'failure_message' => $p->failure_message,
                'expires_at' => $p->expires_at?->toIso8601String(),
                'paid_at' => $p->paid_at?->toIso8601String(),
            ])->values(),
            'shipments' => $order->shipments
                ->sortByDesc('id')
                ->map(fn (Shipment $s): array => self::formatShipment($s))
                ->values(),
            'status_histories' => $order->statusHistories
                ->sortByDesc('id')
                ->map(fn (OrderStatusHistory $h): array => [
                    'id' => $h->id,
                    'previous_status' => $h->previous_status,
                    'new_status' => $h->new_status,
                    'new_status_label' => OrderStatusEnum::tryFrom((string) $h->new_status)?->label() ?? $h->new_status,
                    'comment' => $h->comment,
                    'is_visible_to_customer' => (bool) $h->is_visible_to_customer,
                    'changed_by' => $h->changedBy ? [
                        'id' => $h->changedBy->id,
                        'name' => $h->changedBy->name,
                    ] : null,
                    'created_at' => $h->created_at?->toIso8601String(),
                ])
                ->values(),
        ];
    }

    private function loadOrderDetailRelations(Order $order): Order
    {
        return $order->load([
            'user',
            'items.assignedBatch',
            'payments',
            'shipments.trackingEvents',
            'shipments.attachments' => fn ($q) => $q->where('collection', 'shipment_label'),
            'statusHistories.changedBy',
            'subscription',
            'attachments' => fn ($q) => $q->where('collection', 'payment_receipt'),
        ]);
    }

    public static function resolveOrderWeightGrams(Order $order): float
    {
        $orderWeight = (float) $order->total_weight_grams;
        if ($orderWeight > 0) {
            return $orderWeight;
        }

        if (! $order->relationLoaded('items')) {
            return 0.0;
        }

        return (float) $order->items->sum(
            fn (OrderItem $item): float => ((float) ($item->weight_grams_snapshot ?? 0)) * (int) $item->quantity
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function formatShipment(Shipment $shipment): array
    {
        $labelAttachment = null;
        if ($shipment->relationLoaded('attachments')) {
            /** @var Attachment|null $found */
            $found = $shipment->attachments->firstWhere('collection', 'shipment_label');
            if ($found) {
                $labelAttachment = [
                    'id' => $found->id,
                    'url' => $found->url(),
                    'original_filename' => $found->original_filename,
                    'mime_type' => $found->mime_type,
                    'created_at' => $found->created_at?->toIso8601String(),
                ];
            }
        }

        return [
            'id' => $shipment->id,
            'uuid' => $shipment->uuid,
            'provider_type' => $shipment->provider_type->value,
            'provider_label' => $shipment->provider_type->label(),
            'carrier_name' => $shipment->carrier_name,
            'tracking_number' => $shipment->tracking_number,
            'tracking_url' => $shipment->tracking_url,
            'status' => $shipment->status->value,
            'status_label' => $shipment->status->label(),
            'packages_count' => (int) ($shipment->packages_count ?? 1),
            'total_weight_kg' => (float) $shipment->total_weight_kg,
            'actual_label_cost_mxn' => $shipment->actual_label_cost_mxn !== null ? (float) $shipment->actual_label_cost_mxn : null,
            'estimated_delivery_date' => $shipment->estimated_delivery_date?->toDateString(),
            'shipped_at' => $shipment->shipped_at?->toIso8601String(),
            'delivered_at' => $shipment->delivered_at?->toIso8601String(),
            'notes' => $shipment->notes,
            'label_attachment' => $labelAttachment,
        ];
    }
}
