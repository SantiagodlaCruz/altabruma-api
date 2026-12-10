<?php

namespace App\Services\Subscriptions;

use App\Enums\SubscriptionStatusEnum;
use App\Models\Subscription;
use App\Models\User;

class SubscriptionEligibilityService
{
    public const int MIN_CYCLES_BEFORE_FREE_CANCEL = 2;

    public const int REPEAT_SUBSCRIPTION_DISCOUNT_START_CYCLE = 2;

    /**
     * Evalúa si un usuario puede suscribirse y en qué ciclo aplica su descuento.
     *
     * Regla 4: Solo cuentas autenticadas pueden suscribirse (y pagar con tarjeta).
     * Regla Anti-Abuso estilo Amazon: Si el cliente canceló una suscripción previa
     * con menos de 2 entregas pagadas/completadas, su próxima suscripción paga precio
     * regular en la 1.ª entrega y activa el 10% de descuento a partir de la 2.ª entrega.
     *
     * @return array{
     *   requires_account: bool,
     *   requires_card: bool,
     *   has_first_cycle_discount: bool,
     *   discount_starts_at_cycle: int,
     *   min_cycles_before_free_cancel: int,
     *   early_cancellations_count: int,
     *   restriction_reason: string|null
     * }
     */
    public function evaluate(?User $user): array
    {
        if (! $user) {
            return [
                'requires_account' => true,
                'requires_card' => true,
                'has_first_cycle_discount' => true,
                'discount_starts_at_cycle' => 1,
                'min_cycles_before_free_cancel' => self::MIN_CYCLES_BEFORE_FREE_CANCEL,
                'early_cancellations_count' => 0,
                'restriction_reason' => 'Las suscripciones requieren una cuenta registrada y pago con tarjeta.',
            ];
        }

        $earlyCancellations = Subscription::query()
            ->where('user_id', $user->id)
            ->where('status', SubscriptionStatusEnum::Cancelled)
            ->withCount([
                'orders as paid_orders_count' => fn ($q) => $q->whereNotNull('paid_at'),
            ])
            ->get(['id', 'completed_cycles_count'])
            ->filter(function (Subscription $sub): bool {
                $effectiveCycles = max(
                    (int) $sub->completed_cycles_count,
                    (int) ($sub->paid_orders_count ?? 0)
                );

                return $effectiveCycles < self::MIN_CYCLES_BEFORE_FREE_CANCEL;
            })
            ->count();

        $hasFirstCycleDiscount = $earlyCancellations === 0;
        $discountStartsAtCycle = $hasFirstCycleDiscount
            ? 1
            : self::REPEAT_SUBSCRIPTION_DISCOUNT_START_CYCLE;

        return [
            'requires_account' => false,
            'requires_card' => true,
            'has_first_cycle_discount' => $hasFirstCycleDiscount,
            'discount_starts_at_cycle' => $discountStartsAtCycle,
            'min_cycles_before_free_cancel' => self::MIN_CYCLES_BEFORE_FREE_CANCEL,
            'early_cancellations_count' => $earlyCancellations,
            'restriction_reason' => $hasFirstCycleDiscount
                ? null
                : 'Cancelaste una suscripción antes de completar 2 entregas. Tu próxima suscripción se cobrará a precio regular en la 1.ª entrega y activará el 10% de descuento a partir de la 2.ª entrega.',
        ];
    }

    public function isEligibleForFirstCycleDiscount(?User $user): bool
    {
        return $this->evaluate($user)['has_first_cycle_discount'];
    }
}
