<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('gateway', 30);
            $table->string('payment_method_type', 30);
            $table->string('gateway_payment_intent_id', 150)->nullable()->index();
            $table->string('gateway_charge_id', 150)->nullable()->index();
            $table->string('status', 40)->default('pending');
            $table->decimal('amount_mxn', 12, 2);
            $table->decimal('gateway_fee_mxn', 12, 2)->default(0.00);
            $table->decimal('gateway_fee_vat_mxn', 12, 2)->default(0.00);
            $table->decimal('net_received_mxn', 12, 2)->nullable();
            $table->string('spei_clabe_reference', 30)->nullable();
            $table->string('spei_bank_name', 80)->nullable();
            $table->string('cash_voucher_reference', 80)->nullable();
            $table->string('cash_voucher_url', 255)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->string('failure_code', 80)->nullable();
            $table->string('failure_message', 255)->nullable();
            $table->json('raw_gateway_response')->nullable();
            $table->timestamps();

            $table->index(['order_id', 'status']);
        });

        Schema::create('webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('gateway', 30);
            $table->string('external_event_id', 150);
            $table->string('event_type', 120);
            $table->json('payload');
            $table->string('processing_status', 30)->default('received');
            $table->text('error_log')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['gateway', 'external_event_id'], 'uniq_webhook_gateway_event');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
        Schema::dropIfExists('payments');
    }
};

