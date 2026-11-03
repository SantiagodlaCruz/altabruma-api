<?php

declare(strict_types=1);

namespace App\DTOs\Checkout;

use App\Enums\PaymentStatusEnum;

readonly class PaymentIntentResultDTO
{
    public function __construct(
        public string $gatewayPaymentIntentId,
        public PaymentStatusEnum $status,
        public ?string $clientSecret = null,
        public ?string $checkoutUrl = null,
        public ?string $speiClabeReference = null,
        public ?string $speiBankName = null,
        public ?string $cashVoucherReference = null,
        public ?string $cashVoucherUrl = null,
        public ?string $expiresAt = null,
        public ?array $rawResponse = null,
    ) {}
}

