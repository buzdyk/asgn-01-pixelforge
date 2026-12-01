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
        Schema::create('charges', function (Blueprint $table) {
            $table->id();
            // At most one charge per generation, whatever the PHP code checks.
            $table->foreignUuid('generation_id')->unique();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            // The generation, and its owner: a charge of one user for the generation of another fails.
            $table->foreign(['generation_id', 'user_id'])
                ->references(['id', 'user_id'])
                ->on('generations')
                ->restrictOnDelete();
            // Money: bigint nanodollars (ADR 0002).
            $table->bigInteger('provider_cost');
            $table->bigInteger('user_charge');
            // The completed_at of Pixelforge.
            $table->timestamp('completed_at');
            $table->timestamps();

            // The per-day report, for all users and for one.
            $table->index('completed_at');
            $table->index(['user_id', 'completed_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('charges');
    }
};
