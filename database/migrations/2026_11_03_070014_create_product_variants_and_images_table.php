<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('sku', 80)->unique();
            $table->string('barcode', 80)->nullable();
            $table->foreignId('grind_type_id')->nullable()->constrained('grind_types')->nullOnDelete();
            $table->decimal('weight_grams', 10, 2)->nullable();
            $table->string('presentation_label', 100);
            $table->json('custom_attributes')->nullable();
            $table->string('fulfillment_mode', 40)->default('pre_packed');
            $table->decimal('base_price_mxn', 12, 2);
            $table->decimal('compare_at_price_mxn', 12, 2)->nullable();
            $table->decimal('cost_estimate_mxn', 12, 2)->nullable();
            $table->integer('min_purchase_qty')->default(1);
            $table->integer('max_purchase_qty')->nullable();
            $table->decimal('shipping_weight_kg', 8, 3)->default(0.250);
            $table->decimal('length_cm', 6, 2)->default(15.00);
            $table->decimal('width_cm', 6, 2)->default(10.00);
            $table->decimal('height_cm', 6, 2)->default(22.00);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['product_id', 'grind_type_id', 'weight_grams']);
        });

        Schema::create('product_images', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->string('path', 255);
            $table->string('alt_text', 150)->nullable();
            $table->boolean('is_primary')->default(false);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_images');
        Schema::dropIfExists('product_variants');
    }
};

