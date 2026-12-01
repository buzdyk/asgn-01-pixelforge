<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The source of a "Try again" copy. The unique index allows one copy per source row, so a
     * double click cannot start two paid generations.
     */
    public function up(): void
    {
        Schema::table('generations', function (Blueprint $table) {
            $table->foreignUuid('retry_of_id')->nullable()->unique()->constrained('generations');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('generations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('retry_of_id');
        });
    }
};
