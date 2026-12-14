<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Checkout;

use App\DTOs\Checkout\CheckoutRequestDTO;
use App\Enums\PaymentGatewayEnum;
use App\Enums\PaymentMethodTypeEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PlaceOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $isGuest = empty($this->user());

        return [
            'gateway' => ['required', Rule::enum(PaymentGatewayEnum::class)],
            'payment_method_type' => [
                'required',
                Rule::in([
                    PaymentMethodTypeEnum::Card->value,
                    PaymentMethodTypeEnum::SpeiTransfer->value,
                ]),
            ],
            'shipping_address' => ['required', 'array'],
            'shipping_address.recipient_name' => ['required', 'string', 'max:150'],
            'shipping_address.recipient_phone' => ['required', 'string', 'max:30'],
            'shipping_address.street' => ['required', 'string', 'max:150'],
            'shipping_address.ext_number' => ['required', 'string', 'max:30'],
            'shipping_address.int_number' => ['nullable', 'string', 'max:30'],
            'shipping_address.neighborhood' => ['required', 'string', 'max:120'],
            'shipping_address.city' => ['required', 'string', 'max:100'],
            'shipping_address.state_code' => ['required', 'string', 'max:10'],
            'shipping_address.state_name' => ['required', 'string', 'max:100'],
            'shipping_address.postal_code' => ['required', 'string', 'max:10'],
            'shipping_address.country_code' => ['nullable', 'string', 'max:2'],
            'shipping_address.delivery_references' => ['nullable', 'string', 'max:255'],
            'customer_notes' => ['nullable', 'string', 'max:500'],
            'requires_cfdi_invoice' => ['nullable', 'boolean'],
            'tax_profile_id' => ['nullable', 'exists:tax_profiles,id'],
            'guest_name' => [$isGuest ? 'required' : 'nullable', 'string', 'max:150'],
            'guest_email' => [$isGuest ? 'required' : 'nullable', 'email', 'max:150'],
            'guest_phone' => [$isGuest ? 'required' : 'nullable', 'string', 'max:30'],
            'saved_payment_method_id' => ['nullable', 'exists:customer_payment_methods,id'],
        ];
    }

    public function messages(): array
    {
        return [
            'payment_method_type.in' => 'Por el momento solo aceptamos pago con tarjeta o transferencia SPEI.',
        ];
    }

    public function toDTO(): CheckoutRequestDTO
    {
        return CheckoutRequestDTO::fromArray($this->validated());
    }
}

