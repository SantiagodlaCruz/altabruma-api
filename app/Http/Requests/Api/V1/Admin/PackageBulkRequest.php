<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Admin;

use Illuminate\Foundation\Http\FormRequest;

class PackageBulkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('inventory.package_bulk_coffee') ?? false;
    }

    public function rules(): array
    {
        return [
            'bulk_inventory_item_id' => ['required', 'exists:inventory_items,id'],
            'packaging_supply_item_id' => ['required', 'exists:inventory_items,id'],
            'packaged_bag_item_id' => ['required', 'exists:inventory_items,id'],
            'bags_to_package' => ['required', 'integer', 'min:1'],
            'grams_per_bag' => ['required', 'numeric', 'min:50'],
        ];
    }
}

