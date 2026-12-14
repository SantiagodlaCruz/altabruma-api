<?php

declare(strict_types=1);

namespace App\Actions\Subscriptions;

use App\Enums\SubscriptionStatusEnum;
use App\Models\Address;
use App\Models\CustomerPaymentMethod;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\SubscriptionItem;
use App\Models\User;
use App\Services\Subscriptions\SubscriptionEligibilityService;
use Illuminate\Support\Str;

class ActivateSubscriptionFromOrderAction
{
    public function __construct(
        private readonly SubscriptionEligibilityService $eligibilityService,
    ) {}

    public function execute(Order $order, Payment $payment, ?array $cardDetails = null): ?Subscription
    {
        if (! $order->user_id || $order->subscription_id !== null) {
            return $order->subscription;
        }

        $order->loadMissing(['user', 'items.variant.product']);

        $subItems = $order->items->where('is_subscription', true);
        if ($subItems->isEmpty()) {
            return null;
        }

        /** @var User $user */
        $user = $order->user;

        // Evaluar elegibilidad antes de crear nuevas suscripciones
        $eligibility = $this->eligibilityService->evaluate($user);
        $discountStartsAtCycle = (int) $eligibility['discount_starts_at_cycle'];

        $address = $this->resolveShippingAddress($user, $order);
        $paymentMethod = $this->resolvePaymentMethod($user, $payment, $cardDetails);

        $groupedByInterval = $subItems->groupBy(
            fn ($item): int => max(7, (int) ($item->subscription_interval_days ?: 30))
        );

        $firstSubscription = null;

        foreach ($groupedByInterval as $intervalDays => $itemsGroup) {
            $subscription = Subscription::create([
                'user_id' => $user->id,
                'status' => SubscriptionStatusEnum::Active,
                'interval_days' => (int) $intervalDays,
                'next_billing_date' => now()->addDays((int) $intervalDays)->toDateString(),
                'preferred_shipping_address_id' => $address->id,
                'payment_gateway' => $payment->gateway,
                'customer_payment_method_id' => $paymentMethod->id,
                'failed_attempts_count' => 0,
                'completed_cycles_count' => 1,
                'discount_starts_at_cycle' => $discountStartsAtCycle,
            ]);

            foreach ($itemsGroup as $orderItem) {
                $variant = $orderItem->variant;
                $product = $variant?->product;
                $discountPercent = ($product && (float) $product->subscription_discount_percent > 0)
                    ? (float) $product->subscription_discount_percent
                    : 10.00;

                SubscriptionItem::create([
                    'subscription_id' => $subscription->id,
                    'product_variant_id' => $orderItem->product_variant_id,
                    'quantity' => $orderItem->quantity,
                    'unit_price_locked_mxn' => $variant?->base_price_mxn ?? $orderItem->unit_price_mxn,
                    'discount_percent' => $discountPercent,
                ]);
            }

            if ($firstSubscription === null) {
                $firstSubscription = $subscription;
            }
        }

        if ($firstSubscription) {
            $order->update(['subscription_id' => $firstSubscription->id]);
        }

        return $firstSubscription;
    }

    private function resolveShippingAddress(User $user, Order $order): Address
    {
        $existing = $user->addresses()
            ->orderByDesc('is_default_shipping')
            ->latest('id')
            ->first();

        if ($existing) {
            return $existing;
        }

        $snap = (array) $order->shipping_address_snapshot;

        return Address::create([
            'user_id' => $user->id,
            'label' => 'Envío Suscripción',
            'recipient_name' => (string) ($snap['recipient_name'] ?? $user->name),
            'recipient_phone' => (string) ($snap['recipient_phone'] ?? ($user->phone ?? '0000000000')),
            'street' => (string) ($snap['street'] ?? ''),
            'ext_number' => (string) ($snap['ext_number'] ?? 'S/N'),
            'int_number' => $snap['int_number'] ?? null,
            'neighborhood' => (string) ($snap['neighborhood'] ?? ''),
            'city' => (string) ($snap['city'] ?? ''),
            'municipality' => (string) ($snap['municipality'] ?? ($snap['city'] ?? '')),
            'state_code' => (string) ($snap['state_code'] ?? 'CHIS'),
            'state_name' => (string) ($snap['state_name'] ?? 'Chiapas'),
            'postal_code' => (string) ($snap['postal_code'] ?? '29000'),
            'country_code' => (string) ($snap['country_code'] ?? 'MX'),
            'delivery_references' => $snap['delivery_references'] ?? null,
            'is_default_shipping' => true,
        ]);
    }

    private function resolvePaymentMethod(User $user, Payment $payment, ?array $cardDetails = null): CustomerPaymentMethod
    {
        if (empty($user->stripe_customer_id)) {
            $user->update([
                'stripe_customer_id' => 'cus_sim_' . Str::lower(Str::random(14)),
            ]);
        }

        $gatewayPmId = ! empty($cardDetails['gateway_payment_method_id'])
            ? (string) $cardDetails['gateway_payment_method_id']
            : null;

        if ($gatewayPmId !== null) {
            $existingByGateway = CustomerPaymentMethod::where('user_id', $user->id)
                ->where('gateway_payment_method_id', $gatewayPmId)
                ->first();

            if ($existingByGateway) {
                return $existingByGateway;
            }

            $hasAny = $user->paymentMethods()->exists();

            return CustomerPaymentMethod::create([
                'user_id' => $user->id,
                'gateway' => $payment->gateway,
                'gateway_customer_id' => $user->stripe_customer_id,
                'gateway_payment_method_id' => $gatewayPmId,
                'card_brand' => $this->normalizeBrand($cardDetails['card_brand'] ?? null),
                'card_last_four' => (string) ($cardDetails['card_last_four'] ?? '4242'),
                'exp_month' => (int) ($cardDetails['exp_month'] ?? 12),
                'exp_year' => (int) ($cardDetails['exp_year'] ?? ((int) now()->year + 2)),
                'is_default' => ! $hasAny,
            ]);
        }

        $defaultMethod = $user->paymentMethods()
            ->orderByDesc('is_default')
            ->latest('id')
            ->first();

        if ($defaultMethod) {
            return $defaultMethod;
        }

        return CustomerPaymentMethod::create([
            'user_id' => $user->id,
            'gateway' => $payment->gateway,
            'gateway_customer_id' => $user->stripe_customer_id,
            'gateway_payment_method_id' => 'pm_sim_' . Str::lower(Str::random(18)),
            'card_brand' => $this->normalizeBrand($cardDetails['card_brand'] ?? null),
            'card_last_four' => (string) ($cardDetails['card_last_four'] ?? '4242'),
            'exp_month' => (int) ($cardDetails['exp_month'] ?? 12),
            'exp_year' => (int) ($cardDetails['exp_year'] ?? ((int) now()->year + 2)),
            'is_default' => true,
        ]);
    }

    private function normalizeBrand(?string $brand): string
    {
        $normalized = strtolower((string) $brand);

        return in_array($normalized, ['visa', 'mastercard', 'amex', 'carnet', 'other'], true)
            ? $normalized
            : ($normalized !== '' ? 'other' : 'visa');
    }
}
