<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Storefront;

use App\Actions\Orders\ConfirmOrderPaymentAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Checkout\PlaceOrderRequest;
use App\Http\Resources\Api\V1\Order\OrderResource;
use App\Models\CustomerPaymentMethod;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Cart\CartService;
use App\Services\Checkout\CheckoutService;
use App\Services\Payments\Gateways\StripeGatewayService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class CheckoutController extends Controller
{
    public function __construct(
        protected CartService $cartService,
        protected CheckoutService $checkoutService
    ) {}

    public function placeOrder(PlaceOrderRequest $request): JsonResponse
    {
        $cart = $this->cartService->resolveCart(
            user: $request->user(),
            guestToken: $request->header('X-Guest-Cart-Token')
        );

        $result = $this->checkoutService->placeOrder(
            cart: $cart,
            dto: $request->toDTO(),
            user: $request->user()
        );

        /** @var Order $order */
        $order = $result['order'];
        $rawResponse = $result['payment_intent']->rawResponse ?? [];

        return response()->json([
            'message' => 'Pedido generado exitosamente.',
            'order' => new OrderResource($order),
            'public_tracking_token' => $result['public_tracking_token'],
            'payment' => [
                'intent_id' => $result['payment_intent']->gatewayPaymentIntentId,
                'status' => $result['payment_intent']->status->value,
                'mode' => $rawResponse['mode'] ?? 'sandbox',
                'has_subscription' => $order->items->contains(fn ($i): bool => (bool) $i->is_subscription),
                'client_secret' => $result['payment_intent']->clientSecret,
                'checkout_url' => $result['payment_intent']->checkoutUrl,
                'spei_clabe' => $result['payment_intent']->speiClabeReference,
                'spei_bank' => $result['payment_intent']->speiBankName,
                'cash_voucher_reference' => $result['payment_intent']->cashVoucherReference,
                'cash_voucher_url' => $result['payment_intent']->cashVoucherUrl,
                'expires_at' => $result['payment_intent']->expiresAt,
            ],
        ], 201);
    }

    public function confirmCardPayment(
        Request $request,
        StripeGatewayService $stripeGateway,
        ConfirmOrderPaymentAction $confirmAction
    ): JsonResponse {
        $validated = $request->validate([
            'public_tracking_token' => ['required', 'string', 'max:64'],
            'payment_intent_id' => ['required', 'string', 'max:120'],
            'saved_payment_method_id' => ['nullable', 'integer'],
            'card_brand' => ['nullable', 'string', 'in:visa,mastercard,amex,carnet,other'],
            'card_last_four' => ['nullable', 'string', 'regex:/^\d{4}$/'],
            'exp_month' => ['nullable', 'integer', 'between:1,12'],
            'exp_year' => ['nullable', 'integer', 'min:' . now()->year, 'max:' . (now()->year + 20)],
        ]);

        $order = Order::with(['items', 'payments', 'subscription'])
            ->where('public_tracking_token', $validated['public_tracking_token'])
            ->firstOrFail();

        /** @var Payment|null $payment */
        $payment = $order->payments()
            ->where('gateway_payment_intent_id', $validated['payment_intent_id'])
            ->first();

        abort_if(! $payment, 404, 'No se encontró el intento de pago para este pedido.');

        if ($stripeGateway->isLiveStripeConfigured()) {
            $details = $stripeGateway->retrievePaymentIntentDetails($validated['payment_intent_id']);

            if ($details['status'] !== 'succeeded') {
                return response()->json([
                    'message' => 'El pago aún no ha sido completado en Stripe (estado: ' . $details['status'] . ').',
                    'stripe_status' => $details['status'],
                ], 422);
            }

            $confirmedOrder = $confirmAction->execute(
                payment: $payment,
                gatewayChargeId: $details['charge_id'],
                cardDetails: $details,
                comment: 'Pago con tarjeta confirmado en Stripe.',
                feeBreakdown: $details['fee_breakdown'] ?? null,
            );
        } else {
            if (! app()->environment(['local', 'testing'])) {
                return response()->json([
                    'message' => 'La pasarela Stripe no está configurada en este entorno.',
                ], 503);
            }

            $cardDetails = $this->resolveSandboxCardDetails($request, $validated);

            $confirmedOrder = $confirmAction->execute(
                payment: $payment,
                gatewayChargeId: 'ch_sim_' . Str::lower(Str::random(16)),
                cardDetails: $cardDetails,
                comment: 'Pago con tarjeta confirmado (Modo Sandbox Stripe).'
            );
        }

        return response()->json([
            'message' => 'Pago confirmado exitosamente.',
            'order' => new OrderResource($confirmedOrder),
            'subscription_id' => $confirmedOrder->subscription_id,
            'subscription_activated' => $confirmedOrder->subscription_id !== null,
        ]);
    }

    /**
     * @param array<string, mixed> $validated
     * @return array<string, mixed>
     */
    private function resolveSandboxCardDetails(Request $request, array $validated): array
    {
        if (! empty($validated['saved_payment_method_id']) && $request->user()) {
            $saved = CustomerPaymentMethod::where('id', (int) $validated['saved_payment_method_id'])
                ->where('user_id', $request->user()->id)
                ->first();

            if ($saved) {
                return [
                    'gateway_payment_method_id' => $saved->gateway_payment_method_id,
                    'card_brand' => $saved->card_brand,
                    'card_last_four' => $saved->card_last_four,
                    'exp_month' => $saved->exp_month,
                    'exp_year' => $saved->exp_year,
                ];
            }
        }

        return [
            'card_brand' => $validated['card_brand'] ?? 'visa',
            'card_last_four' => $validated['card_last_four'] ?? '4242',
            'exp_month' => $validated['exp_month'] ?? 12,
            'exp_year' => $validated['exp_year'] ?? ((int) now()->year + 2),
        ];
    }
}
