<?php

declare(strict_types=1);

namespace App\Services\Payments\Gateways;

use App\Contracts\PaymentGatewayContract;
use App\DTOs\Checkout\PaymentIntentResultDTO;
use App\Enums\PaymentGatewayEnum;
use App\Enums\PaymentMethodTypeEnum;
use App\Enums\PaymentStatusEnum;
use App\Models\CustomerPaymentMethod;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class CheqpayGatewayService implements PaymentGatewayContract
{
    public function createPaymentIntent(
        Order $order,
        PaymentMethodTypeEnum $methodType,
        ?CustomerPaymentMethod $savedCard = null
    ): PaymentIntentResultDTO {
        $speiClabe = '710' . str_pad((string) $order->id, 12, '0', STR_PAD_LEFT);
        $intentId = 'chq_' . Str::random(18);

        return new PaymentIntentResultDTO(
            gatewayPaymentIntentId: $intentId,
            status: PaymentStatusEnum::Pending,
            speiClabeReference: $speiClabe,
            speiBankName: 'Cheqpay / Banco Bancrea',
            expiresAt: now()->addHours(24)->toIso8601String(),
            rawResponse: [
                'clabe' => $speiClabe,
                'bank' => 'Bancrea',
                'order_id' => $order->id,
            ]
        );
    }

    public function createOrGetCustomer(User $user): string
    {
        return $user->cheqpay_customer_id ?: 'chq_cus_' . Str::random(12);
    }

    public function attachPaymentMethod(User $user, string $gatewayToken): CustomerPaymentMethod
    {
        return CustomerPaymentMethod::create([
            'user_id' => $user->id,
            'gateway' => PaymentGatewayEnum::Cheqpay,
            'gateway_customer_id' => $this->createOrGetCustomer($user),
            'gateway_payment_method_id' => $gatewayToken,
            'card_brand' => 'Visa',
            'card_last_four' => '1111',
            'exp_month' => 5,
            'exp_year' => 2028,
            'is_default' => true,
        ]);
    }

    public function chargeRecurringSubscription(
        Order $renewalOrder,
        CustomerPaymentMethod $paymentMethod
    ): PaymentIntentResultDTO {
        return new PaymentIntentResultDTO(
            gatewayPaymentIntentId: 'chq_sub_' . Str::random(16),
            status: PaymentStatusEnum::Succeeded
        );
    }

    public function refundPayment(Payment $payment, float $amountMxn, string $reason): bool
    {
        return true;
    }

    public function verifyAndParseWebhook(Request $request): array
    {
        $payload = $request->all();
        $eventId = (string) ($payload['event_id'] ?? ('chq_evt_' . Str::random(16)));

        return [
            'gateway' => PaymentGatewayEnum::Cheqpay,
            'external_event_id' => $eventId,
            'event_type' => $payload['event'] ?? 'spei.deposit',
            'payment_intent_id' => (string) ($payload['transaction_id'] ?? $eventId),
            'charge_id' => null,
            'amount_received' => isset($payload['amount']) ? (float) $payload['amount'] : null,
            'status' => 'succeeded',
            'payload' => $payload,
        ];
    }
}

