<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('postal_codes', function (Blueprint $table) {
            $table->id();
            $table->char('postal_code', 5)->index();
            $table->string('sepomex_settlement_id', 10);
            $table->string('neighborhood', 150);
            $table->string('settlement_type', 60)->nullable();
            $table->string('municipality', 120);
            $table->string('city', 120)->nullable();
            $table->string('state_code', 10);
            $table->string('state_name', 100);
            $table->char('sepomex_state_id', 2)->nullable();
            $table->string('zone', 30)->nullable();
            $table->timestamps();

            $table->unique(['postal_code', 'sepomex_settlement_id'], 'postal_codes_cp_settlement_unique');
            $table->index(['state_code', 'postal_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('postal_codes');
    }
};
