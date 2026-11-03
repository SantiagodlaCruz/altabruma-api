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

class MercadoPagoGatewayService implements PaymentGatewayContract
{
    public function createPaymentIntent(
        Order $order,
        PaymentMethodTypeEnum $methodType,
        ?CustomerPaymentMethod $savedCard = null
    ): PaymentIntentResultDTO {
        $preferenceId = 'mp_pref_' . Str::random(18);

        return new PaymentIntentResultDTO(
            gatewayPaymentIntentId: $preferenceId,
            status: PaymentStatusEnum::RequiresCustomerAction,
            checkoutUrl: "https://www.mercadopago.com.mx/checkout/v1/redirect?pref_id={$preferenceId}",
            rawResponse: [
                'preference_id' => $preferenceId,
                'order_number' => $order->order_number,
            ]
        );
    }

    public function createOrGetCustomer(User $user): string
    {
        return $user->mercadopago_customer_id ?: 'mp_cus_' . Str::random(12);
    }

    public function attachPaymentMethod(User $user, string $gatewayToken): CustomerPaymentMethod
    {
        return CustomerPaymentMethod::create([
            'user_id' => $user->id,
            'gateway' => PaymentGatewayEnum::MercadoPago,
            'gateway_customer_id' => $this->createOrGetCustomer($user),
            'gateway_payment_method_id' => $gatewayToken,
            'card_brand' => 'Mastercard',
            'card_last_four' => '5555',
            'exp_month' => 10,
            'exp_year' => 2029,
            'is_default' => true,
        ]);
    }

    public function chargeRecurringSubscription(
        Order $renewalOrder,
        CustomerPaymentMethod $paymentMethod
    ): PaymentIntentResultDTO {
        return new PaymentIntentResultDTO(
            gatewayPaymentIntentId: 'mp_sub_' . Str::random(16),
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
        $eventId = (string) ($payload['id'] ?? ('mp_evt_' . Str::random(16)));

        return [
            'gateway' => PaymentGatewayEnum::MercadoPago,
            'external_event_id' => $eventId,
            'event_type' => $payload['type'] ?? 'payment.created',
            'payment_intent_id' => (string) ($payload['data']['id'] ?? $eventId),
            'charge_id' => null,
            'amount_received' => null,
            'status' => 'succeeded',
            'payload' => $payload,
        ];
    }
}

