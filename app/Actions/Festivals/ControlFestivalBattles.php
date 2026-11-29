<?php

namespace App\Actions\Festivals;

use App\Enums\FestivalBattleMatchStatus;
use App\Enums\FestivalCompetitionFormat;
use App\Models\FestivalBattleMatch;
use App\Models\FestivalEdition;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ControlFestivalBattles
{
    public function __construct(private readonly FestivalActivityRecorder $activity) {}

    public function execute(FestivalEdition $edition, User $actor, bool $manual, ?int $matchId = null): FestivalEdition
    {
        return DB::transaction(function () use ($edition, $actor, $manual, $matchId): FestivalEdition {
            $edition = FestivalEdition::query()->whereKey($edition->id)->lockForUpdate()->firstOrFail();
            $matches = FestivalBattleMatch::query()->where('account_id', $edition->account_id)
                ->where('festival_edition_id', $edition->id)->with('category')->orderBy('id')->lockForUpdate()->get();
            $matches->loadCount('votes');
            $active = $matches->firstWhere('id', $edition->active_battle_match_id);
            if ($active && $active->status !== FestivalBattleMatchStatus::Completed) {
                if ($manual && $matchId === $active->id) {
                    return $edition;
                }
                throw ValidationException::withMessages(['match' => __('app.festival_battle_finish_current')]);
            }
            if ($matches->contains(fn (FestivalBattleMatch $match): bool => $match->status !== FestivalBattleMatchStatus::Completed
                && $match->id !== $matchId && ($match->votes_count > 0 || $match->audience_votes_a !== null || $match->audience_votes_b !== null))) {
                throw ValidationException::withMessages(['match' => __('app.festival_battle_finish_current')]);
            }
            if ($matchId !== null) {
                $match = $matches->firstWhere('id', $matchId);
                abort_unless($manual && $match && $match->category->account_id === $edition->account_id && $match->category->festival_edition_id === $edition->id && $match->category->is_active && $match->category->competition_format === FestivalCompetitionFormat::Knockout, 404);
                $currentRound = $matches->where('festival_category_id', $match->festival_category_id)
                    ->where('status', '!=', FestivalBattleMatchStatus::Completed)->min('round');
                if ($match->status !== FestivalBattleMatchStatus::Ready || ! $match->entry_a_id || ! $match->entry_b_id || $match->round !== $currentRound) {
                    throw ValidationException::withMessages(['match' => __('app.festival_battle_match_not_open')]);
                }
            }
            $edition->forceFill(['manual_battle_control' => $manual, 'active_battle_match_id' => $matchId])->save();
            $this->activity->record($edition, 'battle.control_updated', $edition, $actor, [
                'manual' => $manual, 'active_match_id' => $matchId,
            ]);

            return $edition;
        }, 3);
    }
}
