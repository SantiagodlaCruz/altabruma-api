<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('code', 30)->unique();
            $table->json('address_json')->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('inventory_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_id')->constrained('warehouses');
            $table->foreignId('coffee_origin_id')->nullable()->constrained('coffee_origins')->nullOnDelete();
            $table->string('internal_code', 60)->unique();
            $table->string('name', 180);
            $table->string('item_type', 40);
            $table->string('unit_of_measure', 20)->default('units');
            $table->decimal('stock_on_hand', 14, 3)->default(0.000);
            $table->decimal('stock_reserved', 14, 3)->default(0.000);
            $table->decimal('reorder_threshold', 14, 3)->default(0.000);
            $table->decimal('average_unit_cost_mxn', 12, 4)->default(0.0000);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('coffee_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_item_id')->constrained('inventory_items');
            $table->foreignId('parent_green_batch_id')->nullable()->constrained('coffee_batches')->nullOnDelete();
            $table->string('batch_code', 60)->unique();
            $table->string('batch_type', 30);
            $table->string('roast_level', 40)->nullable();
            $table->dateTime('roasted_at')->nullable();
            $table->date('best_before_at')->nullable();
            $table->decimal('initial_quantity_grams', 14, 3);
            $table->decimal('remaining_quantity_grams', 14, 3);
            $table->decimal('green_input_grams', 14, 3)->nullable();
            $table->decimal('shrinkage_percent', 5, 2)->nullable();
            $table->decimal('moisture_percent', 5, 2)->nullable();
            $table->text('roast_profile_notes')->nullable();
            $table->foreignId('roasted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_exhausted')->default(false);
            $table->timestamps();

            $table->index(['inventory_item_id', 'is_exhausted', 'roasted_at']);
        });

        Schema::create('variant_inventory_recipes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_variant_id')->constrained('product_variants')->cascadeOnDelete();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->cascadeOnDelete();
            $table->decimal('quantity_required', 12, 3);
            $table->timestamps();
        });

        Schema::create('inventory_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_item_id')->constrained('inventory_items');
            $table->foreignId('coffee_batch_id')->nullable()->constrained('coffee_batches')->nullOnDelete();
            $table->string('movement_type', 40);
            $table->decimal('quantity_delta', 14, 3);
            $table->decimal('stock_before', 14, 3);
            $table->decimal('stock_after', 14, 3);
            $table->decimal('unit_cost_mxn', 12, 4)->nullable();
            $table->nullableMorphs('reference');
            $table->string('notes', 255)->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_movements');
        Schema::dropIfExists('variant_inventory_recipes');
        Schema::dropIfExists('coffee_batches');
        Schema::dropIfExists('inventory_items');
        Schema::dropIfExists('warehouses');
    }
};

