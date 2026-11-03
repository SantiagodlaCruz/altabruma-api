<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('coffee_origin_id')->nullable()->constrained('coffee_origins')->nullOnDelete();
            $table->string('name', 180);
            $table->string('slug', 200)->unique();
            $table->string('product_type', 40)->default('coffee');
            $table->string('quality_tier', 40)->nullable();
            $table->decimal('sca_score', 4, 2)->nullable();
            $table->string('roast_level', 40)->nullable();
            $table->json('tasting_notes')->nullable();
            $table->json('recommended_brew_methods')->nullable();
            $table->string('short_description', 500)->nullable();
            $table->longText('description')->nullable();
            $table->decimal('tax_rate', 5, 2)->default(0.00)->comment('0.00 para café, 16.00 para accesorios');
            $table->string('sat_product_code', 20)->default('50201706');
            $table->boolean('allow_subscription')->default(true);
            $table->decimal('subscription_discount_percent', 5, 2)->default(0.00);
            $table->boolean('is_featured')->default(false);
            $table->boolean('is_wholesale_only')->default(false);
            $table->boolean('is_active')->default(true);
            $table->string('meta_title', 160)->nullable();
            $table->string('meta_description', 255)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['product_type', 'is_active', 'is_wholesale_only']);
        });

        Schema::create('category_product', function (Blueprint $table) {
            $table->foreignId('category_id')->constrained('categories')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->primary(['category_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('category_product');
        Schema::dropIfExists('products');
    }
};

