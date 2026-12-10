<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->unsignedSmallInteger('completed_cycles_count')
                ->default(0)
                ->after('failed_attempts_count');
            $table->unsignedTinyInteger('discount_starts_at_cycle')
                ->default(1)
                ->after('completed_cycles_count');
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropColumn(['completed_cycles_count', 'discount_starts_at_cycle']);
        });
    }
};
