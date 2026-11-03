<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->uuid('uuid')->after('id')->unique();
            $table->string('phone', 30)->nullable()->after('email');
            $table->foreignId('price_list_id')->nullable()->after('password')->constrained('price_lists')->nullOnDelete();
            $table->string('stripe_customer_id', 100)->nullable()->index()->after('price_list_id');
            $table->string('mercadopago_customer_id', 100)->nullable()->after('stripe_customer_id');
            $table->string('cheqpay_customer_id', 100)->nullable()->after('mercadopago_customer_id');
            $table->timestamp('wholesale_approved_at')->nullable()->after('cheqpay_customer_id');
            $table->boolean('is_active')->default(true)->after('wholesale_approved_at');
            $table->softDeletes()->after('updated_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['price_list_id']);
            $table->dropColumn([
                'uuid',
                'phone',
                'price_list_id',
                'stripe_customer_id',
                'mercadopago_customer_id',
                'cheqpay_customer_id',
                'wholesale_approved_at',
                'is_active',
                'deleted_at',
            ]);
        });
    }
};

