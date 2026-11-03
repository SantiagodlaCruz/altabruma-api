<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CoffeeQualityTierEnum;
use App\Enums\ProductTypeEnum;
use App\Enums\RoastLevelEnum;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Product extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'uuid',
        'coffee_origin_id',
        'name',
        'slug',
        'product_type',
        'quality_tier',
        'sca_score',
        'roast_level',
        'tasting_notes',
        'recommended_brew_methods',
        'short_description',
        'description',
        'tax_rate',
        'sat_product_code',
        'allow_subscription',
        'subscription_discount_percent',
        'is_featured',
        'is_wholesale_only',
        'is_active',
        'meta_title',
        'meta_description',
    ];

    protected static function booted(): void
    {
        static::creating(function (Product $product): void {
            if (empty($product->uuid)) {
                $product->uuid = (string) Str::uuid();
            }
            if (empty($product->slug)) {
                $product->slug = Str::slug($product->name);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'product_type' => ProductTypeEnum::class,
            'quality_tier' => CoffeeQualityTierEnum::class,
            'roast_level' => RoastLevelEnum::class,
            'sca_score' => 'decimal:2',
            'tax_rate' => 'decimal:2',
            'subscription_discount_percent' => 'decimal:2',
            'tasting_notes' => 'array',
            'recommended_brew_methods' => 'array',
            'allow_subscription' => 'boolean',
            'is_featured' => 'boolean',
            'is_wholesale_only' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function coffeeOrigin(): BelongsTo
    {
        return $this->belongsTo(CoffeeOrigin::class);
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class);
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class)->orderBy('sort_order');
    }

    public function primaryImage(): HasOne
    {
        return $this->hasOne(ProductImage::class)->where('is_primary', true);
    }
}

