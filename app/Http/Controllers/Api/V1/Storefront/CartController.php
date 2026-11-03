<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Storefront;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Cart\AddCartItemRequest;
use App\Http\Requests\Api\V1\Cart\ApplyCouponRequest;
use App\Http\Requests\Api\V1\Cart\UpdateCartItemRequest;
use App\Http\Resources\Api\V1\Cart\CartResource;
use App\Services\Cart\CartService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CartController extends Controller
{
    public function __construct(
        protected CartService $cartService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $cart = $this->cartService->resolveCart(
            user: $request->user(),
            guestToken: $request->header('X-Guest-Cart-Token')
        );

        return response()->json([
            'cart' => new CartResource($cart),
        ]);
    }

    public function addItem(AddCartItemRequest $request): JsonResponse
    {
        $cart = $this->cartService->resolveCart(
            user: $request->user(),
            guestToken: $request->header('X-Guest-Cart-Token')
        );

        $cart = $this->cartService->addItem($cart, $request->toDTO(), $request->user());

        return response()->json([
            'message' => 'Producto añadido al carrito.',
            'cart' => new CartResource($cart),
        ], 201);
    }

    public function updateItem(UpdateCartItemRequest $request, int $id): JsonResponse
    {
        $cart = $this->cartService->resolveCart(
            user: $request->user(),
            guestToken: $request->header('X-Guest-Cart-Token')
        );

        $cart = $this->cartService->updateItemQuantity($cart, $id, (int) $request->validated('quantity'));

        return response()->json([
            'message' => 'Cantidad actualizada.',
            'cart' => new CartResource($cart),
        ]);
    }

    public function removeItem(Request $request, int $id): JsonResponse
    {
        $cart = $this->cartService->resolveCart(
            user: $request->user(),
            guestToken: $request->header('X-Guest-Cart-Token')
        );

        $cart = $this->cartService->removeItem($cart, $id);

        return response()->json([
            'message' => 'Producto eliminado del carrito.',
            'cart' => new CartResource($cart),
        ]);
    }

    public function applyCoupon(ApplyCouponRequest $request): JsonResponse
    {
        $cart = $this->cartService->resolveCart(
            user: $request->user(),
            guestToken: $request->header('X-Guest-Cart-Token')
        );

        $cart = $this->cartService->applyCoupon($cart, $request->validated('code'));

        return response()->json([
            'message' => 'Cupón aplicado correctamente.',
            'cart' => new CartResource($cart),
        ]);
    }

    public function removeCoupon(Request $request): JsonResponse
    {
        $cart = $this->cartService->resolveCart(
            user: $request->user(),
            guestToken: $request->header('X-Guest-Cart-Token')
        );

        $cart = $this->cartService->removeCoupon($cart);

        return response()->json([
            'message' => 'Cupón removido.',
            'cart' => new CartResource($cart),
        ]);
    }
}

