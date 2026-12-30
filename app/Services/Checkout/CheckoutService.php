<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use App\Actions\Inventory\ReserveOrderStockAction;
use App\Actions\Orders\CalculateOrderTotalsAction;
use App\Actions\Orders\ConfirmOrderPaymentAction;
use App\Actions\Orders\GenerateOrderNumberAction;
use App\DTOs\Checkout\CheckoutRequestDTO;
use App\DTOs\Checkout\PaymentIntentResultDTO;
use App\Enums\OrderStatusEnum;
use App\Enums\OrderTypeEnum;
use App\Enums\PaymentMethodTypeEnum;
use App\Enums\PaymentStatusEnum;
use App\Events\OrderPlaced;
use App\Models\Cart;
use App\Models\CustomerPaymentMethod;
use App\Models\InvoiceRequest;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\TaxProfile;
use App\Models\User;
use App\Services\Payments\PaymentGatewayManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CheckoutService
{
    public function __construct(
        protected CalculateOrderTotalsAction $calculateOrderTotalsAction,
        protected GenerateOrderNumberAction $generateOrderNumberAction,
        protected ReserveOrderStockAction $reserveOrderStockAction,
        protected PaymentGatewayManager $paymentGatewayManager,
        protected ConfirmOrderPaymentAction $confirmOrderPaymentAction
    ) {}

    public function placeOrder(Cart $cart, CheckoutRequestDTO $dto, ?User $user = null): array
    {
        if ($cart->items->isEmpty()) {
            throw ValidationException::withMessages(['cart' => ['El carrito de compras está vacío.']]);
        }

        $hasSubscriptionItems = $cart->items->contains(fn ($item) => (bool) $item->is_subscription);
        if ($hasSubscriptionItems) {
            if (! $user) {
                throw ValidationException::withMessages([
                    'subscription' => ['Para adquirir una suscripción es obligatorio iniciar sesión o crear una cuenta.'],
                ]);
            }

            if ($dto->paymentMethodType !== PaymentMethodTypeEnum::Card) {
                throw ValidationException::withMessages([
                    'payment_method_type' => ['Las suscripciones solo pueden pagarse con tarjeta de crédito o débito (no se admite transferencia SPEI).'],
                ]);
            }
        }

        return DB::transaction(function () use ($cart, $dto, $user) {
            // 1. Recálculo riguroso de importes e impuestos (incluye incentivo SPEI si aplica)
            $totals = $this->calculateOrderTotalsAction->execute($cart, $user, null, $dto->paymentMethodType);

            // 2. Generar número de orden
            $orderNumber = $this->generateOrderNumberAction->execute();

            $isGuest = empty($user);
            $orderType = OrderTypeEnum::SingleB2C;
            if ($user && $user->price_list_id && $user->wholesale_approved_at) {
                $orderType = OrderTypeEnum::WholesaleB2B;
            }

            $appliedSpeiPct = (float) ($totals['spei_discount_percent'] ?? 0.0);
            $speiApplied = (float) ($totals['spei_discount_applied_mxn'] ?? 0.0) > 0;
            $speiLabel = 'SPEI-' . rtrim(rtrim(number_format($appliedSpeiPct, 2, '.', ''), '0'), '.') . '%';
            $couponSnapshot = $cart->coupon?->code;
            if ($speiApplied) {
                $couponSnapshot = $couponSnapshot ? "{$couponSnapshot}+{$speiLabel}" : $speiLabel;
            }

            // 3. Crear orden
            $order = Order::create([
                'order_number' => $orderNumber,
                'user_id' => $user?->id,
                'is_guest_order' => $isGuest,
                'guest_name' => $isGuest ? $dto->guestName : null,
                'guest_email' => $isGuest ? $dto->guestEmail : null,
                'guest_phone' => $isGuest ? $dto->guestPhone : null,
                'order_type' => $orderType,
                'coupon_id' => $cart->coupon_id,
                'coupon_code_snapshot' => $couponSnapshot,
                'status' => OrderStatusEnum::PendingPayment,
                'subtotal_mxn' => $totals['subtotal_mxn'],
                'discount_total_mxn' => $totals['discount_total_mxn'],
                'shipping_total_mxn' => $totals['shipping_total_mxn'],
                'shipping_tax_mxn' => $totals['shipping_tax_mxn'],
                'items_tax_total_mxn' => $totals['items_tax_total_mxn'],
                'grand_total_mxn' => $totals['grand_total_mxn'],
                'total_weight_grams' => $totals['total_weight_grams'],
                'shipping_address_snapshot' => $dto->shippingAddress,
                'customer_notes' => $dto->customerNotes,
                'requires_cfdi_invoice' => $dto->requiresCfdiInvoice,
            ]);

            // 4. Copiar líneas a order_items
            foreach ($totals['lines'] as $line) {
                OrderItem::create([
                    'order_id' => $order->id,
                    'product_id' => $line['product_id'],
                    'product_variant_id' => $line['product_variant_id'],
                    'sku_snapshot' => $line['sku'],
                    'product_name_snapshot' => $line['product_name'],
                    'variant_label_snapshot' => $line['variant_label'],
                    'grind_type_snapshot' => $line['grind_type'],
                    'weight_grams_snapshot' => $line['weight_grams'],
                    'fulfillment_mode_snapshot' => $line['fulfillment_mode'],
                    'is_subscription' => (bool) ($line['is_subscription'] ?? false),
                    'subscription_interval_days' => $line['subscription_interval_days'] ?? null,
                    'quantity' => $line['quantity'],
                    'unit_price_mxn' => $line['unit_price_mxn'],
                    'tax_rate' => $line['tax_rate'],
                    'tax_amount_mxn' => $line['tax_amount_mxn'],
                    'line_total_mxn' => $line['line_total_mxn'],
                ]);
            }

            // 5. Reserva de inventario (bloqueo pesimista)
            $this->reserveOrderStockAction->execute($order);

            // 6. Invocar pasarela de pago
            $gatewayAdapter = $this->paymentGatewayManager->resolve($dto->gateway);
            $savedCard = $dto->savedPaymentMethodId 
                ? CustomerPaymentMethod::where('id', $dto->savedPaymentMethodId)->where('user_id', $user?->id)->first()
                : null;

            $intentResult = $gatewayAdapter->createPaymentIntent($order, $dto->paymentMethodType, $savedCard);

            // 7. Registrar pago (si ya se cobró off-session con tarjeta guardada, se crea como Processing
            // para confirmarlo atómicamente con ConfirmOrderPaymentAction y descontar stock FEFO)
            $isInstantChargeSucceeded = $intentResult->status === PaymentStatusEnum::Succeeded;
            $payment = Payment::create([
                'order_id' => $order->id,
                'gateway' => $dto->gateway,
                'payment_method_type' => $dto->paymentMethodType,
                'gateway_payment_intent_id' => $intentResult->gatewayPaymentIntentId,
                'status' => $isInstantChargeSucceeded ? PaymentStatusEnum::Processing : $intentResult->status,
                'amount_mxn' => $order->grand_total_mxn,
                'spei_clabe_reference' => $intentResult->speiClabeReference,
                'spei_bank_name' => $intentResult->speiBankName,
                'cash_voucher_reference' => $intentResult->cashVoucherReference,
                'cash_voucher_url' => $intentResult->cashVoucherUrl,
                'expires_at' => $intentResult->expiresAt,
                'raw_gateway_response' => $intentResult->rawResponse,
            ]);

            // 8. Solicitud de factura CFDI si se solicitó
            if ($dto->requiresCfdiInvoice && $dto->taxProfileId) {
                $taxProfile = TaxProfile::find($dto->taxProfileId);
                if ($taxProfile) {
                    InvoiceRequest::create([
                        'order_id' => $order->id,
                        'tax_profile_id' => $taxProfile->id,
                        'rfc_snapshot' => $taxProfile->rfc,
                        'legal_name_snapshot' => $taxProfile->legal_name,
                        'tax_regime_snapshot' => $taxProfile->tax_regime_code,
                        'fiscal_postal_code_snapshot' => $taxProfile->fiscal_postal_code,
                        'cfdi_use_code' => $taxProfile->default_cfdi_use_code,
                        'status' => 'requested',
                    ]);
                }
            }

            // 9. Incrementar cupón si aplica
            if ($cart->coupon) {
                $cart->coupon->increment('times_used');
            }

            // 10. Desactivar carrito y vaciar
            $cart->update(['converted_order_id' => $order->id]);
            $cart->items()->delete();

            // 11. Disparar evento de pedido creado
            event(new OrderPlaced($order));

            // 12. Si el cargo con tarjeta guardada ya fue exitoso al instante, confirmar pedido y descontar stock
            if ($isInstantChargeSucceeded) {
                $cardDetails = $savedCard ? [
                    'gateway_payment_method_id' => $savedCard->gateway_payment_method_id,
                    'card_brand' => $savedCard->card_brand,
                    'card_last_four' => $savedCard->card_last_four,
                    'exp_month' => $savedCard->exp_month,
                    'exp_year' => $savedCard->exp_year,
                ] : null;

                $order = $this->confirmOrderPaymentAction->execute(
                    payment: $payment,
                    gatewayChargeId: $intentResult->rawResponse['charge_id'] ?? null,
                    cardDetails: $cardDetails,
                    comment: 'Pago con tarjeta guardada confirmado automáticamente.'
                );
            }

            return [
                'order' => $order->fresh(['items', 'payments']),
                'public_tracking_token' => $order->public_tracking_token,
                'payment_intent' => $intentResult,
            ];
        });
    }
}

