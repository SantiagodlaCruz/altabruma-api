<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Catalog;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CoffeeOriginResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'producer_name' => $this->producer_name,
            'country' => $this->country,
            'state' => $this->state,
            'municipality' => $this->municipality,
            'altitude' => [
                'min_masl' => $this->altitude_min_masl,
                'max_masl' => $this->altitude_max_masl,
                'label' => "{$this->altitude_min_masl} - {$this->altitude_max_masl} msnm",
            ],
            'botanical_varieties' => $this->botanical_varieties,
            'process_method' => $this->process_method,
            'harvest_year' => $this->harvest_year,
            'story_markdown' => $this->story_markdown,
        ];
    }
}

