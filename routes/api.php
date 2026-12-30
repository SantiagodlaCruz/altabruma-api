<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Admin\AdminAssetController;
use App\Http\Controllers\Api\V1\Admin\AdminCustomerController;
use App\Http\Controllers\Api\V1\Admin\AdminDirectSaleController;
use App\Http\Controllers\Api\V1\Admin\AdminExpenseController;
use App\Http\Controllers\Api\V1\Admin\AdminFinanceDashboardController;
use App\Http\Controllers\Api\V1\Admin\AdminOrderController;
use App\Http\Controllers\Api\V1\Admin\AdminShipmentController;
use App\Http\Controllers\Api\V1\Admin\AdminSimpleInventoryController;
use App\Http\Controllers\Api\V1\Admin\AdminTariffController;
use App\Http\Controllers\Api\V1\Admin\CoffeeBatchController;
use App\Http\Controllers\Api\V1\Admin\InventoryController;
use App\Http\Controllers\Api\V1\Auth\AuthController;
use App\Http\Controllers\Api\V1\Storefront\AccountAddressController;
use App\Http\Controllers\Api\V1\Storefront\AccountPaymentMethodController;
use App\Http\Controllers\Api\V1\Storefront\AccountProfileController;
use App\Http\Controllers\Api\V1\Storefront\AccountSubscriptionController;
use App\Http\Controllers\Api\V1\Storefront\CartController;
use App\Http\Controllers\Api\V1\Storefront\CatalogLookupController;
use App\Http\Controllers\Api\V1\Storefront\CheckoutController;
use App\Http\Controllers\Api\V1\Storefront\CustomerOrderController;
use App\Http\Controllers\Api\V1\Storefront\OrderTrackingController;
use App\Http\Controllers\Api\V1\Storefront\PostalCodeController;
use App\Http\Controllers\Api\V1\Storefront\ProductController;
use App\Http\Controllers\Api\V1\Webhooks\CheqpayWebhookController;
use App\Http\Controllers\Api\V1\Webhooks\MercadoPagoWebhookController;
use App\Http\Controllers\Api\V1\Webhooks\StripeWebhookController;
use App\Http\Middleware\OptionalSanctumAuth;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // 1. Autenticación y Cuentas
    Route::prefix('auth')->group(function () {
        Route::post('/register', [AuthController::class, 'register']);
        Route::post('/login', [AuthController::class, 'login']);
        Route::post('/google', [AuthController::class, 'googleLogin'])->middleware('throttle:10,1');
        Route::post('/convert-guest-order', [AuthController::class, 'convertGuestOrder']);
        Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,1');
        Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:10,1');
        Route::post('/email/verify', [AuthController::class, 'verifyEmail'])->middleware('throttle:15,1');

        Route::middleware('auth:sanctum')->group(function () {
            Route::get('/me', [AuthController::class, 'me']);
            Route::post('/logout', [AuthController::class, 'logout']);
            Route::post('/email/resend', [AuthController::class, 'resendVerificationEmail'])->middleware('throttle:6,1');
        });
    });

    Route::middleware(OptionalSanctumAuth::class)->group(function () {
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
            Route::post('/confirm-card-payment', [CheckoutController::class, 'confirmCardPayment']);
        });
    });

    Route::get('/orders/track/{publicTrackingToken}', [OrderTrackingController::class, 'show']);
    Route::post('/orders/track/{publicTrackingToken}/payment-receipt', [OrderTrackingController::class, 'uploadPaymentReceipt'])
        ->middleware('throttle:10,1');

    Route::middleware('auth:sanctum')->prefix('orders')->group(function () {
        Route::get('/', [CustomerOrderController::class, 'index']);
        Route::get('/{orderNumber}', [CustomerOrderController::class, 'show']);
    });

    Route::middleware('auth:sanctum')->prefix('account')->group(function () {
        Route::patch('/profile', [AccountProfileController::class, 'updateProfile']);
        Route::post('/profile/avatar', [AccountProfileController::class, 'uploadAvatar']);
        Route::delete('/profile/avatar', [AccountProfileController::class, 'deleteAvatar']);
        Route::patch('/password', [AccountProfileController::class, 'updatePassword']);

        Route::get('/addresses', [AccountAddressController::class, 'index']);
        Route::post('/addresses', [AccountAddressController::class, 'store']);
        Route::patch('/addresses/{address}', [AccountAddressController::class, 'update']);
        Route::post('/addresses/{address}/default', [AccountAddressController::class, 'setDefault']);
        Route::delete('/addresses/{address}', [AccountAddressController::class, 'destroy']);

        Route::get('/payment-methods', [AccountPaymentMethodController::class, 'index']);
        Route::post('/payment-methods', [AccountPaymentMethodController::class, 'store']);
        Route::post('/payment-methods/setup-intent', [AccountPaymentMethodController::class, 'setupIntent']);
        Route::post('/payment-methods/{paymentMethod}/default', [AccountPaymentMethodController::class, 'setDefault']);
        Route::delete('/payment-methods/{paymentMethod}', [AccountPaymentMethodController::class, 'destroy']);

        Route::get('/subscriptions', [AccountSubscriptionController::class, 'index']);
        Route::post('/subscriptions', [AccountSubscriptionController::class, 'store']);
        Route::patch('/subscriptions/{subscription}', [AccountSubscriptionController::class, 'update']);
        Route::post('/subscriptions/{subscription}/pause', [AccountSubscriptionController::class, 'pause']);
        Route::post('/subscriptions/{subscription}/resume', [AccountSubscriptionController::class, 'resume']);
        Route::post('/subscriptions/{subscription}/cancel', [AccountSubscriptionController::class, 'cancel']);
    });

    // 5. Webhooks Asíncronos e Idempotentes de Pasarelas
    Route::prefix('webhooks')->group(function () {
        Route::post('/stripe', [StripeWebhookController::class, 'handle']);
        Route::post('/mercadopago', [MercadoPagoWebhookController::class, 'handle']);
        Route::post('/cheqpay', [CheqpayWebhookController::class, 'handle']);
    });

    // 6. Panel de Administración y Operación
    Route::prefix('admin')->middleware(['auth:sanctum'])->group(function () {
        // Gestión de Pedidos (Exclusivo super_admin y admin)
        Route::middleware(['role:super_admin|admin'])->prefix('orders')->group(function () {
            Route::get('/', [AdminOrderController::class, 'index'])->middleware('permission:orders.view_all');
            Route::get('/{order}', [AdminOrderController::class, 'show'])->middleware('permission:orders.view_all');
            Route::patch('/{order}/status', [AdminOrderController::class, 'updateStatus'])->middleware('permission:orders.update_status');
            Route::patch('/{order}/notes', [AdminOrderController::class, 'updateNotes'])->middleware('permission:orders.update_status');
            Route::post('/{order}/manual-shipment', [AdminOrderController::class, 'registerManualShipment'])->middleware('permission:shipping.register_manual_guide');
            Route::delete('/{order}/payment-receipts/{attachment}', [AdminOrderController::class, 'destroyPaymentReceipt'])->middleware('permission:orders.update_status');
        });

        // Logística y Centro de Envíos (Exclusivo super_admin y admin)
        Route::middleware(['role:super_admin|admin'])->prefix('shipments')->group(function () {
            Route::get('/', [AdminShipmentController::class, 'index']);
            Route::patch('/{shipment}', [AdminShipmentController::class, 'update']);
            Route::post('/{shipment}/label', [AdminShipmentController::class, 'uploadLabel']);
            Route::delete('/{shipment}/label', [AdminShipmentController::class, 'deleteLabel']);
        });

        // Gestión de Clientes (Exclusivo super_admin y admin)
        Route::middleware(['role:super_admin|admin'])->prefix('customers')->group(function () {
            Route::get('/', [AdminCustomerController::class, 'index'])->middleware('permission:access.manage_users');
            Route::get('/guests', [AdminCustomerController::class, 'guests'])->middleware('permission:access.manage_users');
            Route::get('/{user}', [AdminCustomerController::class, 'show'])->middleware('permission:access.manage_users');
            Route::patch('/{user}/status', [AdminCustomerController::class, 'updateStatus'])->middleware('permission:access.manage_users');
            Route::patch('/{user}/role', [AdminCustomerController::class, 'updateRole'])->middleware('permission:access.manage_users');
        });

        // Finanzas, Ventas Directas, Gastos, Cortes de Caja y Tarifas (Exclusivo super_admin y admin)
        Route::middleware(['role:super_admin|admin'])->prefix('finance')->group(function () {
            Route::get('/dashboard', [AdminFinanceDashboardController::class, 'dashboard']);
            Route::get('/online-sales', [AdminFinanceDashboardController::class, 'onlineSales']);
            Route::put('/opening-balance', [AdminFinanceDashboardController::class, 'updateOpeningBalance']);
            Route::get('/cash-cuts', [AdminFinanceDashboardController::class, 'cashCuts']);
            Route::get('/cash-cuts/preview', [AdminFinanceDashboardController::class, 'previewCashCut']);
            Route::post('/cash-cuts', [AdminFinanceDashboardController::class, 'storeCashCut']);
            Route::delete('/cash-cuts/{cashCut}', [AdminFinanceDashboardController::class, 'destroyCashCut']);
            Route::get('/export-csv', [AdminFinanceDashboardController::class, 'exportCsv']);

            Route::get('/direct-sales', [AdminDirectSaleController::class, 'index']);
            Route::post('/direct-sales', [AdminDirectSaleController::class, 'store']);
            Route::patch('/direct-sales/{directSale}/status', [AdminDirectSaleController::class, 'updateStatus']);
            Route::delete('/direct-sales/{directSale}', [AdminDirectSaleController::class, 'destroy']);

            Route::get('/expenses', [AdminExpenseController::class, 'index']);
            Route::post('/expenses', [AdminExpenseController::class, 'store']);
            Route::patch('/expenses/{expense}', [AdminExpenseController::class, 'update']);
            Route::delete('/expenses/{expense}', [AdminExpenseController::class, 'destroy']);

            Route::get('/tariffs', [AdminTariffController::class, 'index']);
            Route::put('/tariffs/storefront-settings', [AdminTariffController::class, 'updateStorefrontSettings']);
            Route::post('/tariffs/bulk-coffee-cost', [AdminTariffController::class, 'bulkUpdateCoffeeCost']);
            Route::patch('/tariffs/{tariff}', [AdminTariffController::class, 'update']);
        });

        // Inventario Simplificado por Presentación (Exclusivo super_admin y admin)
        Route::middleware(['role:super_admin|admin'])->prefix('inventory-panel')->group(function () {
            Route::get('/overview', [AdminSimpleInventoryController::class, 'overview']);
            Route::post('/lots', [AdminSimpleInventoryController::class, 'storeCoffeeLot']);
            Route::patch('/lots/{lot}', [AdminSimpleInventoryController::class, 'updateCoffeeLot']);
            Route::post('/lots/{lot}/pack', [AdminSimpleInventoryController::class, 'packFromLot']);
            Route::delete('/lots/{lot}', [AdminSimpleInventoryController::class, 'destroyCoffeeLot']);
            Route::post('/entries', [AdminSimpleInventoryController::class, 'recordEntry']);
            Route::post('/adjustments', [AdminSimpleInventoryController::class, 'recordAdjustment']);
            Route::patch('/items/{inventoryItem}/threshold', [AdminSimpleInventoryController::class, 'updateThreshold']);
            Route::post('/items/{inventoryItem}/photos', [AdminSimpleInventoryController::class, 'uploadItemPhoto']);
            Route::delete('/items/{inventoryItem}/photos/{attachment}', [AdminSimpleInventoryController::class, 'destroyItemPhoto']);
        });

        // Equipo Interno y Activos Operativos (Exclusivo super_admin y admin)
        Route::middleware(['role:super_admin|admin'])->prefix('assets')->group(function () {
            Route::get('/', [AdminAssetController::class, 'index']);
            Route::post('/', [AdminAssetController::class, 'store']);
            Route::patch('/{asset}', [AdminAssetController::class, 'update']);
            Route::delete('/{asset}', [AdminAssetController::class, 'destroy']);
            Route::post('/{asset}/photos', [AdminAssetController::class, 'uploadPhoto']);
            Route::delete('/{asset}/photos/{attachment}', [AdminAssetController::class, 'destroyPhoto']);
        });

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
