<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coupons', function (Blueprint $table) {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('description', 255)->nullable();
            $table->string('discount_type', 30)->comment('percentage, fixed_amount, free_shipping');
            $table->decimal('discount_value', 12, 2);
            $table->decimal('min_subtotal_mxn', 12, 2)->default(0.00);
            $table->decimal('max_discount_mxn', 12, 2)->nullable();
            $table->boolean('applies_to_subscriptions')->default(false);
            $table->boolean('applies_to_wholesale')->default(false);
            $table->integer('usage_limit_total')->nullable();
            $table->integer('usage_limit_per_user')->default(1);
            $table->integer('times_used')->default(0);
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('carts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('guest_token', 100)->nullable()->index();
            $table->foreignId('coupon_id')->nullable()->constrained('coupons')->nullOnDelete();
            $table->char('currency', 3)->default('MXN');
            $table->timestamp('expires_at')->nullable();
            $table->unsignedBigInteger('converted_order_id')->nullable();
            $table->timestamps();
        });

        Schema::create('cart_items', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('cart_id')->constrained('carts')->cascadeOnDelete();
            $table->foreignId('product_variant_id')->constrained('product_variants')->cascadeOnDelete();
            $table->unsignedInteger('quantity')->default(1);
            $table->boolean('is_subscription')->default(false);
            $table->unsignedSmallInteger('subscription_interval_days')->nullable();
            $table->timestamps();

            $table->unique(
                ['cart_id', 'product_variant_id', 'is_subscription', 'subscription_interval_days'],
                'uniq_cart_item_variant_sub'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cart_items');
        Schema::dropIfExists('carts');
        Schema::dropIfExists('coupons');
    }
};

