<?php

namespace Database\Factories;

use App\Models\FestivalBattleRound;
use App\Models\FestivalCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FestivalBattleRound>
 */
class FestivalBattleRoundFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'festival_category_id' => FestivalCategory::factory()->state(['competition_format' => 'knockout']),
            'account_id' => fn (array $attributes): int => FestivalCategory::findOrFail($attributes['festival_category_id'])->account_id,
            'festival_edition_id' => fn (array $attributes): int => FestivalCategory::findOrFail($attributes['festival_category_id'])->festival_edition_id,
            'number' => 1,
            'is_final' => false,
            'closed_at' => null,
        ];
    }
}
