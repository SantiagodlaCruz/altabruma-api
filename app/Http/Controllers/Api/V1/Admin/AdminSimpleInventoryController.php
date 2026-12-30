<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\InventoryMovementTypeEnum;
use App\Http\Controllers\Controller;
use App\Models\AdminProductTariff;
use App\Models\Attachment;
use App\Models\BusinessExpense;
use App\Models\DirectSaleItem;
use App\Models\InventoryCostLot;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\ProductionCoffeeLot;
use App\Services\Storage\AttachmentService;
use App\Support\Uploads\AttachmentRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminSimpleInventoryController extends Controller
{
    public function overview(): JsonResponse
    {
        $tariffs = AdminProductTariff::with(['inventoryItem', 'activeCostLots'])
            ->orderBy('sort_order')
            ->get();

        $linkedInventoryIds = [];
        $okCount = 0;
        $reorderCount = 0;
        $outOfStockCount = 0;
        $totalBagsOnHand = 0.0;
        $totalInventoryValue = 0.0;

        $presentations = $tariffs->map(function (AdminProductTariff $tariff) use (
            &$linkedInventoryIds,
            &$okCount,
            &$reorderCount,
            &$outOfStockCount,
            &$totalBagsOnHand,
            &$totalInventoryValue
        ): array {
            $item = $tariff->inventoryItem;
            if ($item) {
                $linkedInventoryIds[] = $item->id;
            }

            $onHand = (float) ($item?->stock_on_hand ?? 0);
            $reserved = (float) ($item?->stock_reserved ?? 0);
            $available = (float) ($item?->available_stock ?? 0);
            $threshold = (float) ($item?->reorder_threshold ?? 5);
            $avgCost = (float) ($item?->average_unit_cost_mxn ?? $tariff->unit_cost_mxn);
            $value = round(max(0, $onHand) * $avgCost, 2);

            if ($available <= 0) {
                $status = 'out_of_stock';
                $statusLabel = 'Sin Stock';
                $outOfStockCount++;
            } elseif ($available <= $threshold) {
                $status = 'reorder';
                $statusLabel = 'Reordenar';
                $reorderCount++;
            } else {
                $status = 'ok';
                $statusLabel = 'OK';
                $okCount++;
            }

            $totalBagsOnHand += max(0, $onHand);
            $totalInventoryValue += $value;

            $activeLots = $tariff->activeCostLots->map(fn (InventoryCostLot $lot) => [
                'id' => $lot->id,
                'lot_code' => $lot->lot_code,
                'received_at' => $lot->received_at->toDateString(),
                'remaining_quantity' => (float) $lot->remaining_quantity,
                'coffee_cost_per_kg_mxn' => $lot->coffee_cost_per_kg_mxn !== null ? (float) $lot->coffee_cost_per_kg_mxn : null,
                'bag_cost_mxn' => (float) $lot->bag_cost_mxn,
                'label_cost_mxn' => (float) $lot->label_cost_mxn,
                'commission_cost_mxn' => (float) $lot->commission_cost_mxn,
                'unit_cost_mxn' => (float) $lot->unit_cost_mxn,
                'notes' => $lot->notes,
            ])->values();

            return [
                'tariff_id' => $tariff->id,
                'inventory_item_id' => $item?->id,
                'code' => $tariff->code,
                'display_name' => $tariff->display_name,
                'category_label' => $tariff->category_label,
                'weight_grams' => $tariff->weight_grams,
                'is_sample' => $tariff->is_sample,
                'stock_on_hand' => $onHand,
                'stock_reserved' => $reserved,
                'available_stock' => $available,
                'reorder_threshold' => $threshold,
                'average_unit_cost_mxn' => $avgCost,
                'stock_value_mxn' => $value,
                'status' => $status,
                'status_label' => $statusLabel,
                'default_costs' => [
                    'coffee_cost_mxn' => (float) $tariff->coffee_cost_mxn,
                    'coffee_cost_per_kg_mxn' => $tariff->coffee_cost_per_kg,
                    'bag_cost_mxn' => (float) $tariff->bag_cost_mxn,
                    'label_cost_mxn' => (float) $tariff->label_cost_mxn,
                    'commission_cost_mxn' => (float) $tariff->commission_cost_mxn,
                    'unit_cost_mxn' => (float) $tariff->unit_cost_mxn,
                ],
                'active_lots' => $activeLots,
            ];
        })->values();

        $suppliesAndBulk = InventoryItem::query()
            ->where('is_active', true)
            ->when(count($linkedInventoryIds) > 0, fn ($q) => $q->whereNotIn('id', $linkedInventoryIds))
            ->orderBy('item_type')
            ->orderBy('name')
            ->get()
            ->map(fn (InventoryItem $item) => [
                'inventory_item_id' => $item->id,
                'internal_code' => $item->internal_code,
                'name' => $item->name,
                'item_type' => $item->item_type->value,
                'item_type_label' => $item->item_type->label(),
                'unit_of_measure' => $item->unit_of_measure,
                'stock_on_hand' => (float) $item->stock_on_hand,
                'stock_reserved' => (float) $item->stock_reserved,
                'available_stock' => (float) $item->available_stock,
                'reorder_threshold' => (float) $item->reorder_threshold,
                'average_unit_cost_mxn' => (float) $item->average_unit_cost_mxn,
            ])->values();

        $recentMovements = InventoryMovement::query()
            ->with(['inventoryItem:id,name,unit_of_measure', 'createdBy:id,name'])
            ->orderByDesc('id')
            ->limit(40)
            ->get()
            ->map(fn (InventoryMovement $m) => [
                'id' => $m->id,
                'inventory_item_id' => $m->inventory_item_id,
                'item_name' => $m->inventoryItem?->name ?? "Ítem #{$m->inventory_item_id}",
                'unit_of_measure' => $m->inventoryItem?->unit_of_measure ?? 'units',
                'movement_type' => $m->movement_type->value,
                'movement_type_label' => $m->movement_type->label(),
                'quantity_delta' => (float) $m->quantity_delta,
                'stock_before' => (float) $m->stock_before,
                'stock_after' => (float) $m->stock_after,
                'unit_cost_mxn' => $m->unit_cost_mxn !== null ? (float) $m->unit_cost_mxn : null,
                'notes' => $m->notes,
                'created_by_name' => $m->createdBy?->name ?? 'Sistema',
                'created_at' => $m->created_at?->toIso8601String(),
            ])->values();

        $productionLots = ProductionCoffeeLot::with(['createdBy:id,name', 'packedLots.tariff', 'expense:id,payment_method,amount_mxn'])
            ->orderByRaw('CASE WHEN remaining_weight_kg > 0 THEN 0 ELSE 1 END ASC')
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (ProductionCoffeeLot $lot) => $this->transformProductionLot($lot))
            ->values();

        return response()->json([
            'summary' => [
                'total_bags_on_hand' => round($totalBagsOnHand, 2),
                'ok_count' => $okCount,
                'reorder_count' => $reorderCount,
                'out_of_stock_count' => $outOfStockCount,
                'total_inventory_value_mxn' => round($totalInventoryValue, 2),
            ],
            'production_lots' => $productionLots,
            'presentations' => $presentations,
            'supplies_and_bulk' => $suppliesAndBulk,
            'recent_movements' => $recentMovements,
        ]);
    }

    public function storeCoffeeLot(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category_label' => ['required', 'in:Premium,Premium en Grano,Tradicional'],
            'received_at' => ['required', 'date'],
            'lot_code' => ['required', 'regex:/^\d{8}$/'],
            'green_weight_kg' => ['nullable', 'numeric', 'gt:0'],
            'roasted_weight_kg' => ['required', 'numeric', 'gt:0'],
            'green_total_cost_mxn' => ['required', 'numeric', 'min:0'],
            'extra_cost_mxn' => ['nullable', 'numeric', 'min:0'],
            'also_record_expense' => ['nullable', 'boolean'],
            'payment_method' => ['nullable', 'in:cash,transfer,card'],
            'update_tariff_cost' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:255'],
        ], [
            'lot_code.regex' => 'El lote debe tener exactamente 8 dígitos en formato ddmmaaaa (ej. 28122026).',
        ]);

        $greenKg = isset($validated['green_weight_kg']) ? (float) $validated['green_weight_kg'] : null;
        $roastedKg = (float) $validated['roasted_weight_kg'];
        $greenCost = (float) $validated['green_total_cost_mxn'];
        $extraCost = (float) ($validated['extra_cost_mxn'] ?? 0.0);
        $totalCost = round($greenCost + $extraCost, 2);
        $costPerKg = round($totalCost / $roastedKg, 2);

        $shrinkage = null;
        if ($greenKg !== null && $greenKg > 0) {
            $shrinkage = round((($greenKg - $roastedKg) / $greenKg) * 100, 2);
        }

        $lot = DB::transaction(function () use ($validated, $greenKg, $roastedKg, $greenCost, $extraCost, $totalCost, $costPerKg, $shrinkage, $request): ProductionCoffeeLot {
            $expense = null;
            if (! empty($validated['also_record_expense']) && $totalCost > 0) {
                $expense = BusinessExpense::create([
                    'spent_at' => $validated['received_at'],
                    'entry_type' => 'expense',
                    'category' => 'cafe',
                    'responsible_user_id' => $request->user()?->id,
                    'responsible_label' => $request->user()?->name ?? 'Admin',
                    'description' => "Compra Lote {$validated['lot_code']} · {$validated['category_label']} ({$roastedKg} kg finales)",
                    'amount_mxn' => $totalCost,
                    'payment_method' => $validated['payment_method'] ?? 'transfer',
                    'notes' => $validated['notes'] ?? null,
                    'created_by_user_id' => $request->user()?->id,
                ]);
            }

            $lot = ProductionCoffeeLot::create([
                'lot_code' => $validated['lot_code'],
                'category_label' => $validated['category_label'],
                'received_at' => $validated['received_at'],
                'green_weight_kg' => $greenKg,
                'roasted_weight_kg' => $roastedKg,
                'remaining_weight_kg' => $roastedKg,
                'shrinkage_percent' => $shrinkage,
                'green_total_cost_mxn' => round($greenCost, 2),
                'extra_cost_mxn' => round($extraCost, 2),
                'total_cost_mxn' => $totalCost,
                'cost_per_kg_mxn' => $costPerKg,
                'business_expense_id' => $expense?->id,
                'notes' => $validated['notes'] ?? null,
                'created_by_user_id' => $request->user()?->id,
            ]);

            if (! empty($validated['update_tariff_cost'])) {
                $tariffs = AdminProductTariff::with('inventoryItem')
                    ->where('category_label', $validated['category_label'])
                    ->where('is_sample', false)
                    ->get();

                foreach ($tariffs as $tariff) {
                    $coffeeCost = round($costPerKg * ($tariff->weight_grams / 1000), 2);
                    $unitCost = round(
                        $coffeeCost
                        + (float) $tariff->bag_cost_mxn
                        + (float) $tariff->label_cost_mxn
                        + (float) $tariff->commission_cost_mxn,
                        2
                    );
                    $tariff->update([
                        'coffee_cost_mxn' => $coffeeCost,
                        'unit_cost_mxn' => $unitCost,
                    ]);
                    if ($tariff->inventoryItem) {
                        $tariff->inventoryItem->update(['average_unit_cost_mxn' => $unitCost]);
                    }
                }
            }

            return $lot;
        });

        $lot->load(['createdBy:id,name', 'packedLots.tariff', 'expense:id,payment_method,amount_mxn']);

        return response()->json([
            'message' => "Lote {$lot->lot_code} registrado ({$lot->cost_per_kg_mxn}/kg final).",
            'lot' => $this->transformProductionLot($lot),
        ], 201);
    }

    public function updateCoffeeLot(Request $request, ProductionCoffeeLot $lot): JsonResponse
    {
        $validated = $request->validate([
            'category_label' => ['required', 'in:Premium,Premium en Grano,Tradicional'],
            'received_at' => ['required', 'date'],
            'lot_code' => ['required', 'regex:/^\d{8}$/'],
            'green_weight_kg' => ['nullable', 'numeric', 'gt:0'],
            'roasted_weight_kg' => ['required', 'numeric', 'gt:0'],
            'green_total_cost_mxn' => ['required', 'numeric', 'min:0'],
            'extra_cost_mxn' => ['nullable', 'numeric', 'min:0'],
            'also_record_expense' => ['nullable', 'boolean'],
            'payment_method' => ['nullable', 'in:cash,transfer,card'],
            'update_tariff_cost' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:255'],
        ], [
            'lot_code.regex' => 'El lote debe tener exactamente 8 dígitos en formato ddmmaaaa (ej. 28122026).',
        ]);

        if ($lot->packedLots()->exists() || abs((float) $lot->roasted_weight_kg - (float) $lot->remaining_weight_kg) >= 0.001) {
            return response()->json([
                'message' => 'No se puede editar este lote porque ya tiene bolsas empacadas ligadas a él.',
            ], 422);
        }

        $greenKg = isset($validated['green_weight_kg']) ? (float) $validated['green_weight_kg'] : null;
        $roastedKg = (float) $validated['roasted_weight_kg'];
        $greenCost = (float) $validated['green_total_cost_mxn'];
        $extraCost = (float) ($validated['extra_cost_mxn'] ?? 0.0);
        $totalCost = round($greenCost + $extraCost, 2);
        $costPerKg = round($totalCost / $roastedKg, 2);

        $shrinkage = null;
        if ($greenKg !== null && $greenKg > 0) {
            $shrinkage = round((($greenKg - $roastedKg) / $greenKg) * 100, 2);
        }

        $updatedLot = DB::transaction(function () use ($lot, $validated, $greenKg, $roastedKg, $greenCost, $extraCost, $totalCost, $costPerKg, $shrinkage, $request): ?ProductionCoffeeLot {
            $lockedLot = ProductionCoffeeLot::lockForUpdate()->findOrFail($lot->id);

            if ($lockedLot->packedLots()->exists() || abs((float) $lockedLot->roasted_weight_kg - (float) $lockedLot->remaining_weight_kg) >= 0.001) {
                return null;
            }

            $existingExpense = $lockedLot->business_expense_id
                ? BusinessExpense::find($lockedLot->business_expense_id)
                : null;

            $shouldRecordExpense = array_key_exists('also_record_expense', $validated)
                ? (bool) $validated['also_record_expense']
                : ($existingExpense !== null);

            $expenseId = null;
            if ($shouldRecordExpense && $totalCost > 0) {
                $description = "Compra Lote {$validated['lot_code']} · {$validated['category_label']} ({$roastedKg} kg finales)";
                if ($existingExpense) {
                    $existingExpense->update([
                        'spent_at' => $validated['received_at'],
                        'description' => $description,
                        'amount_mxn' => $totalCost,
                        'payment_method' => $validated['payment_method'] ?? $existingExpense->payment_method,
                        'notes' => $validated['notes'] ?? null,
                    ]);
                    $expenseId = $existingExpense->id;
                } else {
                    $created = BusinessExpense::create([
                        'spent_at' => $validated['received_at'],
                        'entry_type' => 'expense',
                        'category' => 'cafe',
                        'responsible_user_id' => $request->user()?->id,
                        'responsible_label' => $request->user()?->name ?? 'Admin',
                        'description' => $description,
                        'amount_mxn' => $totalCost,
                        'payment_method' => $validated['payment_method'] ?? 'transfer',
                        'notes' => $validated['notes'] ?? null,
                        'created_by_user_id' => $request->user()?->id,
                    ]);
                    $expenseId = $created->id;
                }
            } elseif ($existingExpense) {
                $existingExpense->delete();
            }

            $lockedLot->update([
                'lot_code' => $validated['lot_code'],
                'category_label' => $validated['category_label'],
                'received_at' => $validated['received_at'],
                'green_weight_kg' => $greenKg,
                'roasted_weight_kg' => $roastedKg,
                'remaining_weight_kg' => $roastedKg,
                'shrinkage_percent' => $shrinkage,
                'green_total_cost_mxn' => round($greenCost, 2),
                'extra_cost_mxn' => round($extraCost, 2),
                'total_cost_mxn' => $totalCost,
                'cost_per_kg_mxn' => $costPerKg,
                'business_expense_id' => $expenseId,
                'notes' => $validated['notes'] ?? null,
            ]);

            if (! empty($validated['update_tariff_cost'])) {
                $tariffs = AdminProductTariff::with('inventoryItem')
                    ->where('category_label', $validated['category_label'])
                    ->where('is_sample', false)
                    ->get();

                foreach ($tariffs as $tariff) {
                    $coffeeCost = round($costPerKg * ($tariff->weight_grams / 1000), 2);
                    $unitCost = round(
                        $coffeeCost
                        + (float) $tariff->bag_cost_mxn
                        + (float) $tariff->label_cost_mxn
                        + (float) $tariff->commission_cost_mxn,
                        2
                    );
                    $tariff->update([
                        'coffee_cost_mxn' => $coffeeCost,
                        'unit_cost_mxn' => $unitCost,
                    ]);
                    if ($tariff->inventoryItem) {
                        $tariff->inventoryItem->update(['average_unit_cost_mxn' => $unitCost]);
                    }
                }
            }

            return $lockedLot;
        });

        if ($updatedLot === null) {
            return response()->json([
                'message' => 'No se puede editar este lote porque ya tiene bolsas empacadas ligadas a él.',
            ], 422);
        }

        $updatedLot->load(['createdBy:id,name', 'packedLots.tariff', 'expense:id,payment_method,amount_mxn']);

        return response()->json([
            'message' => "Lote {$updatedLot->lot_code} actualizado ({$updatedLot->cost_per_kg_mxn}/kg final).",
            'lot' => $this->transformProductionLot($updatedLot),
        ]);
    }

    public function packFromLot(Request $request, ProductionCoffeeLot $lot): JsonResponse
    {
        $validated = $request->validate([
            'packed_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.tariff_id' => ['required', 'exists:admin_product_tariffs,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.bag_cost_mxn' => ['nullable', 'numeric', 'min:0'],
            'items.*.label_cost_mxn' => ['nullable', 'numeric', 'min:0'],
            'items.*.commission_cost_mxn' => ['nullable', 'numeric', 'min:0'],
        ]);

        $packedAt = $validated['packed_at'] ?? now()->toDateString();
        $weightWarning = null;

        $result = DB::transaction(function () use ($validated, $lot, $packedAt, $request, &$weightWarning): array {
            $lockedLot = ProductionCoffeeLot::lockForUpdate()->findOrFail($lot->id);
            $tariffIds = collect($validated['items'])->pluck('tariff_id')->unique()->values();
            $tariffs = AdminProductTariff::whereIn('id', $tariffIds)->get()->keyBy('id');

            $totalPackedKg = 0.0;
            $coffeePerKg = (float) $lockedLot->cost_per_kg_mxn;

            foreach ($validated['items'] as $line) {
                /** @var AdminProductTariff|null $tariff */
                $tariff = $tariffs->get($line['tariff_id']);
                if (! $tariff || ! $tariff->inventory_item_id) {
                    continue;
                }
                if (! $tariff->is_sample && $tariff->category_label !== $lockedLot->category_label) {
                    abort(422, "La presentación {$tariff->display_name} no corresponde a la línea {$lockedLot->category_label} del lote.");
                }

                $qty = (int) $line['quantity'];
                $bagCost = isset($line['bag_cost_mxn']) ? (float) $line['bag_cost_mxn'] : (float) $tariff->bag_cost_mxn;
                $labelCost = isset($line['label_cost_mxn']) ? (float) $line['label_cost_mxn'] : (float) $tariff->label_cost_mxn;
                $commissionCost = isset($line['commission_cost_mxn']) ? (float) $line['commission_cost_mxn'] : (float) $tariff->commission_cost_mxn;

                $coffeeUnit = round($coffeePerKg * ($tariff->weight_grams / 1000), 2);
                $unitCost = round($coffeeUnit + $bagCost + $labelCost + $commissionCost, 2);

                InventoryCostLot::create([
                    'lot_code' => $lockedLot->lot_code,
                    'inventory_item_id' => $tariff->inventory_item_id,
                    'tariff_id' => $tariff->id,
                    'production_coffee_lot_id' => $lockedLot->id,
                    'received_at' => $packedAt,
                    'initial_quantity' => $qty,
                    'remaining_quantity' => $qty,
                    'coffee_cost_per_kg_mxn' => $coffeePerKg,
                    'bag_cost_mxn' => $bagCost,
                    'label_cost_mxn' => $labelCost,
                    'commission_cost_mxn' => $commissionCost,
                    'unit_cost_mxn' => $unitCost,
                    'notes' => $validated['notes'] ?? "Empaque desde Lote {$lockedLot->lot_code}",
                    'created_by_user_id' => $request->user()?->id,
                ]);

                $item = InventoryItem::lockForUpdate()->findOrFail($tariff->inventory_item_id);
                $stockBefore = (float) $item->stock_on_hand;
                $stockAfter = round($stockBefore + $qty, 3);

                $activeLots = InventoryCostLot::where('inventory_item_id', $item->id)
                    ->where('remaining_quantity', '>', 0)
                    ->get();
                $totalLotQty = (float) $activeLots->sum('remaining_quantity');
                $avgCost = $totalLotQty > 0
                    ? round((float) $activeLots->sum(fn (InventoryCostLot $l) => (float) $l->remaining_quantity * (float) $l->unit_cost_mxn) / $totalLotQty, 4)
                    : $unitCost;

                $item->update([
                    'stock_on_hand' => $stockAfter,
                    'average_unit_cost_mxn' => $avgCost,
                ]);

                $note = "[Lote {$lockedLot->lot_code}] Empaque desde lote (\${$coffeePerKg}/kg)";
                if (! empty($validated['notes'])) {
                    $note .= " · {$validated['notes']}";
                }

                InventoryMovement::create([
                    'inventory_item_id' => $item->id,
                    'movement_type' => InventoryMovementTypeEnum::PrepackBagOutput,
                    'quantity_delta' => $qty,
                    'stock_before' => $stockBefore,
                    'stock_after' => $stockAfter,
                    'unit_cost_mxn' => $unitCost,
                    'notes' => mb_substr($note, 0, 255),
                    'created_by_user_id' => $request->user()?->id,
                    'created_at' => now(),
                ]);

                $totalPackedKg += ($tariff->weight_grams * $qty) / 1000;
            }

            $beforeKg = (float) $lockedLot->remaining_weight_kg;
            if ($totalPackedKg > $beforeKg + 0.001) {
                $weightWarning = 'Se empacaron más kg de los disponibles estimados en el lote; el saldo del lote quedó en 0 kg.';
            }

            $lockedLot->update([
                'remaining_weight_kg' => max(0.0, round($beforeKg - $totalPackedKg, 3)),
            ]);

            $lockedLot->load(['createdBy:id,name', 'packedLots.tariff']);

            return ['lot' => $lockedLot, 'packed_kg' => round($totalPackedKg, 3)];
        });

        return response()->json([
            'message' => "Bolsas empacadas desde Lote {$result['lot']->lot_code} ({$result['packed_kg']} kg).",
            'lot' => $this->transformProductionLot($result['lot']),
            'packed_kg' => $result['packed_kg'],
            'weight_warning' => $weightWarning,
        ], 201);
    }

    public function destroyCoffeeLot(ProductionCoffeeLot $lot): JsonResponse
    {
        if ($lot->packedLots()->exists()) {
            return response()->json([
                'message' => 'No se puede eliminar este lote porque ya tiene bolsas empacadas ligadas a él.',
            ], 422);
        }

        $lot->delete();

        return response()->json([
            'message' => 'Lote eliminado.',
        ]);
    }

    private function transformProductionLot(ProductionCoffeeLot $lot): array
    {
        $roastedKg = (float) $lot->roasted_weight_kg;
        $remainingKg = (float) $lot->remaining_weight_kg;

        $packedLots = $lot->relationLoaded('packedLots') ? $lot->packedLots : $lot->packedLots()->with('tariff')->get();
        $packedBagsCount = 0;
        $packagingCost = 0.0;
        $totalPackedCost = 0.0;
        $projectedRevenue = 0.0;
        $packedLotIds = [];

        foreach ($packedLots as $packed) {
            $packedLotIds[] = $packed->id;
            $qty = (float) $packed->initial_quantity;
            $packedBagsCount += (int) round($qty);
            $packagingPerUnit = (float) $packed->bag_cost_mxn + (float) $packed->label_cost_mxn + (float) $packed->commission_cost_mxn;
            $packagingCost += $qty * $packagingPerUnit;
            $totalPackedCost += $qty * (float) $packed->unit_cost_mxn;

            $publicPrice = $packed->tariff && ! $packed->tariff->is_sample
                ? (float) $packed->tariff->public_price_mxn
                : 0.0;
            $projectedRevenue += $qty * $publicPrice;
        }

        $packagingCost = round($packagingCost, 2);
        $totalPackedCost = round($totalPackedCost, 2);
        $projectedRevenue = round($projectedRevenue, 2);
        $projectedProfit = round($projectedRevenue - $totalPackedCost, 2);
        $projectedMargin = $projectedRevenue > 0
            ? round(($projectedProfit / $projectedRevenue) * 100, 1)
            : 0.0;

        $soldBagsCount = 0;
        $realizedRevenue = 0.0;
        $realizedCost = 0.0;

        if (! empty($packedLotIds)) {
            $paidSaleItems = DirectSaleItem::query()
                ->whereIn('inventory_cost_lot_id', $packedLotIds)
                ->whereHas('directSale', fn ($q) => $q->where('payment_status', 'paid')->whereNull('deleted_at'))
                ->get(['quantity', 'line_total_mxn', 'line_cost_mxn']);

            $soldBagsCount = (int) $paidSaleItems->sum('quantity');
            $realizedRevenue = round((float) $paidSaleItems->sum(fn (DirectSaleItem $i) => (float) $i->line_total_mxn), 2);
            $realizedCost = round((float) $paidSaleItems->sum(fn (DirectSaleItem $i) => (float) $i->line_cost_mxn), 2);
        }

        $realizedProfit = round($realizedRevenue - $realizedCost, 2);
        $canEdit = $packedLots->isEmpty() && abs($roastedKg - $remainingKg) < 0.001;

        return [
            'id' => $lot->id,
            'lot_code' => $lot->lot_code,
            'category_label' => $lot->category_label,
            'received_at' => $lot->received_at->toDateString(),
            'green_weight_kg' => $lot->green_weight_kg !== null ? (float) $lot->green_weight_kg : null,
            'roasted_weight_kg' => $roastedKg,
            'remaining_weight_kg' => $remainingKg,
            'packed_weight_kg' => max(0.0, round($roastedKg - $remainingKg, 3)),
            'can_edit' => $canEdit,
            'business_expense_id' => $lot->business_expense_id,
            'expense_payment_method' => $lot->relationLoaded('expense') ? $lot->expense?->payment_method : null,
            'shrinkage_percent' => $lot->shrinkage_percent !== null ? (float) $lot->shrinkage_percent : null,
            'green_total_cost_mxn' => (float) $lot->green_total_cost_mxn,
            'extra_cost_mxn' => (float) $lot->extra_cost_mxn,
            'total_cost_mxn' => (float) $lot->total_cost_mxn,
            'cost_per_kg_mxn' => (float) $lot->cost_per_kg_mxn,
            'profitability' => [
                'packed_bags_count' => $packedBagsCount,
                'packaging_cost_mxn' => $packagingCost,
                'total_packed_cost_mxn' => $totalPackedCost,
                'projected_revenue_mxn' => $projectedRevenue,
                'projected_profit_mxn' => $projectedProfit,
                'projected_margin_percent' => $projectedMargin,
                'sold_bags_count' => $soldBagsCount,
                'realized_revenue_mxn' => $realizedRevenue,
                'realized_cost_mxn' => $realizedCost,
                'realized_profit_mxn' => $realizedProfit,
            ],
            'notes' => $lot->notes,
            'created_by_name' => $lot->createdBy?->name ?? 'Sistema',
            'created_at' => $lot->created_at?->toIso8601String(),
        ];
    }

    public function recordEntry(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'inventory_item_id' => ['required', 'exists:inventory_items,id'],
            'quantity' => ['required', 'numeric', 'gt:0'],
            'total_cost_mxn' => ['nullable', 'numeric', 'min:0'],
            'spent_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:255'],
            'also_record_expense' => ['nullable', 'boolean'],
            'expense_category' => ['nullable', 'in:cafe,insumos,pasajes,equipo,envios,digital,otros'],
            'payment_method' => ['nullable', 'in:cash,transfer,card'],
            'lot_code' => ['nullable', 'regex:/^\d{8}$/'],
            'coffee_cost_per_kg_mxn' => ['nullable', 'numeric', 'min:0'],
            'bag_cost_mxn' => ['nullable', 'numeric', 'min:0'],
            'label_cost_mxn' => ['nullable', 'numeric', 'min:0'],
            'commission_cost_mxn' => ['nullable', 'numeric', 'min:0'],
            'update_tariff_cost' => ['nullable', 'boolean'],
        ], [
            'lot_code.regex' => 'El lote debe tener exactamente 8 dígitos en formato ddmmaaaa (ej. 28122026).',
        ]);

        $alsoRecordExpense = (bool) ($validated['also_record_expense'] ?? false);
        $quantity = (float) $validated['quantity'];
        $spentAt = $validated['spent_at'] ?? now()->toDateString();

        $result = DB::transaction(function () use ($validated, $alsoRecordExpense, $quantity, $spentAt, $request): array {
            $item = InventoryItem::lockForUpdate()->findOrFail($validated['inventory_item_id']);
            $tariff = AdminProductTariff::where('inventory_item_id', $item->id)->first();

            $totalCostInput = isset($validated['total_cost_mxn']) ? (float) $validated['total_cost_mxn'] : null;
            $hasLotCostBreakdown = $tariff !== null && (
                array_key_exists('coffee_cost_per_kg_mxn', $validated) && $validated['coffee_cost_per_kg_mxn'] !== null
                || array_key_exists('bag_cost_mxn', $validated) && $validated['bag_cost_mxn'] !== null
                || array_key_exists('label_cost_mxn', $validated) && $validated['label_cost_mxn'] !== null
                || array_key_exists('commission_cost_mxn', $validated) && $validated['commission_cost_mxn'] !== null
            );

            $lot = null;
            if ($tariff) {
                $bagCost = isset($validated['bag_cost_mxn']) ? (float) $validated['bag_cost_mxn'] : (float) $tariff->bag_cost_mxn;
                $labelCost = isset($validated['label_cost_mxn']) ? (float) $validated['label_cost_mxn'] : (float) $tariff->label_cost_mxn;
                $commissionCost = isset($validated['commission_cost_mxn']) ? (float) $validated['commission_cost_mxn'] : (float) $tariff->commission_cost_mxn;
                $coffeePerKg = isset($validated['coffee_cost_per_kg_mxn'])
                    ? (float) $validated['coffee_cost_per_kg_mxn']
                    : $tariff->coffee_cost_per_kg;
                $coffeePerUnit = round($coffeePerKg * ($tariff->weight_grams / 1000), 2);

                if ($hasLotCostBreakdown) {
                    $unitCost = round($coffeePerUnit + $bagCost + $labelCost + $commissionCost, 2);
                    $totalCost = ($totalCostInput !== null && $totalCostInput > 0)
                        ? round($totalCostInput, 2)
                        : round($unitCost * $quantity, 2);
                } elseif ($totalCostInput !== null && $totalCostInput > 0) {
                    $totalCost = round($totalCostInput, 2);
                    $unitCost = round($totalCost / $quantity, 2);
                } else {
                    $unitCost = (float) $tariff->unit_cost_mxn;
                    $totalCost = round($unitCost * $quantity, 2);
                }

                $lotCode = trim((string) ($validated['lot_code'] ?? '')) ?: InventoryCostLot::generateLotCode($spentAt);

                $lot = InventoryCostLot::create([
                    'lot_code' => $lotCode,
                    'inventory_item_id' => $item->id,
                    'tariff_id' => $tariff->id,
                    'received_at' => $spentAt,
                    'initial_quantity' => $quantity,
                    'remaining_quantity' => $quantity,
                    'coffee_cost_per_kg_mxn' => $coffeePerKg,
                    'bag_cost_mxn' => $bagCost,
                    'label_cost_mxn' => $labelCost,
                    'commission_cost_mxn' => $commissionCost,
                    'unit_cost_mxn' => $unitCost,
                    'notes' => $validated['notes'] ?? null,
                    'created_by_user_id' => $request->user()?->id,
                ]);

                if (! empty($validated['update_tariff_cost'])) {
                    $tariff->update([
                        'coffee_cost_mxn' => $coffeePerUnit,
                        'bag_cost_mxn' => $bagCost,
                        'label_cost_mxn' => $labelCost,
                        'commission_cost_mxn' => $commissionCost,
                        'unit_cost_mxn' => $unitCost,
                    ]);
                }
            } else {
                $totalCost = round((float) ($totalCostInput ?? 0.0), 2);
                $unitCost = $totalCost > 0 ? round($totalCost / $quantity, 4) : (float) $item->average_unit_cost_mxn;
            }

            $stockBefore = (float) $item->stock_on_hand;
            $stockAfter = round($stockBefore + $quantity, 3);

            // Recalcular costo promedio ponderado con lotes activos si aplica
            $avgCost = $unitCost;
            if ($tariff) {
                $activeLots = InventoryCostLot::where('inventory_item_id', $item->id)
                    ->where('remaining_quantity', '>', 0)
                    ->get();
                $totalLotQty = (float) $activeLots->sum('remaining_quantity');
                if ($totalLotQty > 0) {
                    $weightedSum = (float) $activeLots->sum(fn (InventoryCostLot $l) => (float) $l->remaining_quantity * (float) $l->unit_cost_mxn);
                    $avgCost = round($weightedSum / $totalLotQty, 4);
                }
            }

            $item->update([
                'stock_on_hand' => $stockAfter,
                'average_unit_cost_mxn' => $avgCost,
            ]);

            $movementNote = $validated['notes'] ?? 'Entrada de inventario desde Panel Admin';
            if ($lot) {
                $movementNote = "[{$lot->lot_code}] {$movementNote}";
            }

            $movement = InventoryMovement::create([
                'inventory_item_id' => $item->id,
                'movement_type' => InventoryMovementTypeEnum::PurchaseEntry,
                'quantity_delta' => $quantity,
                'stock_before' => $stockBefore,
                'stock_after' => $stockAfter,
                'unit_cost_mxn' => $unitCost,
                'notes' => mb_substr($movementNote, 0, 255),
                'created_by_user_id' => $request->user()?->id,
                'created_at' => now(),
            ]);

            $expense = null;
            if ($alsoRecordExpense && $totalCost > 0) {
                $qtyLabel = rtrim(rtrim(number_format($quantity, 2, '.', ''), '0'), '.');
                $lotSuffix = $lot ? " [{$lot->lot_code}]" : '';
                $expense = BusinessExpense::create([
                    'spent_at' => $spentAt,
                    'entry_type' => 'expense',
                    'category' => $validated['expense_category'] ?? 'cafe',
                    'responsible_user_id' => $request->user()?->id,
                    'responsible_label' => $request->user()?->name ?? 'Admin',
                    'description' => "Compra inventario: {$item->name} (+{$qtyLabel}){$lotSuffix}",
                    'amount_mxn' => round($totalCost, 2),
                    'payment_method' => $validated['payment_method'] ?? 'transfer',
                    'inventory_movement_id' => $movement->id,
                    'notes' => $validated['notes'] ?? null,
                    'created_by_user_id' => $request->user()?->id,
                ]);
            }

            return ['item' => $item, 'movement' => $movement, 'expense' => $expense, 'lot' => $lot];
        });

        return response()->json([
            'message' => $result['expense']
                ? 'Entrada de inventario y gasto registrados correctamente.'
                : 'Entrada de inventario registrada correctamente.',
            'stock_after' => (float) $result['item']->stock_on_hand,
            'expense_created' => $result['expense'] !== null,
            'expense_id' => $result['expense']?->id,
            'lot_code' => $result['lot']?->lot_code,
            'unit_cost_mxn' => $result['lot'] ? (float) $result['lot']->unit_cost_mxn : null,
        ], 201);
    }

    public function recordAdjustment(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'inventory_item_id' => ['required', 'exists:inventory_items,id'],
            'direction' => ['required', 'in:out,in,set'],
            'quantity' => ['required', 'numeric', 'min:0'],
            'reason' => ['required', 'in:manual_adjustment,waste_shrinkage,return_restock'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $movementType = match ($validated['reason']) {
            'waste_shrinkage' => InventoryMovementTypeEnum::WasteShrinkage,
            'return_restock' => InventoryMovementTypeEnum::ReturnRestock,
            default => InventoryMovementTypeEnum::ManualAdjustment,
        };

        $item = DB::transaction(function () use ($validated, $movementType, $request): InventoryItem {
            $item = InventoryItem::lockForUpdate()->findOrFail($validated['inventory_item_id']);
            $stockBefore = (float) $item->stock_on_hand;
            $qty = (float) $validated['quantity'];

            $stockAfter = match ($validated['direction']) {
                'in' => round($stockBefore + $qty, 3),
                'out' => round($stockBefore - $qty, 3),
                'set' => round($qty, 3),
            };
            $delta = round($stockAfter - $stockBefore, 3);

            $item->update(['stock_on_hand' => $stockAfter]);

            InventoryMovement::create([
                'inventory_item_id' => $item->id,
                'movement_type' => $movementType,
                'quantity_delta' => $delta,
                'stock_before' => $stockBefore,
                'stock_after' => $stockAfter,
                'unit_cost_mxn' => $item->average_unit_cost_mxn,
                'notes' => $validated['notes'] ?? 'Ajuste manual desde Panel Admin',
                'created_by_user_id' => $request->user()?->id,
                'created_at' => now(),
            ]);

            return $item;
        });

        return response()->json([
            'message' => 'Ajuste de inventario aplicado correctamente.',
            'stock_after' => (float) $item->stock_on_hand,
        ]);
    }

    public function updateThreshold(Request $request, InventoryItem $inventoryItem): JsonResponse
    {
        $validated = $request->validate([
            'reorder_threshold' => ['required', 'numeric', 'min:0'],
        ]);

        $inventoryItem->update([
            'reorder_threshold' => round((float) $validated['reorder_threshold'], 3),
        ]);

        return response()->json([
            'message' => 'Punto de reorden actualizado.',
            'reorder_threshold' => (float) $inventoryItem->reorder_threshold,
        ]);
    }

    public function uploadItemPhoto(Request $request, InventoryItem $inventoryItem, AttachmentService $attachments): JsonResponse
    {
        if ($inventoryItem->attachmentsIn('inventory_photo')->count() >= AttachmentRules::MAX_INVENTORY_PHOTOS) {
            return response()->json([
                'message' => 'Solo puedes subir hasta ' . AttachmentRules::MAX_INVENTORY_PHOTOS . ' fotos por artículo.',
            ], 422);
        }

        $validated = $request->validate([
            'photo' => AttachmentRules::photo(),
        ]);

        $attachment = $attachments->store(
            file: $validated['photo'],
            attachable: $inventoryItem,
            collection: 'inventory_photo',
            visibility: 'private',
            uploadedByUserId: $request->user()?->id,
        );

        return response()->json([
            'message' => 'Foto agregada correctamente.',
            'photo' => [
                'id' => $attachment->id,
                'url' => $attachment->url(),
                'original_filename' => $attachment->original_filename,
                'created_at' => $attachment->created_at?->toIso8601String(),
            ],
        ], 201);
    }

    public function destroyItemPhoto(InventoryItem $inventoryItem, Attachment $attachment, AttachmentService $attachments): JsonResponse
    {
        abort_if(
            $attachment->attachable_type !== InventoryItem::class || $attachment->attachable_id !== $inventoryItem->id,
            404
        );

        $attachments->delete($attachment);

        return response()->json([
            'message' => 'Foto eliminada.',
        ]);
    }
}
