<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_cost_lots', function (Blueprint $table) {
            $table->id();
            $table->string('lot_code', 60);
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->cascadeOnDelete();
            $table->foreignId('tariff_id')->nullable()->constrained('admin_product_tariffs')->nullOnDelete();
            $table->date('received_at');
            $table->decimal('initial_quantity', 12, 3);
            $table->decimal('remaining_quantity', 12, 3);
            $table->decimal('coffee_cost_per_kg_mxn', 10, 2)->nullable();
            $table->decimal('bag_cost_mxn', 10, 2)->default(0.00);
            $table->decimal('label_cost_mxn', 10, 2)->default(0.00);
            $table->decimal('commission_cost_mxn', 10, 2)->default(0.00);
            $table->decimal('unit_cost_mxn', 10, 2);
            $table->string('notes', 255)->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['inventory_item_id', 'remaining_quantity', 'received_at'], 'inv_cost_lots_fifo_idx');
        });

        Schema::table('direct_sale_items', function (Blueprint $table) {
            $table->foreignId('inventory_cost_lot_id')
                ->nullable()
                ->after('product_variant_id')
                ->constrained('inventory_cost_lots')
                ->nullOnDelete();
            $table->string('lot_code_snapshot', 60)
                ->nullable()
                ->after('inventory_cost_lot_id');
        });
    }

    public function down(): void
    {
        Schema::table('direct_sale_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('inventory_cost_lot_id');
            $table->dropColumn('lot_code_snapshot');
        });

        Schema::dropIfExists('inventory_cost_lots');
    }
};
