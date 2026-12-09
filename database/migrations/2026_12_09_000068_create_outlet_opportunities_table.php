<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Outlet opportunity profiles: Claude's reading of an outlet's opportunities
 * from its details and area, and the vectors of its opportunity and need
 * lines for the match part of product suggestions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outlet_opportunities', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('lead_id')->unique();
            $table->string('input_hash', 64)->nullable();
            $table->string('model', 80)->nullable();
            $table->json('profile');
            $table->longText('embeddings')->nullable();
            $table->string('embedding_model', 80)->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamps();

            $table->foreign('lead_id')->references('id')->on('leads')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outlet_opportunities');
    }
};
