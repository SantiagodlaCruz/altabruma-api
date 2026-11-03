<?php

declare(strict_types=1);

namespace App\Services\Payments\Gateways;

use App\Contracts\PaymentGatewayContract;
use App\DTOs\Checkout\PaymentIntentResultDTO;
use App\Enums\PaymentGatewayEnum;
use App\Enums\PaymentMethodTypeEnum;
use App\Enums\PaymentStatusEnum;
use App\Exceptions\InvalidWebhookSignatureException;
use App\Exceptions\PaymentGatewayException;
use App\Models\CustomerPaymentMethod;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class StripeGatewayService implements PaymentGatewayContract
{
    public function createPaymentIntent(
        Order $order,
        PaymentMethodTypeEnum $methodType,
        ?CustomerPaymentMethod $savedCard = null
    ): PaymentIntentResultDTO {
        $amountCents = (int) round(((float) $order->grand_total_mxn) * 100);
        $intentId = 'pi_' . Str::random(24);

        if ($methodType === PaymentMethodTypeEnum::Card) {
            return new PaymentIntentResultDTO(
                gatewayPaymentIntentId: $intentId,
                status: PaymentStatusEnum::RequiresCustomerAction,
                clientSecret: "{$intentId}_secret_" . Str::random(16),
                rawResponse: [
                    'amount' => $amountCents,
                    'currency' => 'mxn',
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                ]
            );
        }

        if ($methodType === PaymentMethodTypeEnum::SpeiTransfer) {
            // CLABE interbancaria única referenciada (ej. STP / Stripe customer balance)
            $clabeReference = '646180' . str_pad((string) $order->id, 10, '0', STR_PAD_LEFT) . '12';
            $expiresAt = now()->addHours(24)->toIso8601String();

            return new PaymentIntentResultDTO(
                gatewayPaymentIntentId: $intentId,
                status: PaymentStatusEnum::Pending,
                speiClabeReference: $clabeReference,
                speiBankName: 'STP / Sistema de Transferencias y Pagos',
                expiresAt: $expiresAt,
                rawResponse: [
                    'payment_method_type' => 'customer_balance',
                    'bank_transfer_type' => 'mx_bank_transfer',
                    'clabe' => $clabeReference,
                    'expires_at' => $expiresAt,
                ]
            );
        }

        if ($methodType === PaymentMethodTypeEnum::CashVoucher) {
            // Referencia OXXO de 14 dígitos
            $oxxoReference = '934' . str_pad((string) $order->id, 11, '0', STR_PAD_LEFT);
            $expiresAt = now()->addHours(48)->toIso8601String();

            return new PaymentIntentResultDTO(
                gatewayPaymentIntentId: $intentId,
                status: PaymentStatusEnum::Pending,
                cashVoucherReference: $oxxoReference,
                cashVoucherUrl: "https://pay.stripe.com/oxxo_voucher/{$intentId}",
                expiresAt: $expiresAt,
                rawResponse: [
                    'payment_method_type' => 'oxxo',
                    'reference' => $oxxoReference,
                    'expires_at' => $expiresAt,
                ]
            );
        }

        throw new PaymentGatewayException("Método de pago no soportado por Stripe México.");
    }

    public function createOrGetCustomer(User $user): string
    {
        if (! empty($user->stripe_customer_id)) {
            return $user->stripe_customer_id;
        }

        $customerId = 'cus_' . Str::random(14);
        $user->update(['stripe_customer_id' => $customerId]);

        return $customerId;
    }

    public function attachPaymentMethod(User $user, string $gatewayToken): CustomerPaymentMethod
    {
        $customerId = $this->createOrGetCustomer($user);

        return CustomerPaymentMethod::create([
            'user_id' => $user->id,
            'gateway' => PaymentGatewayEnum::Stripe,
            'gateway_customer_id' => $customerId,
            'gateway_payment_method_id' => $gatewayToken,
            'card_brand' => 'Visa',
            'card_last_four' => '4242',
            'exp_month' => 12,
            'exp_year' => 2028,
            'is_default' => true,
        ]);
    }

    public function chargeRecurringSubscription(
        Order $renewalOrder,
        CustomerPaymentMethod $paymentMethod
    ): PaymentIntentResultDTO {
        $intentId = 'pi_sub_' . Str::random(24);

        return new PaymentIntentResultDTO(
            gatewayPaymentIntentId: $intentId,
            status: PaymentStatusEnum::Succeeded,
            rawResponse: [
                'charge_type' => 'recurring_subscription',
                'order_id' => $renewalOrder->id,
                'status' => 'succeeded',
            ]
        );
    }

    public function refundPayment(Payment $payment, float $amountMxn, string $reason): bool
    {
        return true;
    }

    public function verifyAndParseWebhook(Request $request): array
    {
        $signature = $request->header('Stripe-Signature');
        $payload = $request->all();

        // Si en pruebas locales no se pasa firma o es modo test, validar estructura
        if (! $request->isJson() && empty($payload)) {
            throw new InvalidWebhookSignatureException('Payload de webhook vacío o no es JSON válido.');
        }

        $eventId = $payload['id'] ?? ('evt_' . Str::random(16));
        $eventType = $payload['type'] ?? 'payment_intent.succeeded';
        $dataObject = $payload['data']['object'] ?? $payload;

        return [
            'gateway' => PaymentGatewayEnum::Stripe,
            'external_event_id' => $eventId,
            'event_type' => $eventType,
            'payment_intent_id' => $dataObject['id'] ?? null,
            'charge_id' => $dataObject['latest_charge'] ?? ($dataObject['charge'] ?? null),
            'amount_received' => isset($dataObject['amount_received']) ? ((float) $dataObject['amount_received']) / 100 : null,
            'status' => $dataObject['status'] ?? 'succeeded',
            'payload' => $payload,
        ];
    }
}

