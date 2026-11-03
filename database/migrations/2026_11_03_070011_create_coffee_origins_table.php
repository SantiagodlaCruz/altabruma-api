<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coffee_origins', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->string('producer_name', 150)->nullable();
            $table->string('country', 80)->default('México');
            $table->string('state', 80);
            $table->string('municipality', 100);
            $table->integer('altitude_min_masl')->nullable();
            $table->integer('altitude_max_masl')->nullable();
            $table->json('botanical_varieties')->nullable();
            $table->string('process_method', 80);
            $table->string('harvest_year', 20)->nullable();
            $table->longText('story_markdown')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('coffee_origins');
    }
};

