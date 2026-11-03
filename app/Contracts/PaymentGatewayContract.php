<?php

declare(strict_types=1);

namespace App\Contracts;

use App\DTOs\Checkout\PaymentIntentResultDTO;
use App\Enums\PaymentMethodTypeEnum;
use App\Models\CustomerPaymentMethod;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Http\Request;

interface PaymentGatewayContract
{
    public function createPaymentIntent(
        Order $order,
        PaymentMethodTypeEnum $methodType,
        ?CustomerPaymentMethod $savedCard = null
    ): PaymentIntentResultDTO;

    public function createOrGetCustomer(User $user): string;

    public function attachPaymentMethod(User $user, string $gatewayToken): CustomerPaymentMethod;

    public function chargeRecurringSubscription(
        Order $renewalOrder,
        CustomerPaymentMethod $paymentMethod
    ): PaymentIntentResultDTO;

    public function refundPayment(Payment $payment, float $amountMxn, string $reason): bool;

    public function verifyAndParseWebhook(Request $request): array;
}

