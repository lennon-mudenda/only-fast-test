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
        Schema::table('profiles', function (Blueprint $table) {
            $table->unsignedBigInteger('external_id')->nullable()->change();
            $table->uuid('refresh_token')->nullable();
            $table->index(['next_refresh_at', 'refresh_pending_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->unsignedBigInteger('external_id')->nullable(false)->change();
            $table->dropIndex(['next_refresh_at', 'refresh_pending_at']);
            $table->dropColumn('refresh_token');
        });
    }
};
