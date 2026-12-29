<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_assets', function (Blueprint $table): void {
            $table->id();
            $table->string('asset_code', 32)->unique();
            $table->string('name', 180);
            $table->string('category', 40)->index();
            $table->string('brand_model', 150)->nullable();
            $table->string('serial_number', 100)->nullable();
            $table->unsignedInteger('quantity')->default(1);
            $table->decimal('unit_cost_mxn', 12, 2)->default(0.00);
            $table->decimal('total_cost_mxn', 12, 2)->default(0.00);
            $table->date('acquired_at')->nullable();
            $table->string('status', 30)->default('active')->index();
            $table->string('location_or_holder', 150)->nullable();
            $table->foreignId('responsible_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('business_expense_id')->nullable()->constrained('business_expenses')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_assets');
    }
};
