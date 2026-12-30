<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\PaymentGatewayEnum;
use App\Enums\PaymentMethodTypeEnum;
use App\Enums\PaymentStatusEnum;
use App\Models\Payment;
use App\Services\Payments\Gateways\StripeGatewayService;
use App\Services\Payments\StripeFeeCalculator;
use Illuminate\Console\Command;
use Throwable;

class SyncStripePaymentFeesCommand extends Command
{
    protected $signature = 'payments:sync-stripe-fees {--force : Recalcular incluso pagos que ya tienen net_received_mxn}';

    protected $description = 'Sincroniza comisiones reales de Stripe (o estima Stripe México) para pagos confirmados previos.';

    public function handle(StripeGatewayService $stripeGateway): int
    {
        $force = (bool) $this->option('force');

        $query = Payment::query()
            ->where('gateway', PaymentGatewayEnum::Stripe->value)
            ->where('status', PaymentStatusEnum::Succeeded->value)
            ->orderBy('id');

        if (! $force) {
            $query->whereNull('net_received_mxn');
        }

        $payments = $query->get();

        if ($payments->isEmpty()) {
            $this->info('No hay pagos de Stripe pendientes por sincronizar.');

            return self::SUCCESS;
        }

        $updated = 0;
        $fromStripe = 0;
        $estimated = 0;

        foreach ($payments as $payment) {
            $feeBreakdown = null;
            $resolvedChargeId = $payment->gateway_charge_id;
            $amountMxn = (float) $payment->amount_mxn;

            $isLivePi = $stripeGateway->isLiveStripeConfigured()
                && is_string($payment->gateway_payment_intent_id)
                && str_starts_with($payment->gateway_payment_intent_id, 'pi_');

            if ($isLivePi) {
                try {
                    $details = $stripeGateway->retrievePaymentIntentDetails($payment->gateway_payment_intent_id);
                    $feeBreakdown = $details['fee_breakdown'] ?? null;
                    if (! empty($details['charge_id']) && empty($resolvedChargeId)) {
                        $resolvedChargeId = $details['charge_id'];
                    }
                } catch (Throwable) {
                    $feeBreakdown = null;
                }
            }

            if ($feeBreakdown === null && is_string($resolvedChargeId) && $resolvedChargeId !== '') {
                $feeBreakdown = $stripeGateway->tryFetchChargeFeeBreakdown(
                    $resolvedChargeId,
                    $amountMxn,
                    is_array($payment->raw_gateway_response) ? $payment->raw_gateway_response : null
                );
            }

            if ($feeBreakdown === null) {
                $isManualOutsideGateway = $payment->payment_method_type === PaymentMethodTypeEnum::SpeiTransfer
                    && (($payment->raw_gateway_response['mode'] ?? 'sandbox') !== 'stripe');

                $feeBreakdown = StripeFeeCalculator::estimateForStripeMexico(
                    $payment->payment_method_type,
                    $amountMxn,
                    $isManualOutsideGateway
                );
                $estimated++;
            } else {
                $fromStripe++;
            }

            $payment->update([
                'gateway_charge_id' => $resolvedChargeId,
                'gateway_fee_mxn' => $feeBreakdown['gateway_fee_mxn'],
                'gateway_fee_vat_mxn' => $feeBreakdown['gateway_fee_vat_mxn'],
                'net_received_mxn' => $feeBreakdown['net_received_mxn'],
            ]);

            $updated++;
        }

        $this->info("Sincronización completada: {$updated} pago(s) actualizados ({$fromStripe} desde Stripe, {$estimated} estimados).");

        return self::SUCCESS;
    }
}
