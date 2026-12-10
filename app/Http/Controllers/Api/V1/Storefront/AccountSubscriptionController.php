<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Storefront;

use App\Enums\PaymentGatewayEnum;
use App\Enums\SubscriptionStatusEnum;
use App\Http\Controllers\Controller;
use App\Models\Address;
use App\Models\CustomerPaymentMethod;
use App\Models\ProductVariant;
use App\Models\Subscription;
use App\Models\SubscriptionItem;
use App\Services\Subscriptions\SubscriptionEligibilityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AccountSubscriptionController extends Controller
{
    public function __construct(
        private readonly SubscriptionEligibilityService $eligibilityService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $subscriptions = $user
            ->subscriptions()
            ->with([
                'items.variant.product',
                'items.variant.grindType',
                'preferredShippingAddress',
                'paymentMethod',
            ])
            ->latest('id')
            ->get()
            ->map(fn (Subscription $sub): array => $this->formatSubscription($sub))
            ->values();

        return response()->json([
            'subscriptions' => $subscriptions,
            'eligibility' => $this->eligibilityService->evaluate($user),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'interval_days' => ['required', 'integer', 'in:7,14,21,30'],
            'preferred_shipping_address_id' => ['required', 'integer'],
            'customer_payment_method_id' => ['required', 'integer'],
            'items' => ['required', 'array', 'min:1', 'max:10'],
            'items.*.product_variant_id' => ['required', 'integer', 'exists:product_variants,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:20'],
        ], [
            'interval_days.required' => 'Selecciona una frecuencia de entrega.',
            'interval_days.in' => 'Frecuencia permitida: cada 7, 14, 21 o 30 días.',
            'preferred_shipping_address_id.required' => 'Selecciona una dirección de entrega.',
            'customer_payment_method_id.required' => 'Selecciona una tarjeta de pago.',
            'items.required' => 'Agrega al menos un café a tu suscripción.',
            'items.min' => 'Agrega al menos un café a tu suscripción.',
        ]);

        $address = Address::where('id', $validated['preferred_shipping_address_id'])
            ->where('user_id', $user->id)
            ->first();

        if (! $address) {
            throw ValidationException::withMessages([
                'preferred_shipping_address_id' => ['La dirección seleccionada no es válida o no pertenece a tu cuenta.'],
            ]);
        }

        $paymentMethod = CustomerPaymentMethod::where('id', $validated['customer_payment_method_id'])
            ->where('user_id', $user->id)
            ->first();

        if (! $paymentMethod) {
            throw ValidationException::withMessages([
                'customer_payment_method_id' => ['La tarjeta seleccionada no es válida o no pertenece a tu cuenta.'],
            ]);
        }

        $variantIds = collect($validated['items'])->pluck('product_variant_id')->unique()->all();
        $variants = ProductVariant::with(['product', 'grindType'])
            ->whereIn('id', $variantIds)
            ->get()
            ->keyBy('id');

        foreach ($validated['items'] as $itemPayload) {
            /** @var ProductVariant|null $variant */
            $variant = $variants->get((int) $itemPayload['product_variant_id']);
            if (! $variant || ! $variant->is_active || ! $variant->product || ! $variant->product->allow_subscription) {
                throw ValidationException::withMessages([
                    'items' => ['Uno de los productos seleccionados no está disponible para suscripción.'],
                ]);
            }
        }

        $eligibility = $this->eligibilityService->evaluate($user);

        $subscription = DB::transaction(function () use ($user, $validated, $address, $paymentMethod, $variants, $eligibility): Subscription {
            $intervalDays = (int) $validated['interval_days'];

            $sub = Subscription::create([
                'user_id' => $user->id,
                'status' => SubscriptionStatusEnum::Active,
                'interval_days' => $intervalDays,
                'next_billing_date' => now()->addDays($intervalDays)->toDateString(),
                'preferred_shipping_address_id' => $address->id,
                'payment_gateway' => $paymentMethod->gateway,
                'customer_payment_method_id' => $paymentMethod->id,
                'failed_attempts_count' => 0,
                'completed_cycles_count' => 0,
                'discount_starts_at_cycle' => $eligibility['discount_starts_at_cycle'],
            ]);

            foreach ($validated['items'] as $itemPayload) {
                /** @var ProductVariant $variant */
                $variant = $variants->get((int) $itemPayload['product_variant_id']);
                $product = $variant->product;
                $discountPercent = (float) $product->subscription_discount_percent > 0
                    ? (float) $product->subscription_discount_percent
                    : 10.00;

                SubscriptionItem::create([
                    'subscription_id' => $sub->id,
                    'product_variant_id' => $variant->id,
                    'quantity' => (int) $itemPayload['quantity'],
                    'unit_price_locked_mxn' => $variant->base_price_mxn,
                    'discount_percent' => $discountPercent,
                ]);
            }

            return $sub;
        });

        $subscription->load([
            'items.variant.product',
            'items.variant.grindType',
            'preferredShippingAddress',
            'paymentMethod',
        ]);

        return response()->json([
            'message' => 'Suscripción activada correctamente.',
            'subscription' => $this->formatSubscription($subscription),
            'eligibility' => $this->eligibilityService->evaluate($user),
        ], 201);
    }

    public function update(Request $request, Subscription $subscription): JsonResponse
    {
        $user = $request->user();
        abort_if($subscription->user_id !== $user->id, 404);

        if ($subscription->status === SubscriptionStatusEnum::Cancelled) {
            return response()->json([
                'message' => 'No puedes modificar una suscripción cancelada.',
            ], 422);
        }

        $validated = $request->validate([
            'interval_days' => ['sometimes', 'integer', 'in:7,14,21,30'],
            'preferred_shipping_address_id' => ['sometimes', 'integer'],
            'customer_payment_method_id' => ['sometimes', 'integer'],
        ]);

        $updates = [];

        if (isset($validated['preferred_shipping_address_id'])) {
            $address = Address::where('id', $validated['preferred_shipping_address_id'])
                ->where('user_id', $user->id)
                ->first();

            if (! $address) {
                throw ValidationException::withMessages([
                    'preferred_shipping_address_id' => ['La dirección seleccionada no es válida.'],
                ]);
            }

            $updates['preferred_shipping_address_id'] = $address->id;
        }

        if (isset($validated['customer_payment_method_id'])) {
            $paymentMethod = CustomerPaymentMethod::where('id', $validated['customer_payment_method_id'])
                ->where('user_id', $user->id)
                ->first();

            if (! $paymentMethod) {
                throw ValidationException::withMessages([
                    'customer_payment_method_id' => ['La tarjeta seleccionada no es válida.'],
                ]);
            }

            $updates['customer_payment_method_id'] = $paymentMethod->id;
            $updates['payment_gateway'] = $paymentMethod->gateway;
        }

        if (isset($validated['interval_days'])) {
            $newInterval = (int) $validated['interval_days'];
            $updates['interval_days'] = $newInterval;
            if ($newInterval !== $subscription->interval_days) {
                $updates['next_billing_date'] = now()->addDays($newInterval)->toDateString();
            }
        }

        if ($updates !== []) {
            $subscription->update($updates);
        }

        $fresh = $subscription->fresh([
            'items.variant.product',
            'items.variant.grindType',
            'preferredShippingAddress',
            'paymentMethod',
        ]);

        return response()->json([
            'message' => 'Suscripción actualizada correctamente.',
            'subscription' => $this->formatSubscription($fresh),
        ]);
    }

    public function pause(Request $request, Subscription $subscription): JsonResponse
    {
        abort_if($subscription->user_id !== $request->user()->id, 404);

        if ($subscription->status !== SubscriptionStatusEnum::Active) {
            return response()->json([
                'message' => 'Solo se pueden pausar suscripciones activas.',
            ], 422);
        }

        $validated = $request->validate([
            'paused_until' => ['nullable', 'date', 'after:today'],
        ]);

        $subscription->update([
            'status' => SubscriptionStatusEnum::Paused,
            'paused_until' => $validated['paused_until'] ?? null,
        ]);

        $fresh = $subscription->fresh([
            'items.variant.product',
            'items.variant.grindType',
            'preferredShippingAddress',
            'paymentMethod',
        ]);

        return response()->json([
            'message' => 'Tu suscripción ha sido pausada.',
            'subscription' => $this->formatSubscription($fresh),
        ]);
    }

    public function resume(Request $request, Subscription $subscription): JsonResponse
    {
        abort_if($subscription->user_id !== $request->user()->id, 404);

        if ($subscription->status !== SubscriptionStatusEnum::Paused) {
            return response()->json([
                'message' => 'Solo se pueden reactivar suscripciones pausadas.',
            ], 422);
        }

        $nextDate = $subscription->next_billing_date && $subscription->next_billing_date->isFuture()
            ? $subscription->next_billing_date->toDateString()
            : now()->addDays($subscription->interval_days)->toDateString();

        $subscription->update([
            'status' => SubscriptionStatusEnum::Active,
            'paused_until' => null,
            'next_billing_date' => $nextDate,
        ]);

        $fresh = $subscription->fresh([
            'items.variant.product',
            'items.variant.grindType',
            'preferredShippingAddress',
            'paymentMethod',
        ]);

        return response()->json([
            'message' => 'Tu suscripción ha sido reactivada.',
            'subscription' => $this->formatSubscription($fresh),
        ]);
    }

    public function cancel(Request $request, Subscription $subscription): JsonResponse
    {
        abort_if($subscription->user_id !== $request->user()->id, 404);

        if ($subscription->status === SubscriptionStatusEnum::Cancelled) {
            return response()->json([
                'message' => 'Esta suscripción ya se encuentra cancelada.',
            ], 422);
        }

        $validated = $request->validate([
            'cancellation_reason' => ['nullable', 'string', 'max:255'],
        ]);

        $subscription->update([
            'status' => SubscriptionStatusEnum::Cancelled,
            'cancelled_at' => now(),
            'cancellation_reason' => ! empty($validated['cancellation_reason'])
                ? trim($validated['cancellation_reason'])
                : null,
        ]);

        $fresh = $subscription->fresh([
            'items.variant.product',
            'items.variant.grindType',
            'preferredShippingAddress',
            'paymentMethod',
        ]);

        return response()->json([
            'message' => 'Tu suscripción ha sido cancelada.',
            'subscription' => $this->formatSubscription($fresh),
            'eligibility' => $this->eligibilityService->evaluate($request->user()),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatSubscription(Subscription $sub): array
    {
        $subtotal = 0.0;
        $total = 0.0;

        $items = $sub->items->map(function (SubscriptionItem $item) use (&$subtotal, &$total): array {
            $variant = $item->variant;
            $product = $variant?->product;
            $unitPrice = (float) ($item->unit_price_locked_mxn ?? $variant?->base_price_mxn ?? 0);
            $discountPercent = (float) $item->discount_percent;
            $discountedUnit = round($unitPrice * (1 - ($discountPercent / 100)), 2);
            $lineSubtotal = round($unitPrice * $item->quantity, 2);
            $lineTotal = round($discountedUnit * $item->quantity, 2);

            $subtotal += $lineSubtotal;
            $total += $lineTotal;

            return [
                'id' => $item->id,
                'product_variant_id' => $item->product_variant_id,
                'product_name' => $product?->name ?? 'Café de Especialidad',
                'variant_label' => $variant?->presentation_label ?? 'Presentación',
                'weight_grams' => $variant ? (float) $variant->weight_grams : null,
                'grind_type' => $variant?->grindType?->name,
                'quantity' => $item->quantity,
                'unit_price_mxn' => $unitPrice,
                'discount_percent' => $discountPercent,
                'discounted_unit_price_mxn' => $discountedUnit,
                'line_total_mxn' => $lineTotal,
            ];
        })->values()->all();

        $estimatedSubtotal = round($subtotal, 2);
        $estimatedTotal = round($total, 2);
        $estimatedDiscount = round(max(0, $estimatedSubtotal - $estimatedTotal), 2);

        $completedCycles = (int) ($sub->completed_cycles_count ?? 0);
        $discountStartsAtCycle = max(1, (int) ($sub->discount_starts_at_cycle ?? 1));
        $nextCycleNumber = $completedCycles + 1;
        $discountActiveOnNextCycle = $nextCycleNumber >= $discountStartsAtCycle;
        $estimatedNextCycleTotal = $discountActiveOnNextCycle ? $estimatedTotal : $estimatedSubtotal;
        $estimatedNextCycleDiscount = $discountActiveOnNextCycle ? $estimatedDiscount : 0.0;

        $address = $sub->preferredShippingAddress;
        $card = $sub->paymentMethod;

        return [
            'id' => $sub->id,
            'uuid' => $sub->uuid,
            'status' => $sub->status->value,
            'status_label' => $sub->status->label(),
            'interval_days' => $sub->interval_days,
            'next_billing_date' => $sub->next_billing_date?->toDateString(),
            'paused_until' => $sub->paused_until?->toDateString(),
            'cancelled_at' => $sub->cancelled_at?->toIso8601String(),
            'cancellation_reason' => $sub->cancellation_reason,
            'completed_cycles_count' => $completedCycles,
            'discount_starts_at_cycle' => $discountStartsAtCycle,
            'discount_active_on_next_cycle' => $discountActiveOnNextCycle,
            'payment_gateway' => $sub->payment_gateway instanceof PaymentGatewayEnum
                ? $sub->payment_gateway->value
                : $sub->payment_gateway,
            'shipping_address' => $address ? [
                'id' => $address->id,
                'label' => $address->label,
                'recipient_name' => $address->recipient_name,
                'street' => $address->street,
                'ext_number' => $address->ext_number,
                'neighborhood' => $address->neighborhood,
                'city' => $address->city,
                'state_name' => $address->state_name,
                'postal_code' => $address->postal_code,
            ] : null,
            'payment_method' => $card ? [
                'id' => $card->id,
                'card_brand' => $card->card_brand,
                'card_last_four' => $card->card_last_four,
                'exp_month' => $card->exp_month,
                'exp_year' => $card->exp_year,
            ] : null,
            'items' => $items,
            'estimated_subtotal_mxn' => $estimatedSubtotal,
            'estimated_discount_mxn' => $estimatedNextCycleDiscount,
            'estimated_total_mxn' => $estimatedNextCycleTotal,
            'estimated_recurring_total_mxn' => $estimatedTotal,
            'estimated_next_cycle_total_mxn' => $estimatedNextCycleTotal,
            'created_at' => $sub->created_at?->toIso8601String(),
        ];
    }
}
