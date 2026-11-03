<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CoffeeOrigin extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'producer_name',
        'country',
        'state',
        'municipality',
        'altitude_min_masl',
        'altitude_max_masl',
        'botanical_varieties',
        'process_method',
        'harvest_year',
        'story_markdown',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'botanical_varieties' => 'array',
            'altitude_min_masl' => 'integer',
            'altitude_max_masl' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function inventoryItems(): HasMany
    {
        return $this->hasMany(InventoryItem::class);
    }
}

