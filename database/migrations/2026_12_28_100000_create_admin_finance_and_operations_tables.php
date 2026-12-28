<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_product_tariffs', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->foreignId('product_variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->foreignId('inventory_item_id')->nullable()->constrained('inventory_items')->nullOnDelete();
            $table->string('display_name', 140);
            $table->string('category_label', 60);
            $table->unsignedInteger('weight_grams');
            $table->boolean('is_sample')->default(false);
            $table->decimal('coffee_cost_mxn', 10, 2)->default(0.00);
            $table->decimal('bag_cost_mxn', 10, 2)->default(0.00);
            $table->decimal('label_cost_mxn', 10, 2)->default(0.00);
            $table->decimal('commission_cost_mxn', 10, 2)->default(0.00);
            $table->decimal('unit_cost_mxn', 10, 2)->default(0.00);
            $table->decimal('public_price_mxn', 10, 2)->default(0.00);
            $table->decimal('wholesale_5kg_price_mxn', 10, 2)->default(0.00);
            $table->decimal('wholesale_10kg_price_mxn', 10, 2)->default(0.00);
            $table->decimal('wholesale_20kg_price_mxn', 10, 2)->default(0.00);
            $table->decimal('reseller_price_mxn', 10, 2)->default(0.00);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('direct_sales', function (Blueprint $table) {
            $table->id();
            $table->string('sale_number', 32)->unique();
            $table->date('sold_at');
            $table->string('customer_name', 160)->default('Venta Directa');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('pricing_tier', 24);
            $table->string('wholesale_tier_applied', 16)->nullable();
            $table->string('payment_status', 24);
            $table->string('payment_method', 24)->default('cash');
            $table->date('paid_at')->nullable();
            $table->string('delivery_status', 24)->default('delivered');
            $table->dateTime('delivered_at')->nullable();
            $table->unsignedInteger('total_weight_grams')->default(0);
            $table->decimal('subtotal_mxn', 12, 2)->default(0.00);
            $table->decimal('total_cost_mxn', 12, 2)->default(0.00);
            $table->decimal('gross_profit_mxn', 12, 2)->default(0.00);
            $table->boolean('deducted_inventory')->default(true);
            $table->text('notes')->nullable();
            $table->foreignId('registered_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index('sold_at');
            $table->index('payment_status');
            $table->index('delivery_status');
            $table->index('registered_by_user_id');
        });

        Schema::create('direct_sale_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('direct_sale_id')->constrained('direct_sales')->cascadeOnDelete();
            $table->foreignId('tariff_id')->nullable()->constrained('admin_product_tariffs')->nullOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->string('product_name_snapshot', 160);
            $table->string('category_snapshot', 60);
            $table->unsignedInteger('weight_grams');
            $table->unsignedInteger('quantity');
            $table->decimal('unit_price_mxn', 10, 2)->default(0.00);
            $table->decimal('unit_cost_mxn', 10, 2)->default(0.00);
            $table->decimal('line_total_mxn', 12, 2)->default(0.00);
            $table->decimal('line_cost_mxn', 12, 2)->default(0.00);
            $table->decimal('line_profit_mxn', 12, 2)->default(0.00);
            $table->timestamps();
        });

        Schema::create('business_expenses', function (Blueprint $table) {
            $table->id();
            $table->date('spent_at');
            $table->string('entry_type', 28)->default('expense');
            $table->string('category', 32);
            $table->string('responsible_label', 120);
            $table->foreignId('responsible_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('description', 255);
            $table->decimal('amount_mxn', 12, 2);
            $table->string('payment_method', 24)->default('cash');
            $table->foreignId('inventory_movement_id')->nullable()->constrained('inventory_movements')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index('spent_at');
            $table->index('entry_type');
            $table->index('category');
            $table->index('created_by_user_id');
        });

        Schema::create('cash_register_cuts', function (Blueprint $table) {
            $table->id();
            $table->string('cut_number', 32)->unique();
            $table->string('cut_type', 20);
            $table->date('period_start');
            $table->date('period_end');
            $table->decimal('opening_balance_mxn', 12, 2)->default(0.00);
            $table->decimal('online_revenue_mxn', 12, 2)->default(0.00);
            $table->decimal('direct_sales_revenue_mxn', 12, 2)->default(0.00);
            $table->decimal('capital_contributions_mxn', 12, 2)->default(0.00);
            $table->decimal('total_expenses_mxn', 12, 2)->default(0.00);
            $table->decimal('withdrawals_mxn', 12, 2)->default(0.00);
            $table->decimal('expected_balance_mxn', 12, 2)->default(0.00);
            $table->decimal('actual_counted_mxn', 12, 2)->default(0.00);
            $table->decimal('difference_mxn', 12, 2)->default(0.00);
            $table->string('status', 20);
            $table->text('notes')->nullable();
            $table->foreignId('closed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_register_cuts');
        Schema::dropIfExists('business_expenses');
        Schema::dropIfExists('direct_sale_items');
        Schema::dropIfExists('direct_sales');
        Schema::dropIfExists('admin_product_tariffs');
    }
};
