<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_list_variant_tiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('price_list_id')->constrained('price_lists')->cascadeOnDelete();
            $table->foreignId('product_variant_id')->constrained('product_variants')->cascadeOnDelete();
            $table->integer('min_quantity')->default(1);
            $table->decimal('fixed_unit_price_mxn', 12, 2);
            $table->timestamps();

            $table->unique(['price_list_id', 'product_variant_id', 'min_quantity'], 'uniq_price_list_variant_tier');
        });

        Schema::create('wholesale_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('business_name', 180);
            $table->string('contact_name', 150);
            $table->string('email', 150)->index();
            $table->string('phone', 30);
            $table->string('rfc', 15)->nullable();
            $table->string('city', 100);
            $table->string('state', 100);
            $table->decimal('estimated_monthly_consumption_kg', 8, 2);
            $table->string('espresso_machine_or_methods', 255)->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 30)->default('pending');
            $table->foreignId('assigned_price_list_id')->nullable()->constrained('price_lists')->nullOnDelete();
            $table->text('admin_review_notes')->nullable();
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wholesale_applications');
        Schema::dropIfExists('price_list_variant_tiers');
    }
};

