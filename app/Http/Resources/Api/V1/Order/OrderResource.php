<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Order;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_number' => $this->order_number,
            'public_tracking_token' => $this->public_tracking_token,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'order_type' => $this->order_type->value,
            'subscription_id' => $this->subscription_id,
            'is_guest_order' => $this->is_guest_order,
            'customer' => [
                'name' => $this->is_guest_order ? $this->guest_name : $this->user?->name,
                'email' => $this->is_guest_order ? $this->guest_email : $this->user?->email,
                'phone' => $this->is_guest_order ? $this->guest_phone : $this->user?->phone,
            ],
            'financials' => [
                'subtotal_mxn' => (float) $this->subtotal_mxn,
                'discount_total_mxn' => (float) $this->discount_total_mxn,
                'shipping_total_mxn' => (float) $this->shipping_total_mxn,
                'shipping_tax_mxn' => (float) $this->shipping_tax_mxn,
                'items_tax_total_mxn' => (float) $this->items_tax_total_mxn,
                'grand_total_mxn' => (float) $this->grand_total_mxn,
                'is_tax_inclusive' => $this->isTaxInclusivePricing(),
                'coupon_code' => $this->coupon_code_snapshot,
            ],
            'shipping_address' => $this->shipping_address_snapshot,
            'customer_notes' => $this->customer_notes,
            'items' => OrderItemResource::collection($this->whenLoaded('items')),
            'payments' => $this->payments->map(fn ($p) => [
                'id' => $p->id,
                'uuid' => $p->uuid,
                'gateway' => $p->gateway->value,
                'method_type' => $p->payment_method_type->value,
                'payment_intent_id' => $p->gateway_payment_intent_id,
                'status' => $p->status->value,
                'amount_mxn' => (float) $p->amount_mxn,
                'spei_clabe' => $p->spei_clabe_reference,
                'spei_bank' => $p->spei_bank_name,
                'cash_voucher_reference' => $p->cash_voucher_reference,
                'cash_voucher_url' => $p->cash_voucher_url,
                'expires_at' => $p->expires_at?->toIso8601String(),
                'paid_at' => $p->paid_at?->toIso8601String(),
            ]),
            'paid_at' => $this->paid_at?->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}

