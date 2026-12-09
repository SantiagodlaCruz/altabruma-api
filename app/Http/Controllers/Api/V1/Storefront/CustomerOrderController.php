<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Storefront;

use App\Enums\OrderStatusEnum;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Order\OrderResource;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerOrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $statusParam = trim((string) $request->query('status', ''));
        $statusEnum = $statusParam !== '' ? OrderStatusEnum::tryFrom($statusParam) : null;

        $perPage = max(1, min(50, (int) $request->query('per_page', 10)));

        $query = Order::query()
            ->where('user_id', $user->id)
            ->with(['items.assignedBatch', 'payments', 'user'])
            ->latest('created_at');

        if ($statusEnum !== null) {
            $query->where('status', $statusEnum->value);
        }

        $paginator = $query->paginate($perPage);

        $baseQuery = Order::query()->where('user_id', $user->id);

        $summary = [
            'total_orders' => (clone $baseQuery)->count(),
            'pending_payment' => (clone $baseQuery)->where('status', OrderStatusEnum::PendingPayment->value)->count(),
            'in_progress' => (clone $baseQuery)->whereIn('status', [
                OrderStatusEnum::PaymentConfirmed->value,
                OrderStatusEnum::InRoastingGrind->value,
                OrderStatusEnum::ReadyForPickup->value,
                OrderStatusEnum::Shipped->value,
            ])->count(),
            'delivered' => (clone $baseQuery)->where('status', OrderStatusEnum::Delivered->value)->count(),
        ];

        return response()->json([
            'orders' => OrderResource::collection($paginator->items()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'summary' => $summary,
        ]);
    }

    public function show(Request $request, string $orderNumber): JsonResponse
    {
        $order = Order::with([
            'items.assignedBatch',
            'payments',
            'shipments.trackingEvents',
            'statusHistories',
            'user',
        ])
            ->where('user_id', $request->user()->id)
            ->where('order_number', $orderNumber)
            ->firstOrFail();

        return response()->json([
            'order' => new OrderResource($order),
            'shipments' => $order->shipments,
            'status_timeline' => $order->statusHistories()->where('is_visible_to_customer', true)->get(),
        ]);
    }
}
