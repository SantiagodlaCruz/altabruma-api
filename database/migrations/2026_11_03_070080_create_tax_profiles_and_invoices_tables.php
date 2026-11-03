<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('rfc', 13)->index();
            $table->string('legal_name', 255);
            $table->char('tax_regime_code', 3);
            $table->char('fiscal_postal_code', 5);
            $table->string('default_cfdi_use_code', 5)->default('G01');
            $table->string('billing_email', 150);
            $table->string('csf_file_path', 255)->nullable();
            $table->boolean('is_default')->default(true);
            $table->timestamps();
        });

        Schema::create('invoice_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained('orders');
            $table->foreignId('tax_profile_id')->constrained('tax_profiles');
            $table->string('rfc_snapshot', 13);
            $table->string('legal_name_snapshot', 255);
            $table->char('tax_regime_snapshot', 3);
            $table->char('fiscal_postal_code_snapshot', 5);
            $table->string('cfdi_use_code', 5);
            $table->char('payment_form_sat_code', 2)->default('04');
            $table->char('payment_method_sat_code', 3)->default('PUE');
            $table->string('status', 30)->default('requested');
            $table->string('provider', 40)->default('manual_sat_portal');
            $table->string('cfdi_uuid', 60)->nullable()->unique();
            $table->string('xml_file_path', 255)->nullable();
            $table->string('pdf_file_path', 255)->nullable();
            $table->text('admin_notes')->nullable();
            $table->timestamp('stamped_at')->nullable();
            $table->foreignId('processed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_requests');
        Schema::dropIfExists('tax_profiles');
    }
};

