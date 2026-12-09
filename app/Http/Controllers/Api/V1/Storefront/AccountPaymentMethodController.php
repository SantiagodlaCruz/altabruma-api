<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Storefront;

use App\Enums\PaymentGatewayEnum;
use App\Http\Controllers\Controller;
use App\Models\CustomerPaymentMethod;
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

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $currentYear = (int) now()->year;
        $maxYear = $currentYear + 20;

        $validated = $request->validate([
            'card_brand' => ['required', 'string', 'in:visa,mastercard,amex,carnet,other'],
            'card_last_four' => ['required', 'string', 'regex:/^\d{4}$/'],
            'exp_month' => ['required', 'integer', 'between:1,12'],
            'exp_year' => ['required', 'integer', "min:{$currentYear}", "max:{$maxYear}"],
            'gateway' => ['nullable', 'string', 'in:stripe,mercadopago,cheqpay'],
            'gateway_payment_method_id' => ['nullable', 'string', 'max:120'],
            'is_default' => ['sometimes', 'boolean'],
        ], [
            'card_brand.required' => 'No se pudo identificar la marca de la tarjeta.',
            'card_brand.in' => 'Marca de tarjeta no soportada.',
            'card_last_four.required' => 'Los últimos 4 dígitos son requeridos.',
            'card_last_four.regex' => 'Los últimos 4 dígitos deben ser numéricos.',
            'exp_month.required' => 'El mes de expiración es requerido.',
            'exp_month.between' => 'Mes de expiración inválido.',
            'exp_year.required' => 'El año de expiración es requerido.',
            'exp_year.min' => 'La tarjeta está expirada.',
        ]);

        $expYear = (int) $validated['exp_year'];
        $expMonth = (int) $validated['exp_month'];

        if ($expYear === $currentYear && $expMonth < (int) now()->month) {
            throw ValidationException::withMessages([
                'exp_month' => ['La fecha de expiración de la tarjeta ya venció.'],
            ]);
        }

        $method = DB::transaction(function () use ($user, $validated, $expMonth, $expYear): CustomerPaymentMethod {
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
                'card_brand' => $validated['card_brand'],
                'card_last_four' => $validated['card_last_four'],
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
