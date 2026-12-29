<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Storefront;

use App\Enums\PaymentGatewayEnum;
use App\Http\Controllers\Controller;
use App\Models\CustomerPaymentMethod;
use App\Models\User;
use App\Services\Payments\Gateways\StripeGatewayService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AccountPaymentMethodController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $methods = $request->user()
            ->paymentMethods()
            ->orderByDesc('is_default')
            ->latest('id')
            ->get()
            ->map(fn (CustomerPaymentMethod $method): array => $this->formatPaymentMethod($method))
            ->values();

        return response()->json([
            'payment_methods' => $methods,
        ]);
    }

    /**
     * Crea un SetupIntent de Stripe para que el frontend tokenice una tarjeta nueva con
     * Stripe Elements, sin cobrar nada todavía.
     */
    public function setupIntent(Request $request, StripeGatewayService $stripeGateway): JsonResponse
    {
        return response()->json($stripeGateway->createSetupIntent($request->user()));
    }

    public function store(Request $request, StripeGatewayService $stripeGateway): JsonResponse
    {
        $user = $request->user();

        $gatewayPmId = trim((string) $request->input('gateway_payment_method_id', ''));
        $isRealStripeToken = $gatewayPmId !== ''
            && str_starts_with($gatewayPmId, 'pm_')
            && ! str_starts_with($gatewayPmId, 'pm_sim_');

        if ($isRealStripeToken) {
            return $this->storeRealStripeCard($request, $user, $gatewayPmId, $stripeGateway);
        }

        $currentYear = (int) now()->year;
        $maxYear = $currentYear + 20;

        $validated = $request->validate([
            // Sin SetupIntent real (modo sandbox), el frontend ya no pide estos datos al
            // usuario: se usan valores de tarjeta de prueba por defecto, igual que
            // CheckoutController::resolveSandboxCardDetails().
            'card_brand' => ['sometimes', 'string', 'in:visa,mastercard,amex,carnet,other'],
            'card_last_four' => ['sometimes', 'string', 'regex:/^\d{4}$/'],
            'exp_month' => ['sometimes', 'integer', 'between:1,12'],
            'exp_year' => ['sometimes', 'integer', "min:{$currentYear}", "max:{$maxYear}"],
            'gateway' => ['nullable', 'string', 'in:stripe,mercadopago,cheqpay'],
            'gateway_payment_method_id' => ['nullable', 'string', 'max:120'],
            'is_default' => ['sometimes', 'boolean'],
        ], [
            'card_brand.in' => 'Marca de tarjeta no soportada.',
            'card_last_four.regex' => 'Los últimos 4 dígitos deben ser numéricos.',
            'exp_month.between' => 'Mes de expiración inválido.',
            'exp_year.min' => 'La tarjeta está expirada.',
        ]);

        $cardBrand = $validated['card_brand'] ?? 'visa';
        $cardLastFour = $validated['card_last_four'] ?? '4242';
        $expMonth = (int) ($validated['exp_month'] ?? 12);
        $expYear = (int) ($validated['exp_year'] ?? ($currentYear + 2));

        if ($expYear === $currentYear && $expMonth < (int) now()->month) {
            throw ValidationException::withMessages([
                'exp_month' => ['La fecha de expiración de la tarjeta ya venció.'],
            ]);
        }

        $method = DB::transaction(function () use ($user, $validated, $cardBrand, $cardLastFour, $expMonth, $expYear): CustomerPaymentMethod {
            if (empty($user->stripe_customer_id)) {
                $user->update([
                    'stripe_customer_id' => 'cus_sim_'.Str::lower(Str::random(14)),
                ]);
            }

            $hasExisting = $user->paymentMethods()->exists();
            $makeDefault = ! $hasExisting || (bool) ($validated['is_default'] ?? false);

            if ($makeDefault) {
                $user->paymentMethods()->update(['is_default' => false]);
            }

            $gatewayValue = $validated['gateway'] ?? PaymentGatewayEnum::Stripe->value;
            $gatewayPmId = ! empty($validated['gateway_payment_method_id'])
                ? trim($validated['gateway_payment_method_id'])
                : 'pm_sim_'.Str::lower(Str::random(18));

            return $user->paymentMethods()->create([
                'gateway' => $gatewayValue,
                'gateway_customer_id' => $user->stripe_customer_id,
                'gateway_payment_method_id' => $gatewayPmId,
                'card_brand' => $cardBrand,
                'card_last_four' => $cardLastFour,
                'exp_month' => $expMonth,
                'exp_year' => $expYear,
                'is_default' => $makeDefault,
            ]);
        });

        return response()->json([
            'message' => 'Tarjeta agregada correctamente.',
            'payment_method' => $this->formatPaymentMethod($method),
        ], 201);
    }

    /**
     * Vincula una tarjeta ya tokenizada por Stripe Elements (SetupIntent) a la cuenta del
     * usuario, derivando marca/últimos 4/expiración directamente de Stripe en vez de confiar
     * en lo que mande el cliente.
     */
    private function storeRealStripeCard(
        Request $request,
        User $user,
        string $gatewayPmId,
        StripeGatewayService $stripeGateway
    ): JsonResponse {
        $validated = $request->validate([
            'is_default' => ['sometimes', 'boolean'],
        ]);

        $method = DB::transaction(function () use ($user, $validated, $gatewayPmId, $stripeGateway): CustomerPaymentMethod {
            $hasExisting = $user->paymentMethods()->exists();
            $makeDefault = ! $hasExisting || (bool) ($validated['is_default'] ?? false);

            if ($makeDefault) {
                $user->paymentMethods()->update(['is_default' => false]);
            }

            $method = $stripeGateway->attachPaymentMethod($user, $gatewayPmId);

            if (! $makeDefault && $method->is_default) {
                $method->update(['is_default' => false]);
            }

            return $method->fresh();
        });

        return response()->json([
            'message' => 'Tarjeta agregada correctamente.',
            'payment_method' => $this->formatPaymentMethod($method),
        ], 201);
    }

    public function setDefault(Request $request, CustomerPaymentMethod $paymentMethod): JsonResponse
    {
        $user = $request->user();
        abort_if($paymentMethod->user_id !== $user->id, 404);

        DB::transaction(function () use ($user, $paymentMethod): void {
            $user->paymentMethods()->update(['is_default' => false]);
            $paymentMethod->update(['is_default' => true]);
        });

        return response()->json([
            'message' => 'Tarjeta principal actualizada.',
            'payment_method' => $this->formatPaymentMethod($paymentMethod->fresh()),
        ]);
    }

    public function destroy(Request $request, CustomerPaymentMethod $paymentMethod): JsonResponse
    {
        $user = $request->user();
        abort_if($paymentMethod->user_id !== $user->id, 404);

        DB::transaction(function () use ($user, $paymentMethod): void {
            $wasDefault = $paymentMethod->is_default;
            $paymentMethod->delete();

            if ($wasDefault) {
                $nextMethod = $user->paymentMethods()->latest('id')->first();
                if ($nextMethod) {
                    $nextMethod->update(['is_default' => true]);
                }
            }
        });

        return response()->json([
            'message' => 'Tarjeta eliminada correctamente.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatPaymentMethod(CustomerPaymentMethod $method): array
    {
        return [
            'id' => $method->id,
            'gateway' => $method->gateway instanceof PaymentGatewayEnum ? $method->gateway->value : $method->gateway,
            'card_brand' => $method->card_brand,
            'card_last_four' => $method->card_last_four,
            'exp_month' => $method->exp_month,
            'exp_year' => $method->exp_year,
            'is_default' => $method->is_default,
            'created_at' => $method->created_at?->toIso8601String(),
        ];
    }
}
