<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\OrderStatusEnum;
use App\Enums\SubscriptionStatusEnum;
use App\Http\Controllers\Controller;
use App\Models\Address;
use App\Models\Order;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Subscriptions\SubscriptionEligibilityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

class AdminCustomerController extends Controller
{
    public function __construct(
        private readonly SubscriptionEligibilityService $eligibilityService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = User::query()
            ->with(['roles', 'subscriptions'])
            ->withCount([
                'orders',
                'subscriptions as active_subscriptions_count' => fn ($q) => $q->where('status', SubscriptionStatusEnum::Active->value),
            ])
            ->withSum([
                'orders as total_spent_mxn' => fn ($q) => $q
                    ->whereNotNull('paid_at')
                    ->whereNotIn('status', [OrderStatusEnum::Cancelled->value, OrderStatusEnum::Refunded->value]),
            ], 'grand_total_mxn')
            ->latest('id');

        if ($request->filled('search')) {
            $search = trim((string) $request->string('search'));
            $query->where(function ($q) use ($search): void {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        if ($request->filled('role')) {
            $role = (string) $request->string('role');
            $query->whereHas('roles', fn ($q) => $q->where('name', $role));
        }

        if ($request->filled('status')) {
            $status = (string) $request->string('status');
            if ($status === 'active') {
                $query->where('is_active', true);
            } elseif ($status === 'inactive') {
                $query->where('is_active', false);
            }
        }

        if ($request->filled('segment')) {
            $segment = (string) $request->string('segment');
            if ($segment === 'subscribed') {
                $query->whereHas('subscriptions', fn ($q) => $q->where('status', SubscriptionStatusEnum::Active->value));
            } elseif ($segment === 'with_orders') {
                $query->whereHas('orders');
            } elseif ($segment === 'no_orders') {
                $query->whereDoesntHave('orders');
            }
        }

        $perPage = min(max((int) $request->integer('per_page', 15), 1), 50);
        $paginated = $query->paginate($perPage);

        $customers = collect($paginated->items())
            ->map(fn (User $user): array => $this->formatCustomerListItem($user))
            ->values();

        $totalPaidRevenue = (float) Order::whereNotNull('user_id')
            ->whereNotNull('paid_at')
            ->whereNotIn('status', [OrderStatusEnum::Cancelled->value, OrderStatusEnum::Refunded->value])
            ->sum('grand_total_mxn');

        $guestBuyersCount = (int) (Order::where('is_guest_order', true)
            ->whereNotNull('guest_email')
            ->selectRaw('COUNT(DISTINCT LOWER(guest_email)) as aggregate_count')
            ->value('aggregate_count') ?? 0);

        return response()->json([
            'customers' => $customers,
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
            ],
            'summary' => [
                'total_customers' => User::count(),
                'active_customers' => User::where('is_active', true)->count(),
                'active_subscribers' => User::whereHas(
                    'subscriptions',
                    fn ($q) => $q->where('status', SubscriptionStatusEnum::Active->value)
                )->count(),
                'new_this_month' => User::where('created_at', '>=', now()->startOfMonth())->count(),
                'total_paid_revenue_mxn' => $totalPaidRevenue,
                'guest_buyers_count' => $guestBuyersCount,
            ],
        ]);
    }

    public function guests(Request $request): JsonResponse
    {
        $query = DB::table('orders')
            ->where('is_guest_order', true)
            ->whereNull('deleted_at')
            ->whereNotNull('guest_email');

        if ($request->filled('search')) {
            $search = trim((string) $request->string('search'));
            $query->where(function ($q) use ($search): void {
                $q->where('guest_email', 'like', "%{$search}%")
                    ->orWhere('guest_name', 'like', "%{$search}%");
            });
        }

        $perPage = min(max((int) $request->integer('per_page', 15), 1), 50);

        $paginated = $query
            ->selectRaw(
                "LOWER(guest_email) as normalized_email, "
                . 'COUNT(*) as orders_count, '
                . "SUM(CASE WHEN paid_at IS NOT NULL AND status NOT IN ('cancelled', 'refunded') THEN 1 ELSE 0 END) as paid_orders_count, "
                . "COALESCE(SUM(CASE WHEN paid_at IS NOT NULL AND status NOT IN ('cancelled', 'refunded') THEN grand_total_mxn ELSE 0 END), 0) as total_spent_mxn, "
                . 'MAX(id) as latest_order_id'
            )
            ->groupByRaw('LOWER(guest_email)')
            ->orderByDesc('latest_order_id')
            ->paginate($perPage);

        $latestOrderIds = collect($paginated->items())
            ->pluck('latest_order_id')
            ->filter()
            ->all();

        $latestOrders = Order::whereIn('id', $latestOrderIds)->get()->keyBy('id');

        $guests = collect($paginated->items())
            ->map(function ($row) use ($latestOrders): array {
                /** @var Order|null $latestOrder */
                $latestOrder = $latestOrders->get((int) $row->latest_order_id);

                return [
                    'guest_email' => $latestOrder?->guest_email ?? (string) $row->normalized_email,
                    'guest_name' => $latestOrder?->guest_name ?? 'Cliente Invitado',
                    'guest_phone' => $latestOrder?->guest_phone,
                    'orders_count' => (int) $row->orders_count,
                    'paid_orders_count' => (int) $row->paid_orders_count,
                    'total_spent_mxn' => (float) $row->total_spent_mxn,
                    'last_order_at' => $latestOrder?->created_at?->toIso8601String(),
                    'latest_order_number' => $latestOrder?->order_number,
                    'latest_tracking_token' => $latestOrder?->public_tracking_token,
                ];
            })
            ->values();

        return response()->json([
            'guests' => $guests,
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
            ],
        ]);
    }

    public function show(User $user): JsonResponse
    {
        return response()->json([
            'customer' => $this->formatCustomerDetail($user),
        ]);
    }

    public function updateStatus(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        if ($user->id === $actor->id) {
            return response()->json([
                'message' => 'No puedes desactivar tu propia cuenta de administrador.',
            ], 422);
        }

        if ($user->hasRole('super_admin') && ! $actor->hasRole('super_admin')) {
            return response()->json([
                'message' => 'No tienes permisos para modificar a un Super Administrador.',
            ], 403);
        }

        $isActive = (bool) $validated['is_active'];
        $user->update(['is_active' => $isActive]);

        if (! $isActive) {
            $user->tokens()->delete();
        }

        return response()->json([
            'message' => $isActive ? 'Cuenta activada correctamente.' : 'Cuenta desactivada y sesiones cerradas.',
            'customer' => $this->formatCustomerDetail($user->fresh()),
        ]);
    }

    public function updateRole(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'role' => ['required', 'string', 'in:customer,coffee_shop_owner,admin'],
        ], [
            'role.required' => 'Selecciona un rol válido.',
            'role.in' => 'Rol no permitido desde administración.',
        ]);

        /** @var User $actor */
        $actor = $request->user();

        if ($user->id === $actor->id) {
            return response()->json([
                'message' => 'No puedes cambiar tu propio rol.',
            ], 422);
        }

        if ($user->hasRole('super_admin')) {
            return response()->json([
                'message' => 'No se puede modificar el rol de un Super Administrador.',
            ], 403);
        }

        $user->syncRoles([(string) $validated['role']]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return response()->json([
            'message' => 'Rol actualizado correctamente.',
            'customer' => $this->formatCustomerDetail($user->fresh()),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatCustomerListItem(User $user): array
    {
        $eligibility = $this->eligibilityService->evaluate($user);

        return [
            'id' => $user->id,
            'uuid' => $user->uuid,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'is_active' => (bool) $user->is_active,
            'roles' => $user->getRoleNames()->values()->all(),
            'orders_count' => (int) ($user->orders_count ?? $user->orders()->count()),
            'active_subscriptions_count' => (int) ($user->active_subscriptions_count ?? 0),
            'total_spent_mxn' => (float) ($user->total_spent_mxn ?? 0),
            'has_first_cycle_discount' => (bool) $eligibility['has_first_cycle_discount'],
            'early_cancellations_count' => (int) $eligibility['early_cancellations_count'],
            'created_at' => $user->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatCustomerDetail(User $user): array
    {
        $user->load([
            'roles',
            'addresses',
            'paymentMethods',
            'subscriptions.items.variant.product',
            'orders' => fn ($q) => $q->latest('id')->limit(15)->with('payments'),
        ]);

        $totalSpentMxn = (float) $user->orders()
            ->whereNotNull('paid_at')
            ->whereNotIn('status', [OrderStatusEnum::Cancelled->value, OrderStatusEnum::Refunded->value])
            ->sum('grand_total_mxn');

        $eligibility = $this->eligibilityService->evaluate($user);

        return [
            'id' => $user->id,
            'uuid' => $user->uuid,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'is_active' => (bool) $user->is_active,
            'roles' => $user->getRoleNames()->values()->all(),
            'orders_count' => $user->orders()->count(),
            'active_subscriptions_count' => $user->subscriptions->where('status', SubscriptionStatusEnum::Active)->count(),
            'total_spent_mxn' => $totalSpentMxn,
            'has_first_cycle_discount' => (bool) $eligibility['has_first_cycle_discount'],
            'early_cancellations_count' => (int) $eligibility['early_cancellations_count'],
            'subscription_eligibility' => $eligibility,
            'payment_methods_count' => $user->paymentMethods->count(),
            'addresses' => $user->addresses->map(fn (Address $addr): array => [
                'id' => $addr->id,
                'label' => $addr->label,
                'recipient_name' => $addr->recipient_name,
                'recipient_phone' => $addr->recipient_phone,
                'street' => $addr->street,
                'ext_number' => $addr->ext_number,
                'int_number' => $addr->int_number,
                'neighborhood' => $addr->neighborhood,
                'city' => $addr->city,
                'state_name' => $addr->state_name,
                'postal_code' => $addr->postal_code,
                'is_default_shipping' => (bool) $addr->is_default_shipping,
            ])->values()->all(),
            'subscriptions' => $user->subscriptions->map(fn (Subscription $sub): array => [
                'id' => $sub->id,
                'status' => $sub->status->value,
                'status_label' => $sub->status->label(),
                'interval_days' => (int) $sub->interval_days,
                'next_billing_date' => $sub->next_billing_date?->toDateString(),
                'completed_cycles_count' => (int) ($sub->completed_cycles_count ?? 0),
                'discount_starts_at_cycle' => (int) ($sub->discount_starts_at_cycle ?? 1),
                'items' => $sub->items->map(fn ($item): array => [
                    'product_name' => $item->variant?->product?->name ?? 'Café',
                    'variant_label' => $item->variant?->presentation_label ?? 'Presentación',
                    'quantity' => (int) $item->quantity,
                ])->values()->all(),
            ])->values()->all(),
            'recent_orders' => $user->orders->map(function (Order $order): array {
                $payment = $order->payments->sortByDesc('id')->first();

                return [
                    'id' => $order->id,
                    'order_number' => $order->order_number,
                    'public_tracking_token' => $order->public_tracking_token,
                    'status' => $order->status->value,
                    'status_label' => $order->status->label(),
                    'payment_method_type' => $payment?->payment_method_type?->value,
                    'grand_total_mxn' => (float) $order->grand_total_mxn,
                    'paid_at' => $order->paid_at?->toIso8601String(),
                    'created_at' => $order->created_at?->toIso8601String(),
                ];
            })->values()->all(),
            'created_at' => $user->created_at?->toIso8601String(),
        ];
    }
}
