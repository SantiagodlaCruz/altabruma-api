<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Enums\PaymentMethodTypeEnum;

class StripeFeeCalculator
{
    /**
     * Extrae la comisión real e IVA desde un objeto `balance_transaction` de Stripe.
     *
     * @param  array<string, mixed>  $tx
     * @return array{gateway_fee_mxn: float, gateway_fee_vat_mxn: float, net_received_mxn: float, is_estimated: bool}|null
     */
    public static function fromBalanceTransaction(array $tx, float $amountMxn): ?array
    {
        if (! isset($tx['fee']) || ! is_numeric($tx['fee'])) {
            return null;
        }

        $totalFeeMxn = round(((float) $tx['fee']) / 100, 2);
        $feeDetails = $tx['fee_details'] ?? null;

        if (is_array($feeDetails) && $feeDetails !== []) {
            $taxCents = 0.0;
            $baseCents = 0.0;

            foreach ($feeDetails as $detail) {
                if (! is_array($detail) || ! isset($detail['amount']) || ! is_numeric($detail['amount'])) {
                    continue;
                }

                if (($detail['type'] ?? '') === 'tax') {
                    $taxCents += (float) $detail['amount'];
                } else {
                    $baseCents += (float) $detail['amount'];
                }
            }

            $baseFeeMxn = round($baseCents / 100, 2);
            $vatMxn = round($taxCents / 100, 2);
        } elseif ($totalFeeMxn > 0) {
            $baseFeeMxn = round($totalFeeMxn / 1.16, 2);
            $vatMxn = round($totalFeeMxn - $baseFeeMxn, 2);
        } else {
            $baseFeeMxn = 0.0;
            $vatMxn = 0.0;
        }

        $netMxn = isset($tx['net']) && is_numeric($tx['net'])
            ? round(((float) $tx['net']) / 100, 2)
            : round(max(0.0, $amountMxn - $baseFeeMxn - $vatMxn), 2);

        return [
            'gateway_fee_mxn' => $baseFeeMxn,
            'gateway_fee_vat_mxn' => $vatMxn,
            'net_received_mxn' => $netMxn,
            'is_estimated' => false,
        ];
    }

    /**
     * Estima la comisión estándar de Stripe México (con IVA 16% sobre la comisión).
     * Se usa en modo sandbox, cuando Stripe no ha devuelto aún `balance_transaction`,
     * o para previsualizar el neto de pedidos pendientes de pago.
     *
     * @return array{gateway_fee_mxn: float, gateway_fee_vat_mxn: float, net_received_mxn: float, is_estimated: bool}
     */
    public static function estimateForStripeMexico(
        PaymentMethodTypeEnum $methodType,
        float $amountMxn,
        bool $isManualOutsideGateway = false
    ): array {
        if ($amountMxn <= 0 || $isManualOutsideGateway) {
            return [
                'gateway_fee_mxn' => 0.00,
                'gateway_fee_vat_mxn' => 0.00,
                'net_received_mxn' => round(max(0.0, $amountMxn), 2),
                'is_estimated' => false,
            ];
        }

        [$base, $vat] = match ($methodType) {
            PaymentMethodTypeEnum::Card => (function () use ($amountMxn): array {
                $b = round(($amountMxn * 0.036) + 3.00, 2);
                return [$b, round($b * 0.16, 2)];
            })(),
            PaymentMethodTypeEnum::SpeiTransfer => [7.00, 1.12],
            default => (function () use ($amountMxn): array {
                $b = round(($amountMxn * 0.04) + 3.00, 2);
                return [$b, round($b * 0.16, 2)];
            })(),
        };

        $net = round(max(0.0, $amountMxn - $base - $vat), 2);

        return [
            'gateway_fee_mxn' => $base,
            'gateway_fee_vat_mxn' => $vat,
            'net_received_mxn' => $net,
            'is_estimated' => true,
        ];
    }
}
