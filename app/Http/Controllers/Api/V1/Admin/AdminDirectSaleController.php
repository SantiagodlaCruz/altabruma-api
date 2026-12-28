<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\InventoryMovementTypeEnum;
use App\Http\Controllers\Controller;
use App\Models\AdminProductTariff;
use App\Models\DirectSale;
use App\Models\InventoryCostLot;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminDirectSaleController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = DirectSale::query()
            ->with(['items', 'registeredBy:id,name,email'])
            ->orderByDesc('sold_at')
            ->orderByDesc('id');

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($sub) use ($search) {
                $sub->where('sale_number', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%");
            });
        }

        if ($request->filled('payment_status') && $request->query('payment_status') !== 'all') {
            $query->where('payment_status', $request->query('payment_status'));
        }

        if ($request->filled('delivery_status') && $request->query('delivery_status') !== 'all') {
            $query->where('delivery_status', $request->query('delivery_status'));
        }

        if ($request->filled('pricing_tier') && $request->query('pricing_tier') !== 'all') {
            $query->where('pricing_tier', $request->query('pricing_tier'));
        }

        if ($request->filled('user_id')) {
            $query->where('registered_by_user_id', $request->integer('user_id'));
        }

        if ($request->filled('from')) {
            $query->whereDate('sold_at', '>=', $request->query('from'));
        }

        if ($request->filled('to')) {
            $query->whereDate('sold_at', '<=', $request->query('to'));
        }

        $summaryBase = clone $query;
        $allMatching = $summaryBase->get();

        $summary = [
            'sales_count' => $allMatching->count(),
            'paid_total_mxn' => round((float) $allMatching->where('payment_status', 'paid')->sum(fn (DirectSale $s) => (float) $s->subtotal_mxn), 2),
            'pending_total_mxn' => round((float) $allMatching->where('payment_status', 'pending')->sum(fn (DirectSale $s) => (float) $s->subtotal_mxn), 2),
            'pending_deliveries_count' => $allMatching->where('delivery_status', 'pending')->count(),
        ];

        $paginator = $query->paginate($request->integer('per_page', 20));

        return response()->json([
            'sales' => $paginator->getCollection()->map(fn (DirectSale $sale) => $this->transformSale($sale))->values(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'summary' => $summary,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sold_at' => ['nullable', 'date'],
            'customer_name' => ['nullable', 'string', 'max:160'],
            'user_id' => ['nullable', 'exists:users,id'],
            'pricing_tier' => ['required', 'in:public,wholesale,reseller,special,sample_gift'],
            'payment_status' => ['required', 'in:paid,pending,sample_gift'],
            'payment_method' => ['required', 'in:cash,transfer,card,none'],
            'paid_at' => ['nullable', 'date'],
            'delivery_status' => ['required', 'in:pending,delivered'],
            'deduct_inventory' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.tariff_id' => ['required', 'exists:admin_product_tariffs,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_price_mxn' => ['nullable', 'numeric', 'min:0'],
            'items.*.inventory_cost_lot_id' => ['nullable', 'exists:inventory_cost_lots,id'],
        ]);

        $deductInventory = (bool) ($validated['deduct_inventory'] ?? true);
        $soldAt = $validated['sold_at'] ?? now()->toDateString();
        $pricingTier = $validated['pricing_tier'];
        $stockWarnings = [];

        $sale = DB::transaction(function () use ($validated, $deductInventory, $soldAt, $pricingTier, $request, &$stockWarnings): DirectSale {
            $tariffIds = collect($validated['items'])->pluck('tariff_id')->unique()->values();
            $tariffs = AdminProductTariff::whereIn('id', $tariffIds)->get()->keyBy('id');

            $totalWeightGrams = 0;
            $allSamples = true;

            foreach ($validated['items'] as $line) {
                /** @var AdminProductTariff $tariff */
                $tariff = $tariffs->get($line['tariff_id']);
                $qty = (int) $line['quantity'];
                $totalWeightGrams += $tariff->weight_grams * $qty;
                if (! $tariff->is_sample) {
                    $allSamples = false;
                }
            }

            $totalKg = $totalWeightGrams / 1000;
            $wholesaleTierApplied = null;
            if ($pricingTier === 'wholesale') {
                if ($totalKg > 20) {
                    $wholesaleTierApplied = 'gt_20kg';
                } elseif ($totalKg > 10) {
                    $wholesaleTierApplied = 'gt_10kg';
                } elseif ($totalKg > 5) {
                    $wholesaleTierApplied = 'gt_5kg';
                } else {
                    $wholesaleTierApplied = 'base';
                }
            }

            $isSampleSale = $pricingTier === 'sample_gift' || $allSamples;
            $paymentStatus = $isSampleSale ? 'sample_gift' : $validated['payment_status'];
            $paymentMethod = $paymentStatus === 'sample_gift'
                ? 'none'
                : ($validated['payment_method'] === 'none' ? 'cash' : $validated['payment_method']);

            $paidAt = null;
            if ($paymentStatus === 'paid') {
                $paidAt = $validated['paid_at'] ?? $soldAt;
            }

            $deliveryStatus = $validated['delivery_status'];
            $deliveredAt = $deliveryStatus === 'delivered' ? now() : null;

            $subtotal = 0.0;
            $totalCost = 0.0;
            $itemsPayload = [];

            foreach ($validated['items'] as $line) {
                /** @var AdminProductTariff $tariff */
                $tariff = $tariffs->get($line['tariff_id']);
                $qty = (int) $line['quantity'];

                if ($isSampleSale || $tariff->is_sample) {
                    $unitPrice = 0.00;
                } elseif ($pricingTier === 'special' && array_key_exists('unit_price_mxn', $line) && $line['unit_price_mxn'] !== null) {
                    $unitPrice = round((float) $line['unit_price_mxn'], 2);
                } else {
                    $unitPrice = $tariff->resolvePriceForTier($pricingTier, $wholesaleTierApplied);
                }

                $manualLotId = isset($line['inventory_cost_lot_id']) ? (int) $line['inventory_cost_lot_id'] : null;
                $primaryLotId = null;
                $lotCodeSnapshot = null;
                $lineCost = 0.0;

                if ($manualLotId) {
                    $lot = InventoryCostLot::lockForUpdate()
                        ->where('id', $manualLotId)
                        ->where('tariff_id', $tariff->id)
                        ->first();
                    if ($lot) {
                        $primaryLotId = $lot->id;
                        $lotCodeSnapshot = $lot->lot_code;
                        $unitCost = (float) $lot->unit_cost_mxn;
                        $lineCost = round($unitCost * $qty, 2);
                        if ($deductInventory) {
                            $lot->update([
                                'remaining_quantity' => max(0, round((float) $lot->remaining_quantity - $qty, 3)),
                            ]);
                        }
                    } else {
                        $unitCost = (float) $tariff->unit_cost_mxn;
                        $lineCost = round($unitCost * $qty, 2);
                    }
                } else {
                    // FIFO automático entre lotes activos si existen
                    $activeLots = InventoryCostLot::lockForUpdate()
                        ->where('tariff_id', $tariff->id)
                        ->where('remaining_quantity', '>', 0)
                        ->orderBy('received_at')
                        ->orderBy('id')
                        ->get();

                    if ($activeLots->isNotEmpty()) {
                        $remainingToCover = $qty;
                        $consumedCodes = [];
                        foreach ($activeLots as $lot) {
                            if ($remainingToCover <= 0) {
                                break;
                            }
                            $available = (float) $lot->remaining_quantity;
                            $take = min($available, $remainingToCover);
                            if ($primaryLotId === null) {
                                $primaryLotId = $lot->id;
                            }
                            $consumedCodes[] = $lot->lot_code;
                            $lineCost += $take * (float) $lot->unit_cost_mxn;
                            $remainingToCover -= $take;

                            if ($deductInventory) {
                                $lot->update([
                                    'remaining_quantity' => max(0, round($available - $take, 3)),
                                ]);
                            }
                        }

                        if ($remainingToCover > 0) {
                            $lineCost += $remainingToCover * (float) $tariff->unit_cost_mxn;
                        }

                        $lineCost = round($lineCost, 2);
                        $unitCost = round($lineCost / $qty, 2);
                        $lotCodeSnapshot = mb_substr(implode(' + ', array_unique($consumedCodes)), 0, 60);
                    } else {
                        $unitCost = (float) $tariff->unit_cost_mxn;
                        $lineCost = round($unitCost * $qty, 2);
                    }
                }

                $lineTotal = round($unitPrice * $qty, 2);
                $lineProfit = round($lineTotal - $lineCost, 2);

                $subtotal += $lineTotal;
                $totalCost += $lineCost;

                $itemsPayload[] = [
                    'tariff' => $tariff,
                    'data' => [
                        'tariff_id' => $tariff->id,
                        'product_variant_id' => $tariff->product_variant_id,
                        'inventory_cost_lot_id' => $primaryLotId,
                        'lot_code_snapshot' => $lotCodeSnapshot,
                        'product_name_snapshot' => $tariff->display_name,
                        'category_snapshot' => $tariff->category_label,
                        'weight_grams' => $tariff->weight_grams,
                        'quantity' => $qty,
                        'unit_price_mxn' => $unitPrice,
                        'unit_cost_mxn' => $unitCost,
                        'line_total_mxn' => $lineTotal,
                        'line_cost_mxn' => $lineCost,
                        'line_profit_mxn' => $lineProfit,
                    ],
                ];
            }

            $sale = DirectSale::create([
                'sale_number' => DirectSale::generateSaleNumber((int) date('Y', strtotime($soldAt))),
                'sold_at' => $soldAt,
                'customer_name' => trim((string) ($validated['customer_name'] ?? '')) ?: 'Venta Directa',
                'user_id' => $validated['user_id'] ?? null,
                'pricing_tier' => $isSampleSale ? 'sample_gift' : $pricingTier,
                'wholesale_tier_applied' => $wholesaleTierApplied,
                'payment_status' => $paymentStatus,
                'payment_method' => $paymentMethod,
                'paid_at' => $paidAt,
                'delivery_status' => $deliveryStatus,
                'delivered_at' => $deliveredAt,
                'total_weight_grams' => $totalWeightGrams,
                'subtotal_mxn' => round($subtotal, 2),
                'total_cost_mxn' => round($totalCost, 2),
                'gross_profit_mxn' => round($subtotal - $totalCost, 2),
                'deducted_inventory' => $deductInventory,
                'notes' => $validated['notes'] ?? null,
                'registered_by_user_id' => $request->user()?->id,
            ]);

            foreach ($itemsPayload as $entry) {
                $sale->items()->create($entry['data']);

                if ($deductInventory && $entry['tariff']->inventory_item_id) {
                    $inventoryItem = InventoryItem::lockForUpdate()->find($entry['tariff']->inventory_item_id);
                    if ($inventoryItem) {
                        $qty = (int) $entry['data']['quantity'];
                        $stockBefore = (float) $inventoryItem->stock_on_hand;
                        $stockAfter = round($stockBefore - $qty, 3);

                        $inventoryItem->update(['stock_on_hand' => $stockAfter]);

                        InventoryMovement::create([
                            'inventory_item_id' => $inventoryItem->id,
                            'movement_type' => InventoryMovementTypeEnum::OrderCommitDeduction,
                            'quantity_delta' => -$qty,
                            'stock_before' => $stockBefore,
                            'stock_after' => $stockAfter,
                            'unit_cost_mxn' => $entry['data']['unit_cost_mxn'],
                            'reference_type' => DirectSale::class,
                            'reference_id' => $sale->id,
                            'notes' => ($isSampleSale ? 'Muestra / Regalo ' : 'Venta directa ') . $sale->sale_number,
                            'created_by_user_id' => $request->user()?->id,
                            'created_at' => now(),
                        ]);

                        if ($stockAfter < 0) {
                            $stockWarnings[] = "{$inventoryItem->name} quedó en {$stockAfter} bolsas (faltó registrar entrada).";
                        }
                    }
                }
            }

            return $sale;
        });

        $sale->load(['items', 'registeredBy:id,name,email']);

        return response()->json([
            'message' => 'Venta directa registrada correctamente.',
            'sale' => $this->transformSale($sale),
            'stock_warnings' => $stockWarnings,
        ], 201);
    }

    public function updateStatus(Request $request, DirectSale $directSale): JsonResponse
    {
        $validated = $request->validate([
            'payment_status' => ['sometimes', 'in:paid,pending,sample_gift'],
            'payment_method' => ['sometimes', 'in:cash,transfer,card,none'],
            'paid_at' => ['nullable', 'date'],
            'delivery_status' => ['sometimes', 'in:pending,delivered'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        if (array_key_exists('payment_status', $validated)) {
            $directSale->payment_status = $validated['payment_status'];
            if ($validated['payment_status'] === 'paid') {
                $directSale->paid_at = $validated['paid_at'] ?? ($directSale->paid_at?->toDateString() ?? now()->toDateString());
                if ($directSale->payment_method === 'none') {
                    $directSale->payment_method = $validated['payment_method'] ?? 'cash';
                }
            } elseif ($validated['payment_status'] === 'pending') {
                $directSale->paid_at = null;
            } elseif ($validated['payment_status'] === 'sample_gift') {
                $directSale->paid_at = null;
                $directSale->payment_method = 'none';
            }
        }

        if (array_key_exists('payment_method', $validated) && $directSale->payment_status !== 'sample_gift') {
            $directSale->payment_method = $validated['payment_method'];
        }

        if (array_key_exists('delivery_status', $validated)) {
            $directSale->delivery_status = $validated['delivery_status'];
            $directSale->delivered_at = $validated['delivery_status'] === 'delivered' ? now() : null;
        }

        if (array_key_exists('notes', $validated)) {
            $directSale->notes = $validated['notes'];
        }

        $directSale->save();
        $directSale->load(['items', 'registeredBy:id,name,email']);

        return response()->json([
            'message' => 'Estado de la venta actualizado.',
            'sale' => $this->transformSale($directSale),
        ]);
    }

    public function destroy(Request $request, DirectSale $directSale): JsonResponse
    {
        DB::transaction(function () use ($directSale, $request): void {
            $directSale->load('items.tariff');

            if ($directSale->deducted_inventory) {
                foreach ($directSale->items as $item) {
                    $inventoryItemId = $item->tariff?->inventory_item_id;
                    if (! $inventoryItemId) {
                        continue;
                    }
                    $inventoryItem = InventoryItem::lockForUpdate()->find($inventoryItemId);
                    if (! $inventoryItem) {
                        continue;
                    }

                    $stockBefore = (float) $inventoryItem->stock_on_hand;
                    $stockAfter = round($stockBefore + $item->quantity, 3);
                    $inventoryItem->update(['stock_on_hand' => $stockAfter]);

                    if ($item->inventory_cost_lot_id) {
                        $lot = InventoryCostLot::lockForUpdate()->find($item->inventory_cost_lot_id);
                        if ($lot) {
                            $lot->update([
                                'remaining_quantity' => min(
                                    (float) $lot->initial_quantity,
                                    round((float) $lot->remaining_quantity + $item->quantity, 3)
                                ),
                            ]);
                        }
                    }

                    InventoryMovement::create([
                        'inventory_item_id' => $inventoryItem->id,
                        'movement_type' => InventoryMovementTypeEnum::ReturnRestock,
                        'quantity_delta' => $item->quantity,
                        'stock_before' => $stockBefore,
                        'stock_after' => $stockAfter,
                        'unit_cost_mxn' => $item->unit_cost_mxn,
                        'reference_type' => DirectSale::class,
                        'reference_id' => $directSale->id,
                        'notes' => "Reintegro por eliminación de {$directSale->sale_number}",
                        'created_by_user_id' => $request->user()?->id,
                        'created_at' => now(),
                    ]);
                }
            }

            $directSale->delete();
        });

        return response()->json([
            'message' => 'Venta eliminada y stock reintegrado (si aplicaba).',
        ]);
    }

    private function transformSale(DirectSale $sale): array
    {
        return [
            'id' => $sale->id,
            'sale_number' => $sale->sale_number,
            'sold_at' => $sale->sold_at->toDateString(),
            'customer_name' => $sale->customer_name,
            'pricing_tier' => $sale->pricing_tier,
            'pricing_tier_label' => DirectSale::PRICING_TIERS[$sale->pricing_tier] ?? $sale->pricing_tier,
            'wholesale_tier_applied' => $sale->wholesale_tier_applied,
            'wholesale_tier_label' => $sale->wholesale_tier_applied
                ? (DirectSale::WHOLESALE_TIERS[$sale->wholesale_tier_applied] ?? $sale->wholesale_tier_applied)
                : null,
            'payment_status' => $sale->payment_status,
            'payment_status_label' => DirectSale::PAYMENT_STATUSES[$sale->payment_status] ?? $sale->payment_status,
            'payment_method' => $sale->payment_method,
            'payment_method_label' => DirectSale::PAYMENT_METHODS[$sale->payment_method] ?? $sale->payment_method,
            'paid_at' => $sale->paid_at?->toDateString(),
            'delivery_status' => $sale->delivery_status,
            'delivery_status_label' => DirectSale::DELIVERY_STATUSES[$sale->delivery_status] ?? $sale->delivery_status,
            'delivered_at' => $sale->delivered_at?->toIso8601String(),
            'total_weight_grams' => $sale->total_weight_grams,
            'total_weight_kg' => round($sale->total_weight_grams / 1000, 2),
            'subtotal_mxn' => (float) $sale->subtotal_mxn,
            'total_cost_mxn' => (float) $sale->total_cost_mxn,
            'gross_profit_mxn' => (float) $sale->gross_profit_mxn,
            'deducted_inventory' => $sale->deducted_inventory,
            'notes' => $sale->notes,
            'registered_by' => $sale->registeredBy ? [
                'id' => $sale->registeredBy->id,
                'name' => $sale->registeredBy->name,
            ] : null,
            'items' => $sale->items->map(fn ($item) => [
                'id' => $item->id,
                'tariff_id' => $item->tariff_id,
                'inventory_cost_lot_id' => $item->inventory_cost_lot_id,
                'lot_code' => $item->lot_code_snapshot,
                'product_name' => $item->product_name_snapshot,
                'category_label' => $item->category_snapshot,
                'weight_grams' => $item->weight_grams,
                'quantity' => $item->quantity,
                'unit_price_mxn' => (float) $item->unit_price_mxn,
                'unit_cost_mxn' => (float) $item->unit_cost_mxn,
                'line_total_mxn' => (float) $item->line_total_mxn,
                'line_cost_mxn' => (float) $item->line_cost_mxn,
                'line_profit_mxn' => (float) $item->line_profit_mxn,
            ])->values(),
            'created_at' => $sale->created_at?->toIso8601String(),
        ];
    }
}
