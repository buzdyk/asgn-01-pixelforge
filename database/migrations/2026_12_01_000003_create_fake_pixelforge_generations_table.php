<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The store of the fake Pixelforge driver (ADR 0009): the generations that the fake API knows.
     */
    public function up(): void
    {
        Schema::create('fake_pixelforge_generations', function (Blueprint $table) {
            // 'gen_' + ULID, as the ids of Pixelforge.
            $table->string('id')->primary();
            $table->string('status');
            $table->text('prompt');
            $table->string('size');
            $table->string('quality');
            $table->jsonb('reference_images');
            $table->jsonb('metadata');
            $table->text('image_url')->nullable();
            $table->timestamp('image_url_expires_at')->nullable();
            $table->jsonb('usage')->nullable();
            // USD per 1M tokens as decimal strings, fixed at the create.
            $table->jsonb('rates');
            $table->jsonb('error')->nullable();
            // At most one generation per key: a second insert of a key fails, and the fake replays.
            $table->string('idempotency_key')->unique();
            $table->string('params_hash');
            // The test keywords of the prompt, e.g. ["fail", "slow"].
            $table->jsonb('keywords');
            $table->timestamp('created_at');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();

            // The list, newest first, with or without a status filter. The id breaks a tie of
            // created_at: a ULID grows with the time of the create.
            $table->index(['created_at', 'id']);
            $table->index(['status', 'created_at', 'id']);
            // The usage report.
            $table->index(['status', 'completed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fake_pixelforge_generations');
    }
};
