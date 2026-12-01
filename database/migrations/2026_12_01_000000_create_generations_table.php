<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('generations', function (Blueprint $table) {
            // Ours: also the Idempotency-Key and metadata.local_id of the submit.
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            // Unique, and Postgres lets many rows hold null: each pending row has none yet.
            $table->string('pixelforge_id')->nullable()->unique();
            $table->string('status')->default('pending');
            $table->text('prompt');
            $table->string('size');
            $table->string('quality');
            $table->jsonb('reference_images');
            // Money: bigint nanodollars (ADR 0002). The estimate range is of the user charge, the
            // 25% markup included (provider cost * 5 / 4), not of the provider cost. Never a charge.
            $table->bigInteger('estimate_min');
            $table->bigInteger('estimate_max');
            // As received from Pixelforge: the rates stay decimal strings.
            $table->jsonb('rates')->nullable();
            $table->jsonb('usage')->nullable();
            $table->bigInteger('provider_cost')->nullable();
            $table->bigInteger('user_charge')->nullable();
            $table->text('image_url')->nullable();
            $table->timestamp('image_url_expires_at')->nullable();
            $table->string('error_code')->nullable();
            $table->text('error_message')->nullable();
            // The created_at of Pixelforge.
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('started_at')->nullable();
            // Succeeded or failed.
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->timestamps();

            // The polling fallback: the rows of a status that have not moved for a while.
            $table->index(['status', 'updated_at']);
            // The history of a user.
            $table->index(['user_id', 'created_at']);
            // The target of the foreign key of charges, which ties a charge to the owner of its generation.
            $table->unique(['id', 'user_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('generations');
    }
};
