<?php

namespace App\Actions\Festivals;

use App\Enums\FestivalBattleMatchStatus;
use App\Models\FestivalBattleMatch;
use App\Models\FestivalEdition;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ControlFestivalBattles
{
    public function __construct(private readonly FestivalActivityRecorder $activity) {}

    public function execute(FestivalEdition $edition, User $actor, bool $manual, ?int $matchId = null): FestivalEdition
    {
        return DB::transaction(function () use ($edition, $actor, $manual, $matchId): FestivalEdition {
            $edition = FestivalEdition::query()->whereKey($edition->id)->where('account_id', $edition->account_id)->lockForUpdate()->firstOrFail();
            if ($matchId !== null) {
                abort_unless($manual, 404);
                $match = FestivalBattleMatch::query()->whereKey($matchId)->where('account_id', $edition->account_id)
                    ->where('festival_edition_id', $edition->id)->whereNotNull('festival_battle_round_id')
                    ->where('status', FestivalBattleMatchStatus::Ready->value)->whereHas('manualRound', fn ($query) => $query->whereNull('closed_at'))
                    ->lockForUpdate()->firstOrFail();
                abort_unless($edition->manual_battle_control && $edition->active_battle_match_id === $match->id, 404);

                return $edition;
            }
            if ($edition->manual_battle_control === $manual) {
                return $edition;
            }
            $edition->forceFill(['manual_battle_control' => $manual, 'active_battle_match_id' => null])->save();
            $unfinished = FestivalBattleMatch::query()->where('account_id', $edition->account_id)
                ->where('festival_edition_id', $edition->id)->whereNotNull('festival_battle_round_id')
                ->whereHas('manualRound', fn ($query) => $query->whereNull('closed_at'))
                ->where('status', '!=', FestivalBattleMatchStatus::Completed->value)->lockForUpdate()->get();
            foreach ($unfinished as $match) {
                $this->activity->record($match, 'battle.manual_pair_cancelled', $edition, $actor);
                $match->delete();
            }
            $this->activity->record($edition, 'battle.control_updated', $edition, $actor, [
                'manual' => $manual, 'active_match_id' => null,
            ]);

            return $edition;
        }, 3);
    }
}
