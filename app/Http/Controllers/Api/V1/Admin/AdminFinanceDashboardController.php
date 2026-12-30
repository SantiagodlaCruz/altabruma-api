<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\OrderStatusEnum;
use App\Enums\PaymentStatusEnum;
use App\Http\Controllers\Controller;
use App\Models\BusinessExpense;
use App\Models\CashRegisterCut;
use App\Models\DirectSale;
use App\Models\Order;
use App\Models\Shipment;
use App\Services\Finance\AdminFinanceService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminFinanceDashboardController extends Controller
{
    public function __construct(
        protected AdminFinanceService $financeService
    ) {}

    public function dashboard(Request $request): JsonResponse
    {
        $period = $this->financeService->resolvePeriod(
            periodKey: $request->query('period', 'all'),
            from: $request->query('from'),
            to: $request->query('to'),
        );

        $userId = $request->filled('user_id') ? $request->integer('user_id') : null;

        return response()->json(
            $this->financeService->buildDashboardData(
                start: $period['start'],
                end: $period['end'],
                periodKey: $period['key'],
                periodLabel: $period['label'],
                userId: $userId,
            )
        );
    }

    public function onlineSales(Request $request): JsonResponse
    {
        $period = $this->financeService->resolvePeriod(
            periodKey: $request->query('period', 'all'),
            from: $request->query('from'),
            to: $request->query('to'),
        );

        $query = Order::query()
            ->with(['user:id,name,email', 'items', 'payments', 'shipments'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($period['start']) {
            $startStr = $period['start']->toDateTimeString();
            $query->whereRaw('COALESCE(paid_at, created_at) >= ?', [$startStr]);
        }

        if ($period['end']) {
            $endStr = $period['end']->toDateTimeString();
            $query->whereRaw('COALESCE(paid_at, created_at) <= ?', [$endStr]);
        }

        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $like = '%' . $search . '%';
            $query->where(function ($sub) use ($like) {
                $sub->where('order_number', 'like', $like)
                    ->orWhere('guest_name', 'like', $like)
                    ->orWhere('guest_email', 'like', $like)
                    ->orWhereHas('user', function ($uq) use ($like) {
                        $uq->where('name', 'like', $like)
                            ->orWhere('email', 'like', $like);
                    });
            });
        }

        $paymentState = (string) $request->query('payment_state', 'all');
        if ($paymentState === 'paid') {
            $query->whereNotNull('paid_at')
                ->whereNotIn('status', [OrderStatusEnum::Cancelled->value, OrderStatusEnum::Refunded->value]);
        } elseif ($paymentState === 'pending') {
            $query->whereNull('paid_at')
                ->whereNotIn('status', [OrderStatusEnum::Cancelled->value, OrderStatusEnum::Refunded->value]);
        } elseif ($paymentState === 'cancelled') {
            $query->whereIn('status', [OrderStatusEnum::Cancelled->value, OrderStatusEnum::Refunded->value]);
        }

        $paymentMethod = (string) $request->query('payment_method', 'all');
        if (in_array($paymentMethod, ['card', 'spei_transfer'], true)) {
            $query->whereHas('payments', function ($pq) use ($paymentMethod) {
                $pq->where('payment_method_type', $paymentMethod);
            });
        }

        $summaryOrders = (clone $query)->with(['payments', 'shipments'])->get([
            'id',
            'status',
            'paid_at',
            'subtotal_mxn',
            'discount_total_mxn',
            'items_tax_total_mxn',
            'shipping_total_mxn',
            'shipping_tax_mxn',
            'grand_total_mxn',
        ]);
        $paidOrders = $summaryOrders->filter(
            fn (Order $o) => $o->paid_at !== null
                && ! in_array($o->status, [OrderStatusEnum::Cancelled, OrderStatusEnum::Refunded], true)
        );
        $pendingOrders = $summaryOrders->filter(
            fn (Order $o) => $o->paid_at === null
                && ! in_array($o->status, [OrderStatusEnum::Cancelled, OrderStatusEnum::Refunded], true)
        );

        $paidTotal = round((float) $paidOrders->sum(fn (Order $o) => (float) $o->grand_total_mxn), 2);
        $pendingTotal = round((float) $pendingOrders->sum(fn (Order $o) => (float) $o->grand_total_mxn), 2);
        $paidCount = $paidOrders->count();

        $coffeeRevenueTotal = round(
            (float) $paidOrders->sum(
                fn (Order $o): float => (float) $o->subtotal_mxn - (float) $o->discount_total_mxn + (float) $o->items_tax_total_mxn
            ),
            2
        );
        $shippingRevenueTotal = round(
            (float) $paidOrders->sum(
                fn (Order $o): float => (float) $o->shipping_total_mxn + (float) $o->shipping_tax_mxn
            ),
            2
        );
        $gatewayFeesTotal = 0.0;
        $shippingLabelsCostTotal = 0.0;
        foreach ($paidOrders as $po) {
            foreach ($po->payments->where('status', PaymentStatusEnum::Succeeded) as $p) {
                $gatewayFeesTotal += (float) $p->gateway_fee_mxn + (float) $p->gateway_fee_vat_mxn;
            }
            foreach ($po->shipments as $sh) {
                if ($sh->actual_label_cost_mxn !== null) {
                    $shippingLabelsCostTotal += (float) $sh->actual_label_cost_mxn;
                }
            }
        }
        $gatewayFeesTotal = round($gatewayFeesTotal, 2);
        $shippingLabelsCostTotal = round($shippingLabelsCostTotal, 2);
        $netAfterFeesAndShipping = round($paidTotal - $gatewayFeesTotal - $shippingLabelsCostTotal, 2);

        $perPage = max(10, min(50, $request->integer('per_page', 20)));
        $paginator = $query->paginate($perPage);

        $sales = $paginator->getCollection()->map(function (Order $order): array {
            $latestPayment = $order->payments->sortByDesc('id')->first();
            $methodType = $latestPayment?->payment_method_type?->value ?? (string) ($latestPayment?->payment_method_type ?? '');
            $methodLabel = match ($methodType) {
                'card' => 'Tarjeta',
                'spei_transfer' => 'Transferencia SPEI',
                'cash_voucher' => 'Efectivo',
                'wallet' => 'Billetera digital',
                default => '—',
            };

            $isCancelled = in_array($order->status, [OrderStatusEnum::Cancelled, OrderStatusEnum::Refunded], true);
            $isPaid = $order->paid_at !== null && ! $isCancelled;

            $coffeeRevenue = round(
                (float) $order->subtotal_mxn - (float) $order->discount_total_mxn + (float) $order->items_tax_total_mxn,
                2
            );
            $shippingWithTax = round((float) $order->shipping_total_mxn + (float) $order->shipping_tax_mxn, 2);
            $gatewayFee = round(
                (float) $order->payments
                    ->where('status', PaymentStatusEnum::Succeeded)
                    ->sum(fn ($p): float => (float) $p->gateway_fee_mxn + (float) $p->gateway_fee_vat_mxn),
                2
            );
            $hasLabelCost = $order->shipments->contains(fn (Shipment $s): bool => $s->actual_label_cost_mxn !== null);
            $labelCost = $hasLabelCost
                ? round((float) $order->shipments->sum(fn (Shipment $s): float => (float) ($s->actual_label_cost_mxn ?? 0)), 2)
                : null;
            $netAfterFees = round((float) $order->grand_total_mxn - $gatewayFee - ($labelCost ?? 0.0), 2);

            return [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'public_tracking_token' => $order->public_tracking_token,
                'created_at' => $order->created_at?->toIso8601String(),
                'paid_at' => $order->paid_at?->toIso8601String(),
                'status' => $order->status->value,
                'status_label' => $order->status->label(),
                'is_guest_order' => (bool) $order->is_guest_order,
                'customer_name' => $order->user?->name ?: ($order->guest_name ?: 'Cliente'),
                'customer_email' => $order->user?->email ?: $order->guest_email,
                'payment_method' => $methodType !== '' ? $methodType : null,
                'payment_method_label' => $methodLabel,
                'payment_status' => $isCancelled ? 'cancelled' : ($isPaid ? 'paid' : 'pending'),
                'is_paid' => $isPaid,
                'subtotal_mxn' => (float) $order->subtotal_mxn,
                'coffee_revenue_mxn' => $coffeeRevenue,
                'shipping_mxn' => (float) $order->shipping_total_mxn,
                'shipping_with_tax_mxn' => $shippingWithTax,
                'tax_mxn' => round((float) $order->items_tax_total_mxn + (float) $order->shipping_tax_mxn, 2),
                'discount_mxn' => (float) $order->discount_total_mxn,
                'gateway_fee_mxn' => $gatewayFee,
                'label_cost_mxn' => $labelCost,
                'net_after_fees_mxn' => $netAfterFees,
                'grand_total_mxn' => (float) $order->grand_total_mxn,
                'has_subscription' => $order->items->contains(fn ($i) => (bool) $i->is_subscription),
                'units_count' => (int) $order->items->sum('quantity'),
                'items' => $order->items->map(fn ($item): array => [
                    'product_name' => (string) $item->product_name_snapshot,
                    'variant_name' => (string) $item->variant_label_snapshot,
                    'quantity' => (int) $item->quantity,
                    'unit_price_mxn' => (float) $item->unit_price_mxn,
                    'line_total_mxn' => (float) $item->line_total_mxn,
                ])->values()->all(),
            ];
        })->values();

        return response()->json([
            'sales' => $sales,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'summary' => [
                'orders_count' => $summaryOrders->count(),
                'paid_count' => $paidCount,
                'paid_total_mxn' => $paidTotal,
                'coffee_revenue_mxn' => $coffeeRevenueTotal,
                'shipping_revenue_mxn' => $shippingRevenueTotal,
                'gateway_fees_mxn' => $gatewayFeesTotal,
                'shipping_labels_cost_mxn' => $shippingLabelsCostTotal,
                'net_after_fees_and_shipping_mxn' => $netAfterFeesAndShipping,
                'pending_count' => $pendingOrders->count(),
                'pending_total_mxn' => $pendingTotal,
                'avg_ticket_mxn' => $paidCount > 0 ? round($paidTotal / $paidCount, 2) : 0.0,
            ],
        ]);
    }

    public function updateOpeningBalance(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'amount_mxn' => ['nullable', 'numeric', 'min:0'],
            'bank_amount_mxn' => ['nullable', 'numeric', 'min:0'],
            'cash_amount_mxn' => ['nullable', 'numeric', 'min:0'],
            'effective_date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        if (
            ! array_key_exists('amount_mxn', $validated)
            && ! array_key_exists('bank_amount_mxn', $validated)
            && ! array_key_exists('cash_amount_mxn', $validated)
        ) {
            return response()->json([
                'message' => 'Debes indicar al menos un monto inicial (Banco o Efectivo).',
            ], 422);
        }

        $config = $this->financeService->updateOpeningBalance(
            amountMxn: isset($validated['amount_mxn']) ? (float) $validated['amount_mxn'] : null,
            effectiveDate: $validated['effective_date'],
            notes: $validated['notes'] ?? null,
            userId: (int) $request->user()->id,
            bankAmountMxn: isset($validated['bank_amount_mxn']) ? (float) $validated['bank_amount_mxn'] : null,
            cashAmountMxn: isset($validated['cash_amount_mxn']) ? (float) $validated['cash_amount_mxn'] : null,
        );

        return response()->json([
            'message' => 'Saldo inicial del negocio actualizado correctamente.',
            'opening_balance' => $config,
        ]);
    }

    public function cashCuts(): JsonResponse
    {
        $cuts = CashRegisterCut::with('closedBy:id,name')
            ->orderByDesc('period_end')
            ->orderByDesc('id')
            ->limit(60)
            ->get()
            ->map(fn (CashRegisterCut $cut) => $this->transformCut($cut));

        return response()->json([
            'opening_balance' => $this->financeService->getOpeningBalanceConfig(),
            'cuts' => $cuts,
        ]);
    }

    public function previewCashCut(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'after_or_equal:period_start'],
            'opening_balance_mxn' => ['nullable', 'numeric', 'min:0'],
        ]);

        $override = array_key_exists('opening_balance_mxn', $validated) && $validated['opening_balance_mxn'] !== null
            ? (float) $validated['opening_balance_mxn']
            : null;

        $preview = $this->financeService->previewCashCut(
            periodStart: Carbon::parse($validated['period_start']),
            periodEnd: Carbon::parse($validated['period_end']),
            overrideOpeningBalance: $override,
        );

        return response()->json(['preview' => $preview]);
    }

    public function storeCashCut(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'cut_type' => ['required', 'in:weekly,monthly,custom'],
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'after_or_equal:period_start'],
            'opening_balance_mxn' => ['nullable', 'numeric', 'min:0'],
            'actual_counted_mxn' => ['required', 'numeric'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $override = array_key_exists('opening_balance_mxn', $validated) && $validated['opening_balance_mxn'] !== null
            ? (float) $validated['opening_balance_mxn']
            : null;

        $preview = $this->financeService->previewCashCut(
            periodStart: Carbon::parse($validated['period_start']),
            periodEnd: Carbon::parse($validated['period_end']),
            overrideOpeningBalance: $override,
        );

        $actual = round((float) $validated['actual_counted_mxn'], 2);
        $diff = round($actual - $preview['expected_balance_mxn'], 2);

        $status = 'balanced';
        if ($diff >= 0.01) {
            $status = 'surplus';
        } elseif ($diff <= -0.01) {
            $status = 'shortage';
        }

        $cut = CashRegisterCut::create([
            'cut_number' => CashRegisterCut::generateCutNumber((int) Carbon::parse($validated['period_end'])->format('Y')),
            'cut_type' => $validated['cut_type'],
            'period_start' => $validated['period_start'],
            'period_end' => $validated['period_end'],
            'opening_balance_mxn' => $preview['opening_balance_mxn'],
            'online_revenue_mxn' => $preview['online_revenue_mxn'],
            'direct_sales_revenue_mxn' => $preview['direct_sales_revenue_mxn'],
            'capital_contributions_mxn' => $preview['capital_contributions_mxn'],
            'total_expenses_mxn' => $preview['total_expenses_mxn'],
            'withdrawals_mxn' => $preview['withdrawals_mxn'],
            'expected_balance_mxn' => $preview['expected_balance_mxn'],
            'actual_counted_mxn' => $actual,
            'difference_mxn' => $diff,
            'status' => $status,
            'notes' => $validated['notes'] ?? null,
            'closed_by_user_id' => $request->user()?->id,
        ]);

        $cut->load('closedBy:id,name');

        return response()->json([
            'message' => 'Corte de caja registrado correctamente.',
            'cut' => $this->transformCut($cut),
        ], 201);
    }

    public function destroyCashCut(CashRegisterCut $cashCut): JsonResponse
    {
        $cashCut->delete();

        return response()->json([
            'message' => 'Corte de caja eliminado.',
        ]);
    }

    public function exportCsv(Request $request): StreamedResponse
    {
        $period = $this->financeService->resolvePeriod(
            periodKey: $request->query('period', 'all'),
            from: $request->query('from'),
            to: $request->query('to'),
        );
        $userId = $request->filled('user_id') ? $request->integer('user_id') : null;

        $flow = $this->financeService->calculatePeriodCashFlow($period['start'], $period['end'], $userId);
        $filename = 'altabruma-finanzas-' . now()->format('Y-m-d') . '.csv';

        return response()->streamDownload(function () use ($flow, $period): void {
            $out = fopen('php://output', 'w');
            // UTF-8 BOM para Excel en español
            fwrite($out, "\xEF\xBB\xBF");

            fputcsv($out, ['ALTABRUMA - Reporte Financiero Consolidado']);
            fputcsv($out, ['Periodo', $period['label'], $period['start']?->toDateString() ?? 'Inicio', $period['end']?->toDateString() ?? 'Hoy']);
            fputcsv($out, []);
            fputcsv($out, ['RESUMEN']);
            fputcsv($out, ['Ingresos Tienda Online Bruto (MXN)', $flow['online_revenue_mxn']]);
            fputcsv($out, ['Ventas de Café Online (MXN)', $flow['online_products_revenue_mxn']]);
            fputcsv($out, ['Envíos Cobrados Online c/IVA (MXN)', $flow['online_shipping_revenue_mxn']]);
            fputcsv($out, ['Comisiones Stripe c/IVA (MXN)', $flow['online_gateway_fees_mxn']]);
            fputcsv($out, ['Costo Real de Guías / Envíos (MXN)', $flow['effective_shipping_cost_mxn']]);
            fputcsv($out, ['Balance Neto de Envíos (MXN)', $flow['shipping_net_balance_mxn']]);
            fputcsv($out, ['Ingresos Venta Directa Pagada (MXN)', $flow['direct_sales_revenue_mxn']]);
            fputcsv($out, ['Total Ingresos Pagados (MXN)', $flow['total_revenue_paid_mxn']]);
            fputcsv($out, ['Por Cobrar Venta Directa (MXN)', $flow['pending_payments_mxn']]);
            fputcsv($out, ['Gastos Operativos (MXN)', $flow['total_expenses_mxn']]);
            fputcsv($out, ['Aportes de Capital (MXN)', $flow['capital_contributions_mxn']]);
            fputcsv($out, ['Retiros (MXN)', $flow['withdrawals_mxn']]);
            fputcsv($out, ['Utilidad Neta (MXN)', $flow['net_profit_mxn']]);
            fputcsv($out, []);

            fputcsv($out, ['MOVIMIENTOS DETALLADOS']);
            fputcsv($out, ['Tipo', 'Folio', 'Fecha', 'Canal/Categoria', 'Cliente/Descripcion', 'Estado Pago', 'Metodo', 'Monto (MXN)', 'Responsable']);

            foreach ($flow['online_orders'] as $order) {
                fputcsv($out, [
                    'Venta Online',
                    $order->order_number,
                    $order->paid_at?->toDateString() ?? $order->created_at?->toDateString(),
                    'Tienda Online',
                    $order->guest_name ?: ($order->user?->name ?? 'Cliente'),
                    'Pagado',
                    'Online',
                    (float) $order->grand_total_mxn,
                    'Sistema',
                ]);
            }

            foreach ($flow['direct_sales'] as $sale) {
                fputcsv($out, [
                    'Venta Directa',
                    $sale->sale_number,
                    $sale->sold_at->toDateString(),
                    DirectSale::PRICING_TIERS[$sale->pricing_tier] ?? $sale->pricing_tier,
                    $sale->customer_name,
                    DirectSale::PAYMENT_STATUSES[$sale->payment_status] ?? $sale->payment_status,
                    DirectSale::PAYMENT_METHODS[$sale->payment_method] ?? $sale->payment_method,
                    (float) $sale->subtotal_mxn,
                    $sale->registeredBy?->name ?? 'Admin',
                ]);
            }

            foreach ($flow['expenses'] as $expense) {
                fputcsv($out, [
                    BusinessExpense::ENTRY_TYPES[$expense->entry_type] ?? $expense->entry_type,
                    'EXP-' . $expense->id,
                    $expense->spent_at->toDateString(),
                    BusinessExpense::CATEGORIES[$expense->category] ?? $expense->category,
                    $expense->description,
                    'Aplicado',
                    BusinessExpense::PAYMENT_METHODS[$expense->payment_method] ?? $expense->payment_method,
                    (float) $expense->amount_mxn,
                    $expense->responsible_label,
                ]);
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function transformCut(CashRegisterCut $cut): array
    {
        return [
            'id' => $cut->id,
            'cut_number' => $cut->cut_number,
            'cut_type' => $cut->cut_type,
            'cut_type_label' => CashRegisterCut::CUT_TYPES[$cut->cut_type] ?? $cut->cut_type,
            'period_start' => $cut->period_start->toDateString(),
            'period_end' => $cut->period_end->toDateString(),
            'opening_balance_mxn' => (float) $cut->opening_balance_mxn,
            'online_revenue_mxn' => (float) $cut->online_revenue_mxn,
            'direct_sales_revenue_mxn' => (float) $cut->direct_sales_revenue_mxn,
            'capital_contributions_mxn' => (float) $cut->capital_contributions_mxn,
            'total_expenses_mxn' => (float) $cut->total_expenses_mxn,
            'withdrawals_mxn' => (float) $cut->withdrawals_mxn,
            'expected_balance_mxn' => (float) $cut->expected_balance_mxn,
            'actual_counted_mxn' => (float) $cut->actual_counted_mxn,
            'difference_mxn' => (float) $cut->difference_mxn,
            'status' => $cut->status,
            'status_label' => CashRegisterCut::STATUS_LABELS[$cut->status] ?? $cut->status,
            'notes' => $cut->notes,
            'closed_by_name' => $cut->closedBy?->name,
            'created_at' => $cut->created_at?->toIso8601String(),
        ];
    }
}
