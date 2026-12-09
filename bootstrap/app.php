<?php

declare(strict_types=1);

use App\Exceptions\InsufficientCoffeeStockException;
use App\Exceptions\InvalidWebhookSignatureException;
use App\Exceptions\PaymentGatewayException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->validateCsrfTokens(except: [
            'api/*',
        ]);
        
        $middleware->alias([
            'role' => \Spatie\Permission\Middleware\RoleMiddleware::class,
            'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'role_or_permission' => \Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => true);

        $exceptions->render(function (InsufficientCoffeeStockException $e) {
            return response()->json([
                'error' => 'insufficient_coffee_stock',
                'message' => $e->getMessage(),
            ], 422);
        });

        $exceptions->render(function (InvalidWebhookSignatureException $e) {
            return response()->json([
                'error' => 'invalid_webhook_signature',
                'message' => $e->getMessage(),
            ], 400);
        });

        $exceptions->render(function (PaymentGatewayException $e) {
            return response()->json([
                'error' => 'payment_gateway_error',
                'message' => $e->getMessage(),
                'details' => $e->gatewayResponse,
            ], 402);
        });

        $exceptions->render(function (UnauthorizedException $e) {
            return response()->json([
                'error' => 'unauthorized_permission',
                'message' => 'No tienes los permisos requeridos para ejecutar esta acción.',
            ], 403);
        });

        $exceptions->render(function (AccessDeniedHttpException $e) {
            return response()->json([
                'error' => 'access_denied',
                'message' => $e->getMessage() ?: 'Acceso denegado.',
            ], 403);
        });

        $exceptions->render(function (AuthenticationException $e) {
            return response()->json([
                'error' => 'unauthenticated',
                'message' => 'No autenticado. Por favor inicia sesión.',
            ], 401);
        });

        $exceptions->render(function (NotFoundHttpException $e) {
            return response()->json([
                'error' => 'resource_not_found',
                'message' => 'El recurso solicitado no fue encontrado.',
            ], 404);
        });

        $exceptions->render(function (ValidationException $e) {
            return response()->json([
                'error' => 'validation_error',
                'message' => 'Los datos proporcionados no son válidos.',
                'errors' => $e->errors(),
            ], 422);
        });
    })->create();
