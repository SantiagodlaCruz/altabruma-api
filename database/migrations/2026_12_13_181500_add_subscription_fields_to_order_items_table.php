<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->boolean('is_subscription')
                ->default(false)
                ->after('fulfillment_mode_snapshot');
            $table->unsignedSmallInteger('subscription_interval_days')
                ->nullable()
                ->after('is_subscription');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn(['is_subscription', 'subscription_interval_days']);
        });
    }
};
