<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Storefront;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Order\OrderResource;
use App\Models\Order;
use Illuminate\Http\JsonResponse;

class OrderTrackingController extends Controller
{
    public function show(string $publicTrackingToken): JsonResponse
    {
        $order = Order::with([
            'items.assignedBatch',
            'payments',
            'shipments.trackingEvents',
            'statusHistories',
        ])
            ->where('public_tracking_token', $publicTrackingToken)
            ->firstOrFail();

        return response()->json([
            'order' => new OrderResource($order),
            'shipments' => $order->shipments,
            'status_timeline' => $order->statusHistories()->where('is_visible_to_customer', true)->get(),
        ]);
    }
}

