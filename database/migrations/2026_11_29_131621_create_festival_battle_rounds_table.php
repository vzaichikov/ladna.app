<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('festival_battle_rounds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('festival_edition_id')->constrained()->cascadeOnDelete();
            $table->foreignId('festival_category_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('number');
            $table->boolean('is_final')->default(false);
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->unique(['festival_category_id', 'number'], 'festival_battle_round_number_unique');
            $table->index(['festival_edition_id', 'closed_at'], 'festival_battle_round_open_idx');
        });

        Schema::table('festival_battle_matches', function (Blueprint $table): void {
            $table->foreignId('festival_battle_round_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('manual_round_key')->storedAs('COALESCE(festival_battle_round_id, 0)');
            $table->unique(['festival_category_id', 'round', 'position', 'manual_round_key'], 'festival_battle_round_position_unique');
        });

        Schema::table('festival_battle_matches', function (Blueprint $table): void {
            $table->dropUnique('festival_battle_category_round_position_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('festival_battle_matches')->whereNotNull('festival_battle_round_id')->exists()) {
            throw new RuntimeException('Manual battle history must be preserved. Use a forward migration.');
        }

        Schema::table('festival_battle_matches', function (Blueprint $table): void {
            $table->unique(['festival_category_id', 'round', 'position'], 'festival_battle_category_round_position_unique');
            $table->dropUnique('festival_battle_round_position_unique');
            $table->dropColumn('manual_round_key');
            $table->dropConstrainedForeignId('festival_battle_round_id');
        });
        Schema::dropIfExists('festival_battle_rounds');
    }
};
