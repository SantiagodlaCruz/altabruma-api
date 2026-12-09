<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Admin\CoffeeBatchController;
use App\Http\Controllers\Api\V1\Admin\InventoryController;
use App\Http\Controllers\Api\V1\Auth\AuthController;
use App\Http\Controllers\Api\V1\Storefront\CartController;
use App\Http\Controllers\Api\V1\Storefront\CatalogLookupController;
use App\Http\Controllers\Api\V1\Storefront\CheckoutController;
use App\Http\Controllers\Api\V1\Storefront\OrderTrackingController;
use App\Http\Controllers\Api\V1\Storefront\PostalCodeController;
use App\Http\Controllers\Api\V1\Storefront\ProductController;
use App\Http\Controllers\Api\V1\Webhooks\CheqpayWebhookController;
use App\Http\Controllers\Api\V1\Webhooks\MercadoPagoWebhookController;
use App\Http\Controllers\Api\V1\Webhooks\StripeWebhookController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // 1. Autenticación y Cuentas
    Route::prefix('auth')->group(function () {
        Route::post('/register', [AuthController::class, 'register']);
        Route::post('/login', [AuthController::class, 'login']);
        Route::post('/convert-guest-order', [AuthController::class, 'convertGuestOrder']);

        Route::middleware('auth:sanctum')->group(function () {
            Route::get('/me', [AuthController::class, 'me']);
            Route::post('/logout', [AuthController::class, 'logout']);
        });
    });

    // 2. Catálogo Público Storefront
    Route::prefix('catalog')->group(function () {
        Route::get('/products', [ProductController::class, 'index']);
        Route::get('/products/{slug}', [ProductController::class, 'show']);
        Route::get('/origins', [CatalogLookupController::class, 'origins']);
        Route::get('/grind-types', [CatalogLookupController::class, 'grindTypes']);
        Route::get('/categories', [CatalogLookupController::class, 'categories']);
        Route::get('/postal-codes/{postalCode}', [PostalCodeController::class, 'show']);
    });

    // 3. Carrito de Compras (Guest Checkout o Usuarios)
    Route::prefix('cart')->group(function () {
        Route::get('/', [CartController::class, 'index']);
        Route::post('/items', [CartController::class, 'addItem']);
        Route::patch('/items/{id}', [CartController::class, 'updateItem']);
        Route::delete('/items/{id}', [CartController::class, 'removeItem']);
        Route::post('/coupon', [CartController::class, 'applyCoupon']);
        Route::delete('/coupon', [CartController::class, 'removeCoupon']);
    });

    // 4. Checkout y Pedidos Storefront
    Route::prefix('checkout')->group(function () {
        Route::post('/place-order', [CheckoutController::class, 'placeOrder']);
    });

    Route::get('/orders/track/{publicTrackingToken}', [OrderTrackingController::class, 'show']);

    // 5. Webhooks Asíncronos e Idempotentes de Pasarelas
    Route::prefix('webhooks')->group(function () {
        Route::post('/stripe', [StripeWebhookController::class, 'handle']);
        Route::post('/mercadopago', [MercadoPagoWebhookController::class, 'handle']);
        Route::post('/cheqpay', [CheqpayWebhookController::class, 'handle']);
    });

    // 6. Panel de Administración y Operación
    Route::prefix('admin')->middleware(['auth:sanctum'])->group(function () {
        // Inventario y Tueste
        Route::prefix('inventory')->group(function () {
            Route::get('/items', [InventoryController::class, 'items'])->middleware('permission:inventory.view');
            Route::get('/low-stock', [InventoryController::class, 'lowStockAlerts'])->middleware('permission:inventory.view');
            Route::post('/roast-batches', [InventoryController::class, 'recordRoastBatch'])->middleware('permission:inventory.record_roast_batch');
            Route::post('/package-from-bulk', [InventoryController::class, 'packageFromBulk'])->middleware('permission:inventory.package_bulk_coffee');
            Route::post('/adjustments', [InventoryController::class, 'adjustStock'])->middleware('permission:inventory.adjust_stock');
            Route::get('/movements', [InventoryController::class, 'movements'])->middleware('permission:inventory.view');
        });

        Route::get('/coffee-batches', [CoffeeBatchController::class, 'index'])->middleware('permission:inventory.view');
    });
});
