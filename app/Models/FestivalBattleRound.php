<?php

namespace App\Models;

use Database\Factories\FestivalBattleRoundFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['account_id', 'festival_edition_id', 'festival_category_id', 'number', 'is_final', 'closed_at'])]
class FestivalBattleRound extends Model
{
    /** @use HasFactory<FestivalBattleRoundFactory> */
    use HasFactory;

    protected $attributes = ['is_final' => false];

    protected function casts(): array
    {
        return ['number' => 'integer', 'is_final' => 'boolean', 'closed_at' => 'datetime'];
    }

    public function edition(): BelongsTo
    {
        return $this->belongsTo(FestivalEdition::class, 'festival_edition_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(FestivalCategory::class, 'festival_category_id');
    }

    public function matches(): HasMany
    {
        return $this->hasMany(FestivalBattleMatch::class);
    }
}
