<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('label', 80)->nullable();
            $table->string('recipient_name', 150);
            $table->string('recipient_phone', 30);
            $table->string('street', 150);
            $table->string('ext_number', 30);
            $table->string('int_number', 30)->nullable();
            $table->string('neighborhood', 120);
            $table->string('city', 100);
            $table->string('municipality', 100);
            $table->string('state_code', 10);
            $table->string('state_name', 100);
            $table->string('postal_code', 10)->index();
            $table->char('country_code', 2)->default('MX');
            $table->text('delivery_references')->nullable();
            $table->boolean('is_default_shipping')->default(false);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['user_id', 'is_default_shipping']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('addresses');
    }
};

