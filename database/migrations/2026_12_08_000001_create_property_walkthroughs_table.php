<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cinematic walkthroughs: a short AI-made film (xAI Grok Imagine video) that moves through a listing
 * from photo to photo. One row per generation run; the listing shows its latest `ready` one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('property_walkthroughs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties')->cascadeOnDelete();
            $table->unsignedBigInteger('portal_user_id')->nullable()->index(); // listing owner, for the monthly limit
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->string('status', 20)->default('queued')->index(); // queued | generating | ready | failed | replaced
            $table->json('photos');             // gallery numbers used, in order
            $table->json('segments')->nullable(); // [{index, from, to, request_id, status, path, error}]
            $table->unsignedBigInteger('cost_ticks')->default(0); // xAI usage, 1 USD = 1e10 ticks
            $table->string('error', 500)->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['property_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('property_walkthroughs');
    }
};
