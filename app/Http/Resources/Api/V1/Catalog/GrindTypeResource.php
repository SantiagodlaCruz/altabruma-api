<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Catalog;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class GrindTypeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'coarse_level' => $this->coarse_level,
            'description' => $this->description,
            'icon_svg' => $this->icon_svg,
            'sort_order' => $this->sort_order,
        ];
    }
}

