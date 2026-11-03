<?php

declare(strict_types=1);

namespace App\DTOs\Checkout;

use App\Enums\PaymentGatewayEnum;
use App\Enums\PaymentMethodTypeEnum;

readonly class CheckoutRequestDTO
{
    public function __construct(
        public PaymentGatewayEnum $gateway,
        public PaymentMethodTypeEnum $paymentMethodType,
        public array $shippingAddress,
        public ?string $customerNotes = null,
        public bool $requiresCfdiInvoice = false,
        public ?int $taxProfileId = null,
        public ?string $guestName = null,
        public ?string $guestEmail = null,
        public ?string $guestPhone = null,
        public ?int $savedPaymentMethodId = null,
        public ?string $couponCode = null,
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            gateway: PaymentGatewayEnum::from((string) $data['gateway']),
            paymentMethodType: PaymentMethodTypeEnum::from((string) $data['payment_method_type']),
            shippingAddress: (array) $data['shipping_address'],
            customerNotes: $data['customer_notes'] ?? null,
            requiresCfdiInvoice: (bool) ($data['requires_cfdi_invoice'] ?? false),
            taxProfileId: isset($data['tax_profile_id']) ? (int) $data['tax_profile_id'] : null,
            guestName: $data['guest_name'] ?? null,
            guestEmail: $data['guest_email'] ?? null,
            guestPhone: $data['guest_phone'] ?? null,
            savedPaymentMethodId: isset($data['saved_payment_method_id']) ? (int) $data['saved_payment_method_id'] : null,
            couponCode: $data['coupon_code'] ?? null,
        );
    }
}

