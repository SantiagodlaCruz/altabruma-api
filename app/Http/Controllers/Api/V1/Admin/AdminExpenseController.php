<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\BusinessExpense;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminExpenseController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = BusinessExpense::query()
            ->with(['responsibleUser:id,name', 'createdBy:id,name'])
            ->orderByDesc('spent_at')
            ->orderByDesc('id');

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($sub) use ($search) {
                $sub->where('description', 'like', "%{$search}%")
                    ->orWhere('responsible_label', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%");
            });
        }

        if ($request->filled('entry_type') && $request->query('entry_type') !== 'all') {
            $query->where('entry_type', $request->query('entry_type'));
        }

        if ($request->filled('category') && $request->query('category') !== 'all') {
            $query->where('category', $request->query('category'));
        }

        if ($request->filled('user_id')) {
            $userId = $request->integer('user_id');
            $query->where(function ($sub) use ($userId) {
                $sub->where('created_by_user_id', $userId)
                    ->orWhere('responsible_user_id', $userId);
            });
        }

        if ($request->filled('from')) {
            $query->whereDate('spent_at', '>=', $request->query('from'));
        }

        if ($request->filled('to')) {
            $query->whereDate('spent_at', '<=', $request->query('to'));
        }

        $allMatching = (clone $query)->get();
        $summary = [
            'expenses_total_mxn' => round((float) $allMatching->where('entry_type', 'expense')->sum(fn (BusinessExpense $e) => (float) $e->amount_mxn), 2),
            'capital_contributions_total_mxn' => round((float) $allMatching->where('entry_type', 'capital_contribution')->sum(fn (BusinessExpense $e) => (float) $e->amount_mxn), 2),
            'withdrawals_total_mxn' => round((float) $allMatching->where('entry_type', 'withdrawal')->sum(fn (BusinessExpense $e) => (float) $e->amount_mxn), 2),
            'count' => $allMatching->count(),
        ];

        $paginator = $query->paginate($request->integer('per_page', 25));

        return response()->json([
            'expenses' => $paginator->getCollection()->map(fn (BusinessExpense $e) => $this->transformExpense($e))->values(),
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
            'spent_at' => ['nullable', 'date'],
            'entry_type' => ['required', 'in:expense,capital_contribution,withdrawal'],
            'category' => ['required', 'in:cafe,insumos,pasajes,equipo,envios,digital,otros'],
            'responsible_user_id' => ['nullable', 'exists:users,id'],
            'responsible_label' => ['nullable', 'string', 'max:120'],
            'description' => ['required', 'string', 'max:255'],
            'amount_mxn' => ['required', 'numeric', 'min:0.01'],
            'payment_method' => ['required', 'in:cash,transfer,card'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $responsibleUser = isset($validated['responsible_user_id'])
            ? User::find($validated['responsible_user_id'])
            : $request->user();

        $responsibleLabel = trim((string) ($validated['responsible_label'] ?? ''))
            ?: ($responsibleUser?->name ?? 'General');

        $expense = BusinessExpense::create([
            'spent_at' => $validated['spent_at'] ?? now()->toDateString(),
            'entry_type' => $validated['entry_type'],
            'category' => $validated['category'],
            'responsible_user_id' => $responsibleUser?->id,
            'responsible_label' => $responsibleLabel,
            'description' => trim($validated['description']),
            'amount_mxn' => round((float) $validated['amount_mxn'], 2),
            'payment_method' => $validated['payment_method'],
            'notes' => $validated['notes'] ?? null,
            'created_by_user_id' => $request->user()?->id,
        ]);

        $expense->load(['responsibleUser:id,name', 'createdBy:id,name']);

        return response()->json([
            'message' => 'Movimiento registrado correctamente.',
            'expense' => $this->transformExpense($expense),
        ], 201);
    }

    public function update(Request $request, BusinessExpense $expense): JsonResponse
    {
        $validated = $request->validate([
            'spent_at' => ['sometimes', 'date'],
            'entry_type' => ['sometimes', 'in:expense,capital_contribution,withdrawal'],
            'category' => ['sometimes', 'in:cafe,insumos,pasajes,equipo,envios,digital,otros'],
            'responsible_user_id' => ['nullable', 'exists:users,id'],
            'responsible_label' => ['nullable', 'string', 'max:120'],
            'description' => ['sometimes', 'string', 'max:255'],
            'amount_mxn' => ['sometimes', 'numeric', 'min:0.01'],
            'payment_method' => ['sometimes', 'in:cash,transfer,card'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $expense->fill($validated);
        $expense->save();
        $expense->load(['responsibleUser:id,name', 'createdBy:id,name']);

        return response()->json([
            'message' => 'Movimiento actualizado correctamente.',
            'expense' => $this->transformExpense($expense),
        ]);
    }

    public function destroy(BusinessExpense $expense): JsonResponse
    {
        $expense->delete();

        return response()->json([
            'message' => 'Movimiento eliminado.',
        ]);
    }

    private function transformExpense(BusinessExpense $expense): array
    {
        return [
            'id' => $expense->id,
            'spent_at' => $expense->spent_at->toDateString(),
            'entry_type' => $expense->entry_type,
            'entry_type_label' => BusinessExpense::ENTRY_TYPES[$expense->entry_type] ?? $expense->entry_type,
            'category' => $expense->category,
            'category_label' => BusinessExpense::CATEGORIES[$expense->category] ?? $expense->category,
            'responsible_label' => $expense->responsible_label,
            'responsible_user_id' => $expense->responsible_user_id,
            'description' => $expense->description,
            'amount_mxn' => (float) $expense->amount_mxn,
            'payment_method' => $expense->payment_method,
            'payment_method_label' => BusinessExpense::PAYMENT_METHODS[$expense->payment_method] ?? $expense->payment_method,
            'inventory_movement_id' => $expense->inventory_movement_id,
            'notes' => $expense->notes,
            'created_by' => $expense->createdBy ? [
                'id' => $expense->createdBy->id,
                'name' => $expense->createdBy->name,
            ] : null,
            'created_at' => $expense->created_at?->toIso8601String(),
        ];
    }
}
