<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Enums\OrderStatusEnum;
use App\Enums\PaymentStatusEnum;
use App\Models\AdminProductTariff;
use App\Models\BusinessExpense;
use App\Models\CashRegisterCut;
use App\Models\DirectSale;
use App\Models\Order;
use App\Models\OrderSetting;
use App\Models\Payment;
use App\Models\Shipment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class AdminFinanceService
{
    public const OPENING_BALANCE_KEY = 'finance_opening_cash_balance';

    public function getOpeningBalanceConfig(): array
    {
        $setting = OrderSetting::with('updatedBy:id,name')
            ->where('setting_key', self::OPENING_BALANCE_KEY)
            ->first();
        $value = $setting?->setting_value ?? [];

        $hasSplit = array_key_exists('bank_amount_mxn', $value) || array_key_exists('cash_amount_mxn', $value);
        $bankAmount = $hasSplit
            ? round((float) ($value['bank_amount_mxn'] ?? 0.00), 2)
            : round((float) ($value['amount_mxn'] ?? 0.00), 2);
        $cashAmount = $hasSplit
            ? round((float) ($value['cash_amount_mxn'] ?? 0.00), 2)
            : 0.00;
        $totalAmount = round($bankAmount + $cashAmount, 2);

        return [
            'is_configured' => $setting?->updated_by_user_id !== null,
            'amount_mxn' => $totalAmount,
            'bank_amount_mxn' => $bankAmount,
            'cash_amount_mxn' => $cashAmount,
            'effective_date' => $value['effective_date'] ?? now()->toDateString(),
            'notes' => $value['notes'] ?? 'Saldo inicial del negocio',
            'updated_at' => $setting?->updated_at?->toIso8601String(),
            'updated_by_name' => $setting?->updatedBy?->name,
        ];
    }

    public function updateOpeningBalance(
        ?float $amountMxn,
        string $effectiveDate,
        ?string $notes,
        int $userId,
        ?float $bankAmountMxn = null,
        ?float $cashAmountMxn = null,
    ): array {
        if ($bankAmountMxn !== null || $cashAmountMxn !== null) {
            $bank = round((float) ($bankAmountMxn ?? 0.00), 2);
            $cash = round((float) ($cashAmountMxn ?? 0.00), 2);
            $total = round($bank + $cash, 2);
        } else {
            $total = round((float) ($amountMxn ?? 0.00), 2);
            $bank = $total;
            $cash = 0.00;
        }

        $setting = OrderSetting::updateOrCreate(
            ['setting_key' => self::OPENING_BALANCE_KEY],
            [
                'setting_value' => [
                    'amount_mxn' => $total,
                    'bank_amount_mxn' => $bank,
                    'cash_amount_mxn' => $cash,
                    'effective_date' => $effectiveDate,
                    'notes' => $notes ?: 'Saldo inicial del negocio',
                ],
                'description' => 'Saldo manual inicial del negocio (Banco + Efectivo) para fondo disponible y cierres.',
                'updated_by_user_id' => $userId,
            ]
        );

        $setting->load('updatedBy');

        return $this->getOpeningBalanceConfig();
    }

    /**
     * @return array{start: ?Carbon, end: ?Carbon, label: string, key: string}
     */
    public function resolvePeriod(?string $periodKey, ?string $from = null, ?string $to = null): array
    {
        $key = $periodKey ?: 'all';

        return match ($key) {
            'this_week' => [
                'key' => 'this_week',
                'label' => 'Esta Semana',
                'start' => now()->startOfWeek()->startOfDay(),
                'end' => now()->endOfWeek()->endOfDay(),
            ],
            'this_month' => [
                'key' => 'this_month',
                'label' => 'Este Mes',
                'start' => now()->startOfMonth()->startOfDay(),
                'end' => now()->endOfMonth()->endOfDay(),
            ],
            'last_month' => [
                'key' => 'last_month',
                'label' => 'Mes Pasado',
                'start' => now()->subMonthNoOverflow()->startOfMonth()->startOfDay(),
                'end' => now()->subMonthNoOverflow()->endOfMonth()->endOfDay(),
            ],
            'custom' => [
                'key' => 'custom',
                'label' => 'Personalizado',
                'start' => $from ? Carbon::parse($from)->startOfDay() : null,
                'end' => $to ? Carbon::parse($to)->endOfDay() : null,
            ],
            default => [
                'key' => 'all',
                'label' => 'Histórico Completo',
                'start' => null,
                'end' => null,
            ],
        };
    }

    /**
     * @return Collection<int, Order>
     */
    public function getPaidOnlineOrders(?Carbon $start, ?Carbon $end): Collection
    {
        $query = Order::query()
            ->with(['items', 'user:id,name', 'payments', 'shipments'])
            ->whereNotNull('paid_at')
            ->whereNotIn('status', [
                OrderStatusEnum::Cancelled->value,
                OrderStatusEnum::Refunded->value,
            ]);

        if ($start) {
            $query->where('paid_at', '>=', $start);
        }
        if ($end) {
            $query->where('paid_at', '<=', $end);
        }

        return $query->orderByDesc('paid_at')->get();
    }

    /**
     * @return Collection<int, DirectSale>
     */
    public function getDirectSalesInRange(?Carbon $start, ?Carbon $end, ?int $userId = null): Collection
    {
        $query = DirectSale::query()
            ->with(['items', 'registeredBy'])
            ->orderByDesc('sold_at')
            ->orderByDesc('id');

        if ($userId) {
            $query->where('registered_by_user_id', $userId);
        }

        return $query->get()->filter(function (DirectSale $sale) use ($start, $end): bool {
            $effectiveDate = $sale->payment_status === 'paid' && $sale->paid_at
                ? $sale->paid_at->copy()->startOfDay()
                : $sale->sold_at->copy()->startOfDay();

            if ($start && $effectiveDate->lt($start)) {
                return false;
            }
            if ($end && $effectiveDate->gt($end)) {
                return false;
            }

            return true;
        })->values();
    }

    /**
     * @return Collection<int, BusinessExpense>
     */
    public function getExpensesInRange(?Carbon $start, ?Carbon $end, ?int $userId = null): Collection
    {
        $query = BusinessExpense::query()
            ->with(['responsibleUser', 'createdBy'])
            ->orderByDesc('spent_at')
            ->orderByDesc('id');

        if ($start) {
            $query->whereDate('spent_at', '>=', $start->toDateString());
        }
        if ($end) {
            $query->whereDate('spent_at', '<=', $end->toDateString());
        }
        if ($userId) {
            $query->where(function ($sub) use ($userId) {
                $sub->where('created_by_user_id', $userId)
                    ->orWhere('responsible_user_id', $userId);
            });
        }

        return $query->get();
    }

    public function calculatePeriodCashFlow(?Carbon $start, ?Carbon $end, ?int $userId = null): array
    {
        $onlineOrders = $userId ? collect() : $this->getPaidOnlineOrders($start, $end);
        $directSales = $this->getDirectSalesInRange($start, $end, $userId);
        $expenses = $this->getExpensesInRange($start, $end, $userId);

        $onlineRevenue = round((float) $onlineOrders->sum(fn (Order $o) => (float) $o->grand_total_mxn), 2);
        $onlineProductsRevenue = round(
            (float) $onlineOrders->sum(fn (Order $o): float => $o->productsRevenueMxn()),
            2
        );
        $onlineShippingBase = round(
            (float) $onlineOrders->sum(fn (Order $o): float => $o->shippingNetBaseMxn()),
            2
        );
        $onlineShippingTax = round(
            (float) $onlineOrders->sum(fn (Order $o): float => (float) $o->shipping_tax_mxn),
            2
        );
        $onlineShippingRevenue = round(
            (float) $onlineOrders->sum(fn (Order $o): float => $o->shippingRevenueMxn()),
            2
        );

        $onlineGatewayFeeBase = 0.0;
        $onlineGatewayFeeVat = 0.0;
        $shipmentsLabelCost = 0.0;

        foreach ($onlineOrders as $order) {
            foreach ($order->payments->where('status', PaymentStatusEnum::Succeeded) as $payment) {
                $onlineGatewayFeeBase += (float) $payment->gateway_fee_mxn;
                $onlineGatewayFeeVat += (float) $payment->gateway_fee_vat_mxn;
            }
            foreach ($order->shipments as $shipment) {
                if ($shipment->actual_label_cost_mxn !== null) {
                    $shipmentsLabelCost += (float) $shipment->actual_label_cost_mxn;
                }
            }
        }

        $onlineGatewayFeeBase = round($onlineGatewayFeeBase, 2);
        $onlineGatewayFeeVat = round($onlineGatewayFeeVat, 2);
        $onlineGatewayFees = round($onlineGatewayFeeBase + $onlineGatewayFeeVat, 2);
        $onlineNetReceived = round($onlineRevenue - $onlineGatewayFees, 2);
        $shipmentsLabelCost = round($shipmentsLabelCost, 2);

        $paidDirectSales = $directSales->where('payment_status', 'paid');
        $pendingDirectSales = $directSales->where('payment_status', 'pending');

        $directRevenuePaid = round((float) $paidDirectSales->sum(fn (DirectSale $s) => (float) $s->subtotal_mxn), 2);
        $directCostPaid = round((float) $paidDirectSales->sum(fn (DirectSale $s) => (float) $s->total_cost_mxn), 2);
        $pendingPayments = round((float) $pendingDirectSales->sum(fn (DirectSale $s) => (float) $s->subtotal_mxn), 2);

        $operatingExpenses = round(
            (float) $expenses->where('entry_type', 'expense')->sum(fn (BusinessExpense $e) => (float) $e->amount_mxn),
            2
        );
        $shippingExpenses = round(
            (float) $expenses
                ->where('entry_type', 'expense')
                ->where('category', 'envios')
                ->sum(fn (BusinessExpense $e) => (float) $e->amount_mxn),
            2
        );
        $effectiveShippingCost = round(max($shippingExpenses, $shipmentsLabelCost), 2);
        $shippingNetBalance = round($onlineShippingRevenue - $effectiveShippingCost, 2);

        $capitalContributions = round(
            (float) $expenses->where('entry_type', 'capital_contribution')->sum(fn (BusinessExpense $e) => (float) $e->amount_mxn),
            2
        );
        $withdrawals = round(
            (float) $expenses->where('entry_type', 'withdrawal')->sum(fn (BusinessExpense $e) => (float) $e->amount_mxn),
            2
        );

        $totalRevenuePaid = round($onlineRevenue + $directRevenuePaid, 2);
        $netProfit = round($totalRevenuePaid - $operatingExpenses - $onlineGatewayFees, 2);
        $profitMargin = $totalRevenuePaid > 0 ? round(($netProfit / $totalRevenuePaid) * 100, 1) : 0.0;

        // Desglose por ubicación del dinero: Banco / Digital (Online neto tras Stripe, transfer, card) vs. Efectivo
        $bankDirectInflows = (float) $paidDirectSales
            ->whereIn('payment_method', ['transfer', 'card'])
            ->sum(fn (DirectSale $s) => (float) $s->subtotal_mxn);
        $cashDirectInflows = (float) $paidDirectSales
            ->where('payment_method', 'cash')
            ->sum(fn (DirectSale $s) => (float) $s->subtotal_mxn);

        $bankCapital = (float) $expenses
            ->where('entry_type', 'capital_contribution')
            ->whereIn('payment_method', ['transfer', 'card'])
            ->sum(fn (BusinessExpense $e) => (float) $e->amount_mxn);
        $cashCapital = (float) $expenses
            ->where('entry_type', 'capital_contribution')
            ->where('payment_method', 'cash')
            ->sum(fn (BusinessExpense $e) => (float) $e->amount_mxn);

        $bankOutflows = (float) $expenses
            ->whereIn('entry_type', ['expense', 'withdrawal'])
            ->whereIn('payment_method', ['transfer', 'card'])
            ->sum(fn (BusinessExpense $e) => (float) $e->amount_mxn);
        $cashOutflows = (float) $expenses
            ->whereIn('entry_type', ['expense', 'withdrawal'])
            ->where('payment_method', 'cash')
            ->sum(fn (BusinessExpense $e) => (float) $e->amount_mxn);

        $bankInflows = round($onlineNetReceived + $bankDirectInflows + $bankCapital, 2);
        $cashInflows = round($cashDirectInflows + $cashCapital, 2);
        $bankOutflows = round($bankOutflows, 2);
        $cashOutflows = round($cashOutflows, 2);

        return [
            'online_orders' => $onlineOrders,
            'direct_sales' => $directSales,
            'expenses' => $expenses,
            'online_revenue_mxn' => $onlineRevenue,
            'online_products_revenue_mxn' => $onlineProductsRevenue,
            'online_shipping_base_mxn' => $onlineShippingBase,
            'online_shipping_tax_mxn' => $onlineShippingTax,
            'online_shipping_revenue_mxn' => $onlineShippingRevenue,
            'online_gateway_fee_base_mxn' => $onlineGatewayFeeBase,
            'online_gateway_fee_vat_mxn' => $onlineGatewayFeeVat,
            'online_gateway_fees_mxn' => $onlineGatewayFees,
            'online_net_received_mxn' => $onlineNetReceived,
            'shipping_expenses_mxn' => $shippingExpenses,
            'shipments_label_cost_mxn' => $shipmentsLabelCost,
            'effective_shipping_cost_mxn' => $effectiveShippingCost,
            'shipping_net_balance_mxn' => $shippingNetBalance,
            'online_orders_count' => $onlineOrders->count(),
            'direct_sales_revenue_mxn' => $directRevenuePaid,
            'direct_sales_cost_mxn' => $directCostPaid,
            'direct_sales_paid_count' => $paidDirectSales->count(),
            'pending_payments_mxn' => $pendingPayments,
            'pending_payments_count' => $pendingDirectSales->count(),
            'pending_deliveries_count' => $directSales->where('delivery_status', 'pending')->count(),
            'total_revenue_paid_mxn' => $totalRevenuePaid,
            'total_expenses_mxn' => $operatingExpenses,
            'capital_contributions_mxn' => $capitalContributions,
            'withdrawals_mxn' => $withdrawals,
            'net_profit_mxn' => $netProfit,
            'profit_margin_percent' => $profitMargin,
            'bank_inflows_mxn' => $bankInflows,
            'bank_outflows_mxn' => $bankOutflows,
            'bank_net_mxn' => round($bankInflows - $bankOutflows, 2),
            'cash_inflows_mxn' => $cashInflows,
            'cash_outflows_mxn' => $cashOutflows,
            'cash_net_mxn' => round($cashInflows - $cashOutflows, 2),
        ];
    }

    public function previewCashCut(Carbon $periodStart, Carbon $periodEnd, ?float $overrideOpeningBalance = null): array
    {
        $openingConfig = $this->getOpeningBalanceConfig();
        $previousCut = CashRegisterCut::query()
            ->whereDate('period_end', '<', $periodStart->toDateString())
            ->orderByDesc('period_end')
            ->orderByDesc('id')
            ->first();

        $openingBalance = $overrideOpeningBalance !== null
            ? round($overrideOpeningBalance, 2)
            : ($previousCut
                ? round((float) $previousCut->actual_counted_mxn, 2)
                : round((float) $openingConfig['amount_mxn'], 2));

        $openingSource = $overrideOpeningBalance !== null
            ? 'manual_override'
            : ($previousCut ? 'previous_cut' : 'opening_config');

        $flow = $this->calculatePeriodCashFlow(
            $periodStart->copy()->startOfDay(),
            $periodEnd->copy()->endOfDay()
        );

        $expectedBalance = round(
            $openingBalance
            + $flow['online_revenue_mxn']
            + $flow['direct_sales_revenue_mxn']
            + $flow['capital_contributions_mxn']
            - $flow['total_expenses_mxn']
            - $flow['online_gateway_fees_mxn']
            - $flow['withdrawals_mxn'],
            2
        );

        return [
            'period_start' => $periodStart->toDateString(),
            'period_end' => $periodEnd->toDateString(),
            'opening_balance_mxn' => $openingBalance,
            'opening_source' => $openingSource,
            'previous_cut_number' => $previousCut?->cut_number,
            'online_revenue_mxn' => $flow['online_revenue_mxn'],
            'online_net_received_mxn' => $flow['online_net_received_mxn'],
            'gateway_fees_mxn' => $flow['online_gateway_fees_mxn'],
            'direct_sales_revenue_mxn' => $flow['direct_sales_revenue_mxn'],
            'capital_contributions_mxn' => $flow['capital_contributions_mxn'],
            'total_expenses_mxn' => $flow['total_expenses_mxn'],
            'withdrawals_mxn' => $flow['withdrawals_mxn'],
            'expected_balance_mxn' => $expectedBalance,
            'bank_net_mxn' => $flow['bank_net_mxn'],
            'cash_net_mxn' => $flow['cash_net_mxn'],
            'pending_payments_mxn' => $flow['pending_payments_mxn'],
            'online_orders_count' => $flow['online_orders_count'],
            'direct_sales_paid_count' => $flow['direct_sales_paid_count'],
        ];
    }

    public function buildDashboardData(?Carbon $start, ?Carbon $end, string $periodKey = 'all', string $periodLabel = 'Histórico Completo', ?int $userId = null): array
    {
        $flow = $this->calculatePeriodCashFlow($start, $end, $userId);
        $openingConfig = $this->getOpeningBalanceConfig();
        $latestCut = CashRegisterCut::with('closedBy')->orderByDesc('period_end')->orderByDesc('id')->first();

        // Saldo acumulado en caja desde cero + inicio de caja manual (independiente de filtros de usuario)
        $allTimeFlow = $this->calculatePeriodCashFlow(null, null, null);
        $bankBalanceAllTime = round(
            $openingConfig['bank_amount_mxn'] + $allTimeFlow['bank_inflows_mxn'] - $allTimeFlow['bank_outflows_mxn'],
            2
        );
        $cashOnHandAllTime = round(
            $openingConfig['cash_amount_mxn'] + $allTimeFlow['cash_inflows_mxn'] - $allTimeFlow['cash_outflows_mxn'],
            2
        );
        $expectedCashAllTime = round($bankBalanceAllTime + $cashOnHandAllTime, 2);

        // Tariffs + presentaciones
        $tariffs = AdminProductTariff::with('inventoryItem')->orderBy('sort_order')->get();
        $tariffsByVariantId = $tariffs->whereNotNull('product_variant_id')->keyBy('product_variant_id');
        $presentationStats = [];
        foreach ($tariffs as $tariff) {
            $presentationStats[$tariff->id] = [
                'tariff_id' => $tariff->id,
                'code' => $tariff->code,
                'display_name' => $tariff->display_name,
                'category_label' => $tariff->category_label,
                'is_sample' => $tariff->is_sample,
                'direct_units' => 0,
                'online_units' => 0,
                'total_units' => 0,
                'weight_kg' => 0.0,
                'revenue_mxn' => 0.0,
                'cost_mxn' => 0.0,
                'profit_mxn' => 0.0,
                'stock_available' => (float) ($tariff->inventoryItem?->available_stock ?? 0),
            ];
        }

        $totalUnitsSold = 0;
        $totalGramsSold = 0;
        $samplesDeliveredCount = 0;

        foreach ($flow['direct_sales'] as $sale) {
            foreach ($sale->items as $item) {
                $qty = (int) $item->quantity;
                $isSample = $sale->payment_status === 'sample_gift' || ($item->tariff_id && ($presentationStats[$item->tariff_id]['is_sample'] ?? false));

                if ($isSample) {
                    $samplesDeliveredCount += $qty;
                } else {
                    $totalUnitsSold += $qty;
                    $totalGramsSold += (int) $item->weight_grams * $qty;
                }

                if ($item->tariff_id && isset($presentationStats[$item->tariff_id])) {
                    $presentationStats[$item->tariff_id]['direct_units'] += $qty;
                    $presentationStats[$item->tariff_id]['total_units'] += $qty;
                    $presentationStats[$item->tariff_id]['weight_kg'] += ((int) $item->weight_grams * $qty) / 1000;
                    if ($sale->payment_status === 'paid') {
                        $presentationStats[$item->tariff_id]['revenue_mxn'] += (float) $item->line_total_mxn;
                    }
                    $presentationStats[$item->tariff_id]['cost_mxn'] += (float) $item->line_cost_mxn;
                }
            }
        }

        foreach ($flow['online_orders'] as $order) {
            foreach ($order->items as $orderItem) {
                $qty = (int) $orderItem->quantity;
                $variantId = $orderItem->product_variant_id;
                $tariff = $variantId ? $tariffsByVariantId->get($variantId) : null;

                $totalUnitsSold += $qty;
                $weightGrams = (int) round((float) ($orderItem->weight_grams_snapshot ?? ($tariff?->weight_grams ?? 0)));
                $totalGramsSold += $weightGrams * $qty;

                if ($tariff && isset($presentationStats[$tariff->id])) {
                    $lineTotal = (float) ($orderItem->line_total_mxn ?? ((float) $orderItem->unit_price_mxn * $qty));
                    $lineCost = round((float) $tariff->unit_cost_mxn * $qty, 2);

                    $presentationStats[$tariff->id]['online_units'] += $qty;
                    $presentationStats[$tariff->id]['total_units'] += $qty;
                    $presentationStats[$tariff->id]['weight_kg'] += ($weightGrams * $qty) / 1000;
                    $presentationStats[$tariff->id]['revenue_mxn'] += $lineTotal;
                    $presentationStats[$tariff->id]['cost_mxn'] += $lineCost;
                }
            }
        }

        $salesByPresentation = array_values(array_map(function (array $row): array {
            $row['weight_kg'] = round($row['weight_kg'], 2);
            $row['revenue_mxn'] = round($row['revenue_mxn'], 2);
            $row['cost_mxn'] = round($row['cost_mxn'], 2);
            $row['profit_mxn'] = round($row['revenue_mxn'] - $row['cost_mxn'], 2);

            return $row;
        }, $presentationStats));

        // Gastos por categoría (las 7 categorías siempre presentes)
        $expenseTotalsByCat = [];
        foreach (BusinessExpense::CATEGORIES as $catKey => $catLabel) {
            $expenseTotalsByCat[$catKey] = [
                'category' => $catKey,
                'label' => $catLabel,
                'amount_mxn' => 0.0,
                'count' => 0,
                'percent' => 0.0,
            ];
        }

        foreach ($flow['expenses']->where('entry_type', 'expense') as $expense) {
            $cat = array_key_exists($expense->category, $expenseTotalsByCat) ? $expense->category : 'otros';
            $expenseTotalsByCat[$cat]['amount_mxn'] += (float) $expense->amount_mxn;
            $expenseTotalsByCat[$cat]['count']++;
        }

        $totalExp = $flow['total_expenses_mxn'];
        $expensesByCategory = array_values(array_map(function (array $row) use ($totalExp): array {
            $row['amount_mxn'] = round($row['amount_mxn'], 2);
            $row['percent'] = $totalExp > 0 ? round(($row['amount_mxn'] / $totalExp) * 100, 1) : 0.0;

            return $row;
        }, $expenseTotalsByCat));

        usort($expensesByCategory, fn (array $a, array $b) => $b['amount_mxn'] <=> $a['amount_mxn']);

        // Evolución mensual (agregación en PHP para compatibilidad MySQL 8 + SQLite)
        $months = [];
        $ensureMonth = function (string $ym) use (&$months): void {
            if (! isset($months[$ym])) {
                $months[$ym] = [
                    'month' => $ym,
                    'online_revenue_mxn' => 0.0,
                    'direct_sales_revenue_mxn' => 0.0,
                    'total_revenue_mxn' => 0.0,
                    'expenses_mxn' => 0.0,
                    'gateway_fees_mxn' => 0.0,
                    'net_profit_mxn' => 0.0,
                ];
            }
        };

        foreach ($flow['online_orders'] as $order) {
            if (! $order->paid_at) {
                continue;
            }
            $ym = $order->paid_at->format('Y-m');
            $ensureMonth($ym);
            $months[$ym]['online_revenue_mxn'] += (float) $order->grand_total_mxn;
            foreach ($order->payments->where('status', PaymentStatusEnum::Succeeded) as $payment) {
                $months[$ym]['gateway_fees_mxn'] += (float) $payment->gateway_fee_mxn + (float) $payment->gateway_fee_vat_mxn;
            }
        }

        foreach ($flow['direct_sales']->where('payment_status', 'paid') as $sale) {
            $date = $sale->paid_at ?? $sale->sold_at;
            $ym = $date->format('Y-m');
            $ensureMonth($ym);
            $months[$ym]['direct_sales_revenue_mxn'] += (float) $sale->subtotal_mxn;
        }

        foreach ($flow['expenses']->where('entry_type', 'expense') as $expense) {
            $ym = $expense->spent_at->format('Y-m');
            $ensureMonth($ym);
            $months[$ym]['expenses_mxn'] += (float) $expense->amount_mxn;
        }

        ksort($months);
        $monthlyEvolution = array_values(array_map(function (array $row): array {
            $row['online_revenue_mxn'] = round($row['online_revenue_mxn'], 2);
            $row['direct_sales_revenue_mxn'] = round($row['direct_sales_revenue_mxn'], 2);
            $row['total_revenue_mxn'] = round($row['online_revenue_mxn'] + $row['direct_sales_revenue_mxn'], 2);
            $row['expenses_mxn'] = round($row['expenses_mxn'], 2);
            $row['gateway_fees_mxn'] = round($row['gateway_fees_mxn'], 2);
            $row['net_profit_mxn'] = round($row['total_revenue_mxn'] - $row['expenses_mxn'] - $row['gateway_fees_mxn'], 2);

            return $row;
        }, $months));

        // Equipo / Socios
        $teamUsers = User::query()
            ->whereHas('roles', fn ($q) => $q->whereIn('name', ['super_admin', 'admin']))
            ->orderBy('name')
            ->get(['id', 'name', 'email']);

        $teamMap = [];
        foreach ($teamUsers as $u) {
            $teamMap[$u->id] = [
                'user_id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'sales_count' => 0,
                'sales_paid_mxn' => 0.0,
                'sales_pending_mxn' => 0.0,
                'expenses_mxn' => 0.0,
                'capital_contributions_mxn' => 0.0,
                'net_contribution_mxn' => 0.0,
            ];
        }

        foreach ($flow['direct_sales'] as $sale) {
            $uid = $sale->registered_by_user_id;
            if (! $uid) {
                continue;
            }
            if (! isset($teamMap[$uid])) {
                $teamMap[$uid] = [
                    'user_id' => $uid,
                    'name' => $sale->registeredBy?->name ?? "Usuario #{$uid}",
                    'email' => $sale->registeredBy?->email ?? '',
                    'sales_count' => 0,
                    'sales_paid_mxn' => 0.0,
                    'sales_pending_mxn' => 0.0,
                    'expenses_mxn' => 0.0,
                    'capital_contributions_mxn' => 0.0,
                    'net_contribution_mxn' => 0.0,
                ];
            }
            $teamMap[$uid]['sales_count']++;
            if ($sale->payment_status === 'paid') {
                $teamMap[$uid]['sales_paid_mxn'] += (float) $sale->subtotal_mxn;
            } elseif ($sale->payment_status === 'pending') {
                $teamMap[$uid]['sales_pending_mxn'] += (float) $sale->subtotal_mxn;
            }
        }

        foreach ($flow['expenses'] as $expense) {
            $uid = $expense->responsible_user_id ?? $expense->created_by_user_id;
            if (! $uid) {
                continue;
            }
            if (! isset($teamMap[$uid])) {
                $u = $expense->responsibleUser ?? $expense->createdBy;
                $teamMap[$uid] = [
                    'user_id' => $uid,
                    'name' => $u?->name ?? $expense->responsible_label,
                    'email' => $u?->email ?? '',
                    'sales_count' => 0,
                    'sales_paid_mxn' => 0.0,
                    'sales_pending_mxn' => 0.0,
                    'expenses_mxn' => 0.0,
                    'capital_contributions_mxn' => 0.0,
                    'net_contribution_mxn' => 0.0,
                ];
            }
            if ($expense->entry_type === 'expense') {
                $teamMap[$uid]['expenses_mxn'] += (float) $expense->amount_mxn;
            } elseif ($expense->entry_type === 'capital_contribution') {
                $teamMap[$uid]['capital_contributions_mxn'] += (float) $expense->amount_mxn;
            }
        }

        $teamBreakdown = array_values(array_map(function (array $row): array {
            $row['sales_paid_mxn'] = round($row['sales_paid_mxn'], 2);
            $row['sales_pending_mxn'] = round($row['sales_pending_mxn'], 2);
            $row['expenses_mxn'] = round($row['expenses_mxn'], 2);
            $row['capital_contributions_mxn'] = round($row['capital_contributions_mxn'], 2);
            $row['net_contribution_mxn'] = round(
                $row['sales_paid_mxn'] + $row['capital_contributions_mxn'] - $row['expenses_mxn'],
                2
            );

            return $row;
        }, $teamMap));

        $stockAvailableUnits = (int) round(
            $tariffs->sum(fn (AdminProductTariff $t) => (float) ($t->inventoryItem?->available_stock ?? 0))
        );

        return [
            'period' => [
                'key' => $periodKey,
                'label' => $periodLabel,
                'from' => $start?->toDateString(),
                'to' => $end?->toDateString(),
                'user_id' => $userId,
            ],
            'kpis' => [
                'online_revenue_mxn' => $flow['online_revenue_mxn'],
                'online_products_revenue_mxn' => $flow['online_products_revenue_mxn'],
                'online_shipping_base_mxn' => $flow['online_shipping_base_mxn'],
                'online_shipping_tax_mxn' => $flow['online_shipping_tax_mxn'],
                'online_shipping_revenue_mxn' => $flow['online_shipping_revenue_mxn'],
                'online_gateway_fee_base_mxn' => $flow['online_gateway_fee_base_mxn'],
                'online_gateway_fee_vat_mxn' => $flow['online_gateway_fee_vat_mxn'],
                'online_gateway_fees_mxn' => $flow['online_gateway_fees_mxn'],
                'online_net_received_mxn' => $flow['online_net_received_mxn'],
                'shipping_expenses_mxn' => $flow['shipping_expenses_mxn'],
                'shipments_label_cost_mxn' => $flow['shipments_label_cost_mxn'],
                'effective_shipping_cost_mxn' => $flow['effective_shipping_cost_mxn'],
                'shipping_net_balance_mxn' => $flow['shipping_net_balance_mxn'],
                'online_orders_count' => $flow['online_orders_count'],
                'direct_sales_revenue_mxn' => $flow['direct_sales_revenue_mxn'],
                'direct_sales_paid_count' => $flow['direct_sales_paid_count'],
                'total_revenue_paid_mxn' => $flow['total_revenue_paid_mxn'],
                'pending_payments_mxn' => $flow['pending_payments_mxn'],
                'pending_payments_count' => $flow['pending_payments_count'],
                'pending_deliveries_count' => $flow['pending_deliveries_count'],
                'total_expenses_mxn' => $flow['total_expenses_mxn'],
                'capital_contributions_mxn' => $flow['capital_contributions_mxn'],
                'withdrawals_mxn' => $flow['withdrawals_mxn'],
                'net_profit_mxn' => $flow['net_profit_mxn'],
                'profit_margin_percent' => $flow['profit_margin_percent'],
                'units_sold' => $totalUnitsSold,
                'kg_sold' => round($totalGramsSold / 1000, 2),
                'samples_delivered' => $samplesDeliveredCount,
                'stock_available_units' => $stockAvailableUnits,
            ],
            'cash_box' => [
                'opening_balance' => $openingConfig,
                'expected_cash_mxn' => $expectedCashAllTime,
                'bank_balance_mxn' => $bankBalanceAllTime,
                'cash_on_hand_mxn' => $cashOnHandAllTime,
                'latest_cut' => $latestCut ? [
                    'id' => $latestCut->id,
                    'cut_number' => $latestCut->cut_number,
                    'cut_type' => $latestCut->cut_type,
                    'cut_type_label' => CashRegisterCut::CUT_TYPES[$latestCut->cut_type] ?? $latestCut->cut_type,
                    'period_start' => $latestCut->period_start->toDateString(),
                    'period_end' => $latestCut->period_end->toDateString(),
                    'actual_counted_mxn' => (float) $latestCut->actual_counted_mxn,
                    'difference_mxn' => (float) $latestCut->difference_mxn,
                    'status' => $latestCut->status,
                    'status_label' => CashRegisterCut::STATUS_LABELS[$latestCut->status] ?? $latestCut->status,
                    'closed_by_name' => $latestCut->closedBy?->name,
                ] : null,
            ],
            'expenses_by_category' => $expensesByCategory,
            'sales_by_presentation' => $salesByPresentation,
            'monthly_evolution' => $monthlyEvolution,
            'team_breakdown' => $teamBreakdown,
            'team_users' => $teamUsers->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
            ])->values(),
        ];
    }
}
