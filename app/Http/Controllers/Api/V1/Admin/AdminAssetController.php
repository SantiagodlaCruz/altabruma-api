<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\BusinessAsset;
use App\Models\BusinessExpense;
use App\Models\User;
use App\Services\Storage\AttachmentService;
use App\Support\Uploads\AttachmentRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminAssetController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = BusinessAsset::query()
            ->with(['responsibleUser:id,name', 'createdBy:id,name', 'attachments' => fn ($q) => $q->where('collection', 'equipment_photo')])
            ->orderByDesc('id');

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($sub) use ($search): void {
                $sub->where('name', 'like', "%{$search}%")
                    ->orWhere('asset_code', 'like', "%{$search}%")
                    ->orWhere('brand_model', 'like', "%{$search}%")
                    ->orWhere('serial_number', 'like', "%{$search}%")
                    ->orWhere('location_or_holder', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%");
            });
        }

        if ($request->filled('category') && $request->query('category') !== 'all') {
            $query->where('category', $request->query('category'));
        }

        if ($request->filled('status') && $request->query('status') !== 'all') {
            $query->where('status', $request->query('status'));
        }

        $assets = $query->get()->map(fn (BusinessAsset $asset) => $this->transformAsset($asset))->values();

        $allAssets = BusinessAsset::query()->get(['status', 'quantity', 'total_cost_mxn']);
        $summary = [
            'total_records' => $allAssets->count(),
            'active_units_count' => (int) $allAssets->where('status', 'active')->sum('quantity'),
            'active_records_count' => $allAssets->where('status', 'active')->count(),
            'maintenance_count' => $allAssets->where('status', 'maintenance')->count(),
            'retired_count' => $allAssets->where('status', 'retired')->count(),
            'active_value_mxn' => round((float) $allAssets->where('status', '!=', 'retired')->sum(fn (BusinessAsset $a) => (float) $a->total_cost_mxn), 2),
        ];

        $teamUsers = User::query()
            ->whereHas('roles', fn ($q) => $q->whereIn('name', ['super_admin', 'admin']))
            ->orderBy('name')
            ->get(['id', 'name']);

        return response()->json([
            'assets' => $assets,
            'summary' => $summary,
            'team_users' => $teamUsers,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $categoryKeys = implode(',', array_keys(BusinessAsset::CATEGORIES));

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:180'],
            'category' => ['required', "in:{$categoryKeys}"],
            'brand_model' => ['nullable', 'string', 'max:150'],
            'serial_number' => ['nullable', 'string', 'max:100'],
            'quantity' => ['required', 'integer', 'min:1', 'max:10000'],
            'unit_cost_mxn' => ['required', 'numeric', 'min:0'],
            'acquired_at' => ['nullable', 'date'],
            'status' => ['nullable', 'in:active,maintenance,retired'],
            'location_or_holder' => ['nullable', 'string', 'max:150'],
            'responsible_user_id' => ['nullable', 'exists:users,id'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'also_record_expense' => ['sometimes', 'boolean'],
            'payment_method' => ['nullable', 'in:cash,transfer,card'],
        ]);

        $asset = DB::transaction(function () use ($validated, $request): BusinessAsset {
            $quantity = (int) $validated['quantity'];
            $unitCost = round((float) $validated['unit_cost_mxn'], 2);
            $totalCost = round($quantity * $unitCost, 2);

            $responsibleUser = isset($validated['responsible_user_id'])
                ? User::find($validated['responsible_user_id'])
                : null;

            $expenseId = null;
            if (($validated['also_record_expense'] ?? false) && $totalCost > 0) {
                $descName = trim($validated['name']);
                $expense = BusinessExpense::create([
                    'spent_at' => $validated['acquired_at'] ?? now()->toDateString(),
                    'entry_type' => 'expense',
                    'category' => 'equipo',
                    'responsible_user_id' => $responsibleUser?->id ?? $request->user()?->id,
                    'responsible_label' => $responsibleUser?->name ?? ($request->user()?->name ?? 'General'),
                    'description' => "Equipo: {$descName}" . ($quantity > 1 ? " ({$quantity} pzas)" : ''),
                    'amount_mxn' => $totalCost,
                    'payment_method' => $validated['payment_method'] ?? 'transfer',
                    'notes' => $validated['notes'] ?? null,
                    'created_by_user_id' => $request->user()?->id,
                ]);
                $expenseId = $expense->id;
            }

            return BusinessAsset::create([
                'asset_code' => BusinessAsset::generateAssetCode(),
                'name' => trim($validated['name']),
                'category' => $validated['category'],
                'brand_model' => isset($validated['brand_model']) ? trim($validated['brand_model']) ?: null : null,
                'serial_number' => isset($validated['serial_number']) ? trim($validated['serial_number']) ?: null : null,
                'quantity' => $quantity,
                'unit_cost_mxn' => $unitCost,
                'total_cost_mxn' => $totalCost,
                'acquired_at' => $validated['acquired_at'] ?? null,
                'status' => $validated['status'] ?? 'active',
                'location_or_holder' => isset($validated['location_or_holder']) ? trim($validated['location_or_holder']) ?: null : null,
                'responsible_user_id' => $responsibleUser?->id,
                'business_expense_id' => $expenseId,
                'notes' => isset($validated['notes']) ? trim($validated['notes']) ?: null : null,
                'created_by_user_id' => $request->user()?->id,
            ]);
        });

        $asset->load([
            'responsibleUser:id,name',
            'createdBy:id,name',
            'attachments' => fn ($q) => $q->where('collection', 'equipment_photo'),
        ]);

        return response()->json([
            'message' => "Equipo {$asset->asset_code} registrado correctamente.",
            'asset' => $this->transformAsset($asset),
        ], 201);
    }

    public function update(Request $request, BusinessAsset $asset): JsonResponse
    {
        $categoryKeys = implode(',', array_keys(BusinessAsset::CATEGORIES));

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:180'],
            'category' => ['sometimes', 'required', "in:{$categoryKeys}"],
            'brand_model' => ['nullable', 'string', 'max:150'],
            'serial_number' => ['nullable', 'string', 'max:100'],
            'quantity' => ['sometimes', 'required', 'integer', 'min:1', 'max:10000'],
            'unit_cost_mxn' => ['sometimes', 'required', 'numeric', 'min:0'],
            'acquired_at' => ['nullable', 'date'],
            'status' => ['sometimes', 'required', 'in:active,maintenance,retired'],
            'location_or_holder' => ['nullable', 'string', 'max:150'],
            'responsible_user_id' => ['nullable', 'exists:users,id'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $quantity = array_key_exists('quantity', $validated) ? (int) $validated['quantity'] : (int) $asset->quantity;
        $unitCost = array_key_exists('unit_cost_mxn', $validated) ? round((float) $validated['unit_cost_mxn'], 2) : (float) $asset->unit_cost_mxn;

        $payload = [
            'quantity' => $quantity,
            'unit_cost_mxn' => $unitCost,
            'total_cost_mxn' => round($quantity * $unitCost, 2),
        ];

        foreach (['name', 'category', 'brand_model', 'serial_number', 'acquired_at', 'status', 'location_or_holder', 'responsible_user_id', 'notes'] as $field) {
            if (array_key_exists($field, $validated)) {
                $val = $validated[$field];
                $payload[$field] = is_string($val) ? (trim($val) ?: null) : $val;
            }
        }

        if (isset($payload['name']) === false && array_key_exists('name', $validated)) {
            $payload['name'] = $asset->name;
        }

        $asset->update($payload);
        $asset->load([
            'responsibleUser:id,name',
            'createdBy:id,name',
            'attachments' => fn ($q) => $q->where('collection', 'equipment_photo'),
        ]);

        return response()->json([
            'message' => "Equipo {$asset->asset_code} actualizado.",
            'asset' => $this->transformAsset($asset),
        ]);
    }

    public function destroy(BusinessAsset $asset): JsonResponse
    {
        $code = $asset->asset_code;
        $asset->delete();

        return response()->json([
            'message' => "Equipo {$code} eliminado.",
        ]);
    }

    public function uploadPhoto(Request $request, BusinessAsset $asset, AttachmentService $attachments): JsonResponse
    {
        if ($asset->attachmentsIn('equipment_photo')->count() >= AttachmentRules::MAX_EQUIPMENT_PHOTOS) {
            return response()->json([
                'message' => 'Solo puedes subir hasta ' . AttachmentRules::MAX_EQUIPMENT_PHOTOS . ' fotos por equipo.',
            ], 422);
        }

        $validated = $request->validate([
            'photo' => AttachmentRules::photo(),
        ]);

        $attachment = $attachments->store(
            file: $validated['photo'],
            attachable: $asset,
            collection: 'equipment_photo',
            visibility: 'private',
            uploadedByUserId: $request->user()?->id,
        );

        return response()->json([
            'message' => 'Foto agregada correctamente.',
            'photo' => $this->transformAttachment($attachment),
        ], 201);
    }

    public function destroyPhoto(BusinessAsset $asset, Attachment $attachment, AttachmentService $attachments): JsonResponse
    {
        abort_if(
            $attachment->attachable_type !== BusinessAsset::class || $attachment->attachable_id !== $asset->id,
            404
        );

        $attachments->delete($attachment);

        return response()->json([
            'message' => 'Foto eliminada.',
        ]);
    }

    private function transformAttachment(Attachment $attachment): array
    {
        return [
            'id' => $attachment->id,
            'url' => $attachment->url(),
            'original_filename' => $attachment->original_filename,
            'mime_type' => $attachment->mime_type,
            'created_at' => $attachment->created_at?->toIso8601String(),
        ];
    }

    private function transformAsset(BusinessAsset $asset): array
    {
        return [
            'id' => $asset->id,
            'asset_code' => $asset->asset_code,
            'photos' => $asset->attachments
                ->where('collection', 'equipment_photo')
                ->map(fn (Attachment $a): array => $this->transformAttachment($a))
                ->values(),
            'name' => $asset->name,
            'category' => $asset->category,
            'category_label' => BusinessAsset::CATEGORIES[$asset->category] ?? $asset->category,
            'brand_model' => $asset->brand_model,
            'serial_number' => $asset->serial_number,
            'quantity' => (int) $asset->quantity,
            'unit_cost_mxn' => (float) $asset->unit_cost_mxn,
            'total_cost_mxn' => (float) $asset->total_cost_mxn,
            'acquired_at' => $asset->acquired_at?->toDateString(),
            'status' => $asset->status,
            'status_label' => BusinessAsset::STATUSES[$asset->status] ?? $asset->status,
            'location_or_holder' => $asset->location_or_holder,
            'responsible_user_id' => $asset->responsible_user_id,
            'responsible_user' => $asset->responsibleUser ? [
                'id' => $asset->responsibleUser->id,
                'name' => $asset->responsibleUser->name,
            ] : null,
            'business_expense_id' => $asset->business_expense_id,
            'notes' => $asset->notes,
            'created_by' => $asset->createdBy ? [
                'id' => $asset->createdBy->id,
                'name' => $asset->createdBy->name,
            ] : null,
            'created_at' => $asset->created_at?->toIso8601String(),
        ];
    }
}
