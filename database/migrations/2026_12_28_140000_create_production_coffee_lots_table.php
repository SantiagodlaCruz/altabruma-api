<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('production_coffee_lots', function (Blueprint $table) {
            $table->id();
            $table->string('lot_code', 20);
            $table->string('category_label', 60);
            $table->date('received_at');
            $table->decimal('green_weight_kg', 10, 3)->nullable();
            $table->decimal('roasted_weight_kg', 10, 3);
            $table->decimal('remaining_weight_kg', 10, 3);
            $table->decimal('shrinkage_percent', 5, 2)->nullable();
            $table->decimal('green_total_cost_mxn', 12, 2)->default(0.00);
            $table->decimal('extra_cost_mxn', 12, 2)->default(0.00);
            $table->decimal('total_cost_mxn', 12, 2)->default(0.00);
            $table->decimal('cost_per_kg_mxn', 10, 2)->default(0.00);
            $table->foreignId('business_expense_id')->nullable()->constrained('business_expenses')->nullOnDelete();
            $table->string('notes', 255)->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['category_label', 'remaining_weight_kg', 'received_at'], 'prod_coffee_lots_lookup_idx');
        });

        Schema::table('inventory_cost_lots', function (Blueprint $table) {
            $table->foreignId('production_coffee_lot_id')
                ->nullable()
                ->after('tariff_id')
                ->constrained('production_coffee_lots')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('inventory_cost_lots', function (Blueprint $table) {
            $table->dropConstrainedForeignId('production_coffee_lot_id');
        });

        Schema::dropIfExists('production_coffee_lots');
    }
};
