<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shipments', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('provider_type', 40);
            $table->string('carrier_code', 50);
            $table->string('carrier_name', 100);
            $table->string('service_level_name', 100);
            $table->string('external_shipment_id', 120)->nullable();
            $table->string('tracking_number', 100)->nullable()->index();
            $table->string('tracking_url', 500)->nullable();
            $table->string('label_file_url', 500)->nullable();
            $table->decimal('quoted_cost_mxn', 12, 2)->default(0.00);
            $table->decimal('actual_label_cost_mxn', 12, 2)->nullable();
            $table->unsignedSmallInteger('packages_count')->default(1);
            $table->decimal('total_weight_kg', 8, 3);
            $table->json('dimensions_snapshot');
            $table->string('status', 40)->default('pending_generation');
            $table->date('estimated_delivery_date')->nullable();
            $table->timestamp('shipped_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('shipment_tracking_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shipment_id')->constrained('shipments')->cascadeOnDelete();
            $table->string('status_mapped', 40);
            $table->string('carrier_status_code', 80)->nullable();
            $table->string('description', 255);
            $table->string('location_city', 120)->nullable();
            $table->dateTime('occurred_at');
            $table->string('source', 30)->default('webhook_api');
            $table->json('raw_payload')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['shipment_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipment_tracking_events');
        Schema::dropIfExists('shipments');
    }
};

