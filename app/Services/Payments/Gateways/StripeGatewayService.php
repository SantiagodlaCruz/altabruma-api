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
use App\Services\Payments\StripeFeeCalculator;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;
use Stripe\Webhook;

class StripeGatewayService implements PaymentGatewayContract
{
    public function isLiveStripeConfigured(): bool
    {
        return ! empty(config('services.stripe.secret'));
    }

    protected function client(): StripeClient
    {
        return new StripeClient((string) config('services.stripe.secret'));
    }

    public function createPaymentIntent(
        Order $order,
        PaymentMethodTypeEnum $methodType,
        ?CustomerPaymentMethod $savedCard = null
    ): PaymentIntentResultDTO {
        $amountCents = (int) round(((float) $order->grand_total_mxn) * 100);
        $hasSubscription = $order->items()->where('is_subscription', true)->exists();

        if ($this->isLiveStripeConfigured() && $methodType === PaymentMethodTypeEnum::Card) {
            try {
                $params = [
                    'amount' => $amountCents,
                    'currency' => 'mxn',
                    'automatic_payment_methods' => ['enabled' => true],
                    'metadata' => [
                        'order_id' => (string) $order->id,
                        'order_number' => $order->order_number,
                        'has_subscription' => $hasSubscription ? '1' : '0',
                    ],
                ];

                $customerId = null;
                if ($order->user) {
                    $customerId = $this->createOrGetCustomer($order->user);
                    $params['customer'] = $customerId;
                }

                if ($hasSubscription) {
                    $params['setup_future_usage'] = 'off_session';
                }

                $hasRealSavedCard = $savedCard
                    && ! empty($savedCard->gateway_payment_method_id)
                    && ! str_starts_with($savedCard->gateway_payment_method_id, 'pm_sim_');

                if ($hasRealSavedCard) {
                    // Tarjeta ya guardada: cobrar directo off-session, sin volver a pedir Stripe Elements.
                    // Se desactivan redirects porque en este flujo no se envía return_url.
                    $params['automatic_payment_methods'] = [
                        'enabled' => true,
                        'allow_redirects' => 'never',
                    ];
                    $params['payment_method'] = $savedCard->gateway_payment_method_id;
                    $params['off_session'] = true;
                    $params['confirm'] = true;
                }

                $pi = $this->client()->paymentIntents->create(
                    $params,
                    ['idempotency_key' => "pi_order_{$order->id}_card"]
                );

                return new PaymentIntentResultDTO(
                    gatewayPaymentIntentId: $pi->id,
                    status: $pi->status === 'succeeded' ? PaymentStatusEnum::Succeeded : PaymentStatusEnum::RequiresCustomerAction,
                    clientSecret: $pi->client_secret,
                    rawResponse: [
                        'mode' => 'stripe',
                        'customer_id' => $customerId,
                        'amount' => $amountCents,
                        'currency' => 'mxn',
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                        'setup_future_usage' => $hasSubscription ? 'off_session' : null,
                        'charge_id' => is_string($pi->latest_charge ?? null) ? $pi->latest_charge : ($pi->latest_charge->id ?? null),
                    ]
                );
            } catch (ApiErrorException $e) {
                throw new PaymentGatewayException('No se pudo inicializar el intento de pago en Stripe: ' . $e->getMessage(), 0, $e);
            }
        }

        $intentId = 'pi_' . Str::random(24);

        if ($methodType === PaymentMethodTypeEnum::Card) {
            return new PaymentIntentResultDTO(
                gatewayPaymentIntentId: $intentId,
                status: PaymentStatusEnum::RequiresCustomerAction,
                clientSecret: "{$intentId}_secret_" . Str::random(16),
                rawResponse: [
                    'mode' => 'sandbox',
                    'amount' => $amountCents,
                    'currency' => 'mxn',
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'setup_future_usage' => $hasSubscription ? 'off_session' : null,
                ]
            );
        }

        if ($methodType === PaymentMethodTypeEnum::SpeiTransfer) {
            if ($this->isLiveStripeConfigured()) {
                try {
                    $customerId = $order->user
                        ? $this->createOrGetCustomer($order->user)
                        : $this->createOrGetGuestCustomer($order);

                    $customerEmail = $order->user?->email ?? $order->guest_email ?? '';
                    $customerName = $order->user?->name ?? $order->guest_name ?? '';

                    $pi = $this->client()->paymentIntents->create(
                        [
                            'amount' => $amountCents,
                            'currency' => 'mxn',
                            'customer' => $customerId,
                            'confirm' => true,
                            'automatic_payment_methods' => [
                                'enabled' => true,
                                'allow_redirects' => 'never',
                            ],
                            'payment_method_data' => [
                                'type' => 'customer_balance',
                            ],
                            'payment_method_options' => [
                                'customer_balance' => [
                                    'funding_type' => 'bank_transfer',
                                    'bank_transfer' => [
                                        'type' => 'mx_bank_transfer',
                                    ],
                                ],
                            ],
                            'metadata' => [
                                'order_id' => (string) $order->id,
                                'order_number' => $order->order_number,
                                'payment_method_type' => 'spei_transfer',
                                'customer_email' => (string) $customerEmail,
                                'customer_name' => (string) $customerName,
                            ],
                        ],
                        ['idempotency_key' => "pi_order_{$order->id}_spei"]
                    );

                    $instructions = $pi->next_action?->display_bank_transfer_instructions;
                    $financialAddresses = $instructions?->financial_addresses ?? [];
                    $speiInfo = null;

                    foreach ($financialAddresses as $addr) {
                        if (($addr->type ?? null) === 'spei' && isset($addr->spei)) {
                            $speiInfo = $addr->spei;
                            break;
                        }
                    }

                    $clabeReference = $speiInfo?->clabe ?? null;
                    $bankName = $speiInfo?->bank_name ?? 'STP / Sistema de Transferencias y Pagos';
                    $hostedUrl = $instructions?->hosted_instructions_url ?? null;
                    $expiresAt = now()->addHours(24)->toIso8601String();

                    if ($pi->status !== 'succeeded' && empty($clabeReference)) {
                        throw new PaymentGatewayException('Stripe no devolvió una CLABE SPEI. Verifica que "Transferencias bancarias (SPEI / MXN)" esté activado en Stripe Dashboard → Configuración → Métodos de pago.');
                    }

                    return new PaymentIntentResultDTO(
                        gatewayPaymentIntentId: $pi->id,
                        status: $pi->status === 'succeeded' ? PaymentStatusEnum::Succeeded : PaymentStatusEnum::Pending,
                        checkoutUrl: $hostedUrl,
                        speiClabeReference: $clabeReference,
                        speiBankName: $bankName,
                        expiresAt: $expiresAt,
                        rawResponse: [
                            'mode' => 'stripe',
                            'customer_id' => $customerId,
                            'reference' => $instructions?->reference ?? null,
                            'payment_method_type' => 'customer_balance',
                            'bank_transfer_type' => 'mx_bank_transfer',
                            'clabe' => $clabeReference,
                            'hosted_instructions_url' => $hostedUrl,
                            'expires_at' => $expiresAt,
                        ]
                    );
                } catch (ApiErrorException $e) {
                    throw new PaymentGatewayException('No se pudo generar la referencia SPEI en Stripe: ' . $e->getMessage(), 0, $e);
                }
            }

            $clabeReference = '646180' . str_pad((string) $order->id, 10, '0', STR_PAD_LEFT) . '12';
            $expiresAt = now()->addHours(24)->toIso8601String();

            return new PaymentIntentResultDTO(
                gatewayPaymentIntentId: $intentId,
                status: PaymentStatusEnum::Pending,
                speiClabeReference: $clabeReference,
                speiBankName: 'STP / Sistema de Transferencias y Pagos',
                expiresAt: $expiresAt,
                rawResponse: [
                    'mode' => 'sandbox',
                    'payment_method_type' => 'customer_balance',
                    'bank_transfer_type' => 'mx_bank_transfer',
                    'clabe' => $clabeReference,
                    'expires_at' => $expiresAt,
                ]
            );
        }

        if ($methodType === PaymentMethodTypeEnum::CashVoucher) {
            $oxxoReference = '934' . str_pad((string) $order->id, 11, '0', STR_PAD_LEFT);
            $expiresAt = now()->addHours(48)->toIso8601String();

            return new PaymentIntentResultDTO(
                gatewayPaymentIntentId: $intentId,
                status: PaymentStatusEnum::Pending,
                cashVoucherReference: $oxxoReference,
                cashVoucherUrl: "https://pay.stripe.com/oxxo_voucher/{$intentId}",
                expiresAt: $expiresAt,
                rawResponse: [
                    'mode' => 'sandbox',
                    'payment_method_type' => 'oxxo',
                    'reference' => $oxxoReference,
                    'expires_at' => $expiresAt,
                ]
            );
        }

        throw new PaymentGatewayException('Método de pago no soportado por Stripe México.');
    }

    /**
     * Consulta un PaymentIntent en Stripe para verificar su estado y extraer tarjeta/cargo y comisión real.
     *
     * @return array{
     *   status: string,
     *   charge_id: string|null,
     *   gateway_payment_method_id: string|null,
     *   card_brand: string|null,
     *   card_last_four: string|null,
     *   exp_month: int|null,
     *   exp_year: int|null,
     *   fee_breakdown: array{gateway_fee_mxn: float, gateway_fee_vat_mxn: float, net_received_mxn: float, is_estimated: bool}|null,
     *   raw: array<string, mixed>
     * }
     */
    public function retrievePaymentIntentDetails(string $paymentIntentId): array
    {
        try {
            $pi = $this->client()->paymentIntents->retrieve($paymentIntentId, [
                'expand' => ['payment_method', 'latest_charge.balance_transaction'],
            ]);

            $paymentMethod = $pi->payment_method;
            $pmId = is_object($paymentMethod) ? ($paymentMethod->id ?? null) : (is_string($paymentMethod) ? $paymentMethod : null);
            $card = is_object($paymentMethod) ? ($paymentMethod->card ?? null) : null;

            $latestCharge = $pi->latest_charge;
            $chargeId = is_object($latestCharge) ? ($latestCharge->id ?? null) : (is_string($latestCharge) ? $latestCharge : null);

            $feeBreakdown = null;
            if (is_object($latestCharge) && isset($latestCharge->balance_transaction) && is_object($latestCharge->balance_transaction)) {
                $amountMxn = ((float) ($pi->amount_received ?: $pi->amount)) / 100;
                $feeBreakdown = StripeFeeCalculator::fromBalanceTransaction(
                    $latestCharge->balance_transaction->toArray(),
                    $amountMxn
                );
            }

            return [
                'status' => (string) $pi->status,
                'charge_id' => $chargeId,
                'gateway_payment_method_id' => $pmId,
                'card_brand' => $card ? strtolower((string) ($card->brand ?? 'other')) : null,
                'card_last_four' => $card?->last4 ? (string) $card->last4 : null,
                'exp_month' => $card?->exp_month ? (int) $card->exp_month : null,
                'exp_year' => $card?->exp_year ? (int) $card->exp_year : null,
                'fee_breakdown' => $feeBreakdown,
                'raw' => $pi->toArray(),
            ];
        } catch (ApiErrorException $e) {
            throw new PaymentGatewayException('No se pudo verificar el estado del pago en Stripe: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Intenta obtener la comisión real de un cargo desde el webhook embebido o consultando Stripe.
     *
     * @param  array<string, mixed>|null  $webhookDataObject
     * @return array{gateway_fee_mxn: float, gateway_fee_vat_mxn: float, net_received_mxn: float, is_estimated: bool}|null
     */
    public function tryFetchChargeFeeBreakdown(?string $chargeId, float $amountMxn, ?array $webhookDataObject = null): ?array
    {
        if (is_array($webhookDataObject)) {
            $embedded = $webhookDataObject['balance_transaction']
                ?? $webhookDataObject['latest_charge']['balance_transaction']
                ?? $webhookDataObject['charges']['data'][0]['balance_transaction']
                ?? null;

            if (is_array($embedded)) {
                $parsed = StripeFeeCalculator::fromBalanceTransaction($embedded, $amountMxn);
                if ($parsed !== null) {
                    return $parsed;
                }
            }
        }

        if (
            $this->isLiveStripeConfigured()
            && is_string($chargeId)
            && (str_starts_with($chargeId, 'ch_') || str_starts_with($chargeId, 'py_'))
            && ! str_starts_with($chargeId, 'ch_sim_')
        ) {
            try {
                $charge = $this->client()->charges->retrieve($chargeId, [
                    'expand' => ['balance_transaction'],
                ]);

                if (isset($charge->balance_transaction) && is_object($charge->balance_transaction)) {
                    return StripeFeeCalculator::fromBalanceTransaction(
                        $charge->balance_transaction->toArray(),
                        $amountMxn
                    );
                }
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    public function createOrGetCustomer(User $user): string
    {
        if (! empty($user->stripe_customer_id)) {
            if (! $this->isLiveStripeConfigured() || ! str_starts_with($user->stripe_customer_id, 'cus_sim_')) {
                return $user->stripe_customer_id;
            }
        }

        if ($this->isLiveStripeConfigured()) {
            try {
                $customer = $this->client()->customers->create(
                    [
                        'email' => $user->email,
                        'name' => $user->name,
                        'metadata' => ['user_id' => (string) $user->id],
                    ],
                    ['idempotency_key' => "cus_user_{$user->id}"]
                );
                $user->update(['stripe_customer_id' => $customer->id]);

                return $customer->id;
            } catch (ApiErrorException $e) {
                throw new PaymentGatewayException('No se pudo crear el cliente en Stripe: ' . $e->getMessage(), 0, $e);
            }
        }

        $customerId = 'cus_sim_' . Str::lower(Str::random(14));
        $user->update(['stripe_customer_id' => $customerId]);

        return $customerId;
    }

    public function createOrGetGuestCustomer(Order $order): string
    {
        if (! $this->isLiveStripeConfigured()) {
            return 'cus_sim_guest_' . Str::lower(Str::random(10));
        }

        try {
            $guestEmail = trim((string) ($order->guest_email ?? ''));
            if ($guestEmail !== '') {
                $existing = $this->client()->customers->all([
                    'email' => $guestEmail,
                    'limit' => 1,
                ]);

                if (! empty($existing->data[0]->id)) {
                    return (string) $existing->data[0]->id;
                }
            }

            $customer = $this->client()->customers->create(
                [
                    'email' => $guestEmail !== '' ? $guestEmail : null,
                    'name' => $order->guest_name ?: 'Cliente Invitado ALTABRUMA',
                    'metadata' => [
                        'guest_order' => '1',
                        'order_id' => (string) $order->id,
                        'order_number' => $order->order_number,
                    ],
                ],
                ['idempotency_key' => "cus_guest_order_{$order->id}"]
            );

            return $customer->id;
        } catch (ApiErrorException $e) {
            throw new PaymentGatewayException('No se pudo inicializar el cliente invitado en Stripe: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Crea un SetupIntent para que el frontend tokenice una tarjeta nueva con Stripe Elements,
     * sin cobrar nada. El `payment_method` resultante se vincula luego vía attachPaymentMethod().
     *
     * @return array{client_secret: string, mode: 'stripe'|'sandbox'}
     */
    public function createSetupIntent(User $user): array
    {
        if ($this->isLiveStripeConfigured()) {
            try {
                $customerId = $this->createOrGetCustomer($user);

                $setupIntent = $this->client()->setupIntents->create([
                    'customer' => $customerId,
                    'automatic_payment_methods' => ['enabled' => true],
                    'usage' => 'off_session',
                    'metadata' => ['user_id' => (string) $user->id],
                ]);

                return [
                    'client_secret' => (string) $setupIntent->client_secret,
                    'mode' => 'stripe',
                ];
            } catch (ApiErrorException $e) {
                throw new PaymentGatewayException('No se pudo iniciar el guardado de la tarjeta en Stripe: ' . $e->getMessage(), 0, $e);
            }
        }

        return [
            'client_secret' => 'seti_' . Str::random(24) . '_secret_' . Str::random(16),
            'mode' => 'sandbox',
        ];
    }

    public function attachPaymentMethod(User $user, string $gatewayToken): CustomerPaymentMethod
    {
        $customerId = $this->createOrGetCustomer($user);

        if ($this->isLiveStripeConfigured() && ! str_starts_with($gatewayToken, 'pm_sim_')) {
            try {
                $pm = $this->client()->paymentMethods->retrieve($gatewayToken);
                if (empty($pm->customer)) {
                    $this->client()->paymentMethods->attach(
                        $gatewayToken,
                        ['customer' => $customerId],
                        ['idempotency_key' => "pm_attach_{$user->id}_{$gatewayToken}"]
                    );
                }

                $card = $pm->card;

                return CustomerPaymentMethod::create([
                    'user_id' => $user->id,
                    'gateway' => PaymentGatewayEnum::Stripe,
                    'gateway_customer_id' => $customerId,
                    'gateway_payment_method_id' => $pm->id,
                    'card_brand' => $card ? strtolower((string) ($card->brand ?? 'other')) : 'other',
                    'card_last_four' => $card?->last4 ? (string) $card->last4 : '0000',
                    'exp_month' => $card?->exp_month ? (int) $card->exp_month : 12,
                    'exp_year' => $card?->exp_year ? (int) $card->exp_year : ((int) now()->year + 2),
                    'is_default' => true,
                ]);
            } catch (ApiErrorException $e) {
                throw new PaymentGatewayException('No se pudo vincular la tarjeta en Stripe: ' . $e->getMessage(), 0, $e);
            }
        }

        return CustomerPaymentMethod::create([
            'user_id' => $user->id,
            'gateway' => PaymentGatewayEnum::Stripe,
            'gateway_customer_id' => $customerId,
            'gateway_payment_method_id' => $gatewayToken,
            'card_brand' => 'visa',
            'card_last_four' => '4242',
            'exp_month' => 12,
            'exp_year' => (int) now()->year + 2,
            'is_default' => true,
        ]);
    }

    public function chargeRecurringSubscription(
        Order $renewalOrder,
        CustomerPaymentMethod $paymentMethod
    ): PaymentIntentResultDTO {
        $amountCents = (int) round(((float) $renewalOrder->grand_total_mxn) * 100);
        $gatewayPmId = (string) ($paymentMethod->gateway_payment_method_id ?? '');

        if ($this->isLiveStripeConfigured() && $gatewayPmId !== '' && ! str_starts_with($gatewayPmId, 'pm_sim_') && ! str_starts_with($gatewayPmId, 'pm_fail_')) {
            try {
                $pi = $this->client()->paymentIntents->create(
                    [
                        'amount' => $amountCents,
                        'currency' => 'mxn',
                        'customer' => $paymentMethod->gateway_customer_id,
                        'payment_method' => $gatewayPmId,
                        'automatic_payment_methods' => [
                            'enabled' => true,
                            'allow_redirects' => 'never',
                        ],
                        'off_session' => true,
                        'confirm' => true,
                        'metadata' => [
                            'order_id' => (string) $renewalOrder->id,
                            'order_number' => $renewalOrder->order_number,
                            'subscription_id' => (string) ($renewalOrder->subscription_id ?? ''),
                        ],
                    ],
                    ['idempotency_key' => "pi_sub_renewal_{$renewalOrder->id}"]
                );

                $status = $pi->status === 'succeeded'
                    ? PaymentStatusEnum::Succeeded
                    : PaymentStatusEnum::RequiresCustomerAction;

                return new PaymentIntentResultDTO(
                    gatewayPaymentIntentId: $pi->id,
                    status: $status,
                    clientSecret: $pi->client_secret,
                    rawResponse: [
                        'mode' => 'stripe',
                        'charge_type' => 'recurring_subscription',
                        'order_id' => $renewalOrder->id,
                        'status' => $pi->status,
                        'charge_id' => $pi->latest_charge,
                    ]
                );
            } catch (ApiErrorException $e) {
                return new PaymentIntentResultDTO(
                    gatewayPaymentIntentId: 'pi_sub_fail_' . Str::random(18),
                    status: PaymentStatusEnum::Failed,
                    rawResponse: [
                        'mode' => 'stripe',
                        'charge_type' => 'recurring_subscription',
                        'order_id' => $renewalOrder->id,
                        'status' => 'failed',
                        'failure_code' => $e->getStripeCode() ?? 'card_declined',
                        'failure_message' => $e->getMessage(),
                    ]
                );
            }
        }

        if (str_starts_with($gatewayPmId, 'pm_fail_')) {
            return new PaymentIntentResultDTO(
                gatewayPaymentIntentId: 'pi_sub_fail_' . Str::random(18),
                status: PaymentStatusEnum::Failed,
                rawResponse: [
                    'mode' => 'sandbox',
                    'charge_type' => 'recurring_subscription',
                    'order_id' => $renewalOrder->id,
                    'status' => 'failed',
                    'failure_code' => 'card_declined',
                    'failure_message' => 'Tarjeta rechazada en prueba de renovación.',
                ]
            );
        }

        $intentId = 'pi_sub_' . Str::random(24);

        return new PaymentIntentResultDTO(
            gatewayPaymentIntentId: $intentId,
            status: PaymentStatusEnum::Succeeded,
            rawResponse: [
                'mode' => 'sandbox',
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
        $webhookSecret = (string) config('services.stripe.webhook_secret');
        $signature = (string) $request->header('Stripe-Signature', '');

        if ($webhookSecret !== '') {
            try {
                $event = Webhook::constructEvent(
                    $request->getContent(),
                    $signature,
                    $webhookSecret
                );
                $payload = $event->toArray();
            } catch (\Throwable $e) {
                throw new InvalidWebhookSignatureException('Firma de webhook Stripe inválida: ' . $e->getMessage(), 0, $e);
            }
        } elseif (app()->environment(['local', 'testing'])) {
            $payload = $request->all();
            if (! $request->isJson() && empty($payload)) {
                throw new InvalidWebhookSignatureException('Payload de webhook vacío o no es JSON válido.');
            }
        } else {
            throw new InvalidWebhookSignatureException('STRIPE_WEBHOOK_SECRET no está configurado en este entorno; no se puede verificar la firma del webhook.');
        }

        $eventId = $payload['id'] ?? ('evt_' . Str::random(16));
        $eventType = $payload['type'] ?? 'payment_intent.succeeded';
        $dataObject = $payload['data']['object'] ?? $payload;

        $cardDetails = $dataObject['charges']['data'][0]['payment_method_details']['card']
            ?? $dataObject['payment_method_details']['card']
            ?? null;

        return [
            'gateway' => PaymentGatewayEnum::Stripe,
            'external_event_id' => $eventId,
            'event_type' => $eventType,
            'payment_intent_id' => $dataObject['id'] ?? null,
            'charge_id' => $dataObject['latest_charge'] ?? ($dataObject['charge'] ?? null),
            'payment_method_id' => $dataObject['payment_method'] ?? null,
            'card_details' => is_array($cardDetails) ? [
                'gateway_payment_method_id' => $dataObject['payment_method'] ?? null,
                'card_brand' => isset($cardDetails['brand']) ? strtolower((string) $cardDetails['brand']) : null,
                'card_last_four' => $cardDetails['last4'] ?? null,
                'exp_month' => isset($cardDetails['exp_month']) ? (int) $cardDetails['exp_month'] : null,
                'exp_year' => isset($cardDetails['exp_year']) ? (int) $cardDetails['exp_year'] : null,
            ] : null,
            'amount_received' => isset($dataObject['amount_received']) ? ((float) $dataObject['amount_received']) / 100 : null,
            'status' => $dataObject['status'] ?? 'succeeded',
            'payload' => $payload,
        ];
    }
}
