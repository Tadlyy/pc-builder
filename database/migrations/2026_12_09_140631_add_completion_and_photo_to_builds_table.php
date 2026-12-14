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
        Schema::table('builds', function (Blueprint $table): void {
            $table->boolean('is_complete')->default(false);
            $table->string('photo_path')->nullable();
            $table->index(['is_public', 'is_complete', 'photo_path']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('builds', function (Blueprint $table): void {
            $table->dropIndex(['is_public', 'is_complete', 'photo_path']);
            $table->dropColumn(['is_complete', 'photo_path']);
        });
    }
};
