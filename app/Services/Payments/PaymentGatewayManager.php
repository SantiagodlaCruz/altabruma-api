<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\PaymentGatewayContract;
use App\Enums\PaymentGatewayEnum;
use App\Exceptions\PaymentGatewayException;
use App\Services\Payments\Gateways\CheqpayGatewayService;
use App\Services\Payments\Gateways\MercadoPagoGatewayService;
use App\Services\Payments\Gateways\StripeGatewayService;
use Illuminate\Contracts\Container\Container;

class PaymentGatewayManager
{
    public function __construct(
        protected Container $container
    ) {}

    public function resolve(PaymentGatewayEnum $gateway): PaymentGatewayContract
    {
        return match ($gateway) {
            PaymentGatewayEnum::Stripe => $this->container->make(StripeGatewayService::class),
            PaymentGatewayEnum::MercadoPago => $this->container->make(MercadoPagoGatewayService::class),
            PaymentGatewayEnum::Cheqpay => $this->container->make(CheqpayGatewayService::class),
            default => throw new PaymentGatewayException("Pasarela de pago [{$gateway->value}] no configurada."),
        };
    }
}

