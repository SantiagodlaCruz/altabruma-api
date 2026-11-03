<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GrindType extends Model
{
    use HasFactory;

    protected $fillable = [
        'code',
        'name',
        'coarse_level',
        'description',
        'icon_svg',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'coarse_level' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }
}

