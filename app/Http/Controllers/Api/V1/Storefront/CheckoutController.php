<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Storefront;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Checkout\PlaceOrderRequest;
use App\Http\Resources\Api\V1\Order\OrderResource;
use App\Services\Cart\CartService;
use App\Services\Checkout\CheckoutService;
use Illuminate\Http\JsonResponse;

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

        return response()->json([
            'message' => 'Pedido generado exitosamente.',
            'order' => new OrderResource($result['order']),
            'public_tracking_token' => $result['public_tracking_token'],
            'payment' => [
                'intent_id' => $result['payment_intent']->gatewayPaymentIntentId,
                'status' => $result['payment_intent']->status->value,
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
}

