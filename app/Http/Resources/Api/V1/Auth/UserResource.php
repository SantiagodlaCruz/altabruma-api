<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Auth;

use App\Services\Subscriptions\SubscriptionEligibilityService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'avatar_url' => $this->avatarAttachment ? $this->avatarAttachment->url() : $this->avatar_url,
            'is_active' => $this->is_active,
            'email_verified_at' => $this->email_verified_at?->toISOString(),
            'is_email_verified' => $this->email_verified_at !== null,
            'wholesale_approved_at' => $this->wholesale_approved_at?->toISOString(),
            'price_list' => $this->priceList ? [
                'id' => $this->priceList->id,
                'name' => $this->priceList->name,
                'code' => $this->priceList->code,
                'global_discount_percent' => (float) $this->priceList->global_discount_percent,
            ] : null,
            'roles' => $this->getRoleNames(),
            'permissions' => $this->getAllPermissions()->pluck('name'),
            'subscription_eligibility' => app(SubscriptionEligibilityService::class)->evaluate($this->resource),
        ];
    }
}

