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
        Schema::table('festival_editions', function (Blueprint $table) {
            $table->boolean('manual_battle_control')->default(false);
            $table->foreignId('active_battle_match_id')->nullable()->constrained('festival_battle_matches')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('festival_editions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('active_battle_match_id');
            $table->dropColumn('manual_battle_control');
        });
    }
};
