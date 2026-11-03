<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_payment_methods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('gateway', 30);
            $table->string('gateway_customer_id', 120);
            $table->string('gateway_payment_method_id', 120)->unique();
            $table->string('card_brand', 40)->nullable();
            $table->char('card_last_four', 4)->nullable();
            $table->unsignedTinyInteger('exp_month')->nullable();
            $table->unsignedSmallInteger('exp_year')->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained('users');
            $table->string('status', 30)->default('active');
            $table->unsignedSmallInteger('interval_days')->default(14);
            $table->date('next_billing_date')->index();
            $table->foreignId('preferred_shipping_address_id')->constrained('addresses');
            $table->string('payment_gateway', 30);
            $table->foreignId('customer_payment_method_id')->nullable()->constrained('customer_payment_methods')->nullOnDelete();
            $table->unsignedTinyInteger('failed_attempts_count')->default(0);
            $table->date('paused_until')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancellation_reason', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('subscription_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_id')->constrained('subscriptions')->cascadeOnDelete();
            $table->foreignId('product_variant_id')->constrained('product_variants');
            $table->unsignedInteger('quantity')->default(1);
            $table->decimal('unit_price_locked_mxn', 12, 2)->nullable();
            $table->decimal('discount_percent', 5, 2)->default(0.00);
            $table->timestamps();
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_number', 40)->unique();
            $table->uuid('public_tracking_token')->unique();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_guest_order')->default(false);
            $table->string('guest_name', 150)->nullable();
            $table->string('guest_email', 150)->nullable()->index();
            $table->string('guest_phone', 30)->nullable();
            $table->string('order_type', 30)->default('single_b2c');
            $table->foreignId('subscription_id')->nullable()->constrained('subscriptions')->nullOnDelete();
            $table->foreignId('coupon_id')->nullable()->constrained('coupons')->nullOnDelete();
            $table->string('coupon_code_snapshot', 50)->nullable();
            $table->string('status', 40)->default('pending_payment');
            $table->decimal('subtotal_mxn', 12, 2);
            $table->decimal('discount_total_mxn', 12, 2)->default(0.00);
            $table->decimal('shipping_total_mxn', 12, 2)->default(0.00);
            $table->decimal('shipping_tax_mxn', 12, 2)->default(0.00);
            $table->decimal('items_tax_total_mxn', 12, 2)->default(0.00);
            $table->decimal('grand_total_mxn', 12, 2);
            $table->decimal('total_weight_grams', 12, 2)->default(0.00);
            $table->json('shipping_address_snapshot');
            $table->text('customer_notes')->nullable();
            $table->text('internal_admin_notes')->nullable();
            $table->boolean('requires_cfdi_invoice')->default(false);
            $table->timestamp('stock_reserved_until')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products');
            $table->foreignId('product_variant_id')->constrained('product_variants');
            $table->foreignId('assigned_coffee_batch_id')->nullable()->constrained('coffee_batches')->nullOnDelete();
            $table->string('sku_snapshot', 80);
            $table->string('product_name_snapshot', 180);
            $table->string('variant_label_snapshot', 120);
            $table->string('grind_type_snapshot', 80)->nullable();
            $table->decimal('weight_grams_snapshot', 10, 2)->nullable();
            $table->string('fulfillment_mode_snapshot', 40);
            $table->unsignedInteger('quantity')->default(1);
            $table->decimal('unit_price_mxn', 12, 2);
            $table->decimal('discount_amount_mxn', 12, 2)->default(0.00);
            $table->decimal('tax_rate', 5, 2)->default(0.00);
            $table->decimal('tax_amount_mxn', 12, 2)->default(0.00);
            $table->decimal('line_total_mxn', 12, 2);
            $table->boolean('is_prepared')->default(false);
            $table->timestamp('prepared_at')->nullable();
            $table->foreignId('prepared_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('order_status_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('previous_status', 40)->nullable();
            $table->string('new_status', 40);
            $table->text('comment')->nullable();
            $table->boolean('is_visible_to_customer')->default(true);
            $table->foreignId('changed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('order_settings', function (Blueprint $table) {
            $table->id();
            $table->string('setting_key', 80)->unique();
            $table->json('setting_value');
            $table->string('description', 255);
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_settings');
        Schema::dropIfExists('order_status_histories');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('subscription_items');
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('customer_payment_methods');
    }
};

