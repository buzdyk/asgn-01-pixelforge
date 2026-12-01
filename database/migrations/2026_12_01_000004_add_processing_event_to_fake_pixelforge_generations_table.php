<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The raw body of the generation.processing event of a [reorder] generation: the fake sends it
     * again, byte for byte, after generation.succeeded (ADR 0009).
     */
    public function up(): void
    {
        Schema::table('fake_pixelforge_generations', function (Blueprint $table) {
            $table->text('processing_event')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('fake_pixelforge_generations', function (Blueprint $table) {
            $table->dropColumn('processing_event');
        });
    }
};
