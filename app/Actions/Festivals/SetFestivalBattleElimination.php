<?php

namespace App\Actions\Festivals;

use App\Enums\FestivalCompetitionFormat;
use App\Models\FestivalEdition;
use App\Models\FestivalEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class SetFestivalBattleElimination
{
    public function __construct(private readonly FestivalActivityRecorder $activity) {}

    public function execute(FestivalEdition $edition, FestivalEntry $entry, User $actor, bool $eliminated): FestivalEntry
    {
        return DB::transaction(function () use ($edition, $entry, $actor, $eliminated): FestivalEntry {
            $edition = FestivalEdition::query()->whereKey($edition->id)->where('account_id', $edition->account_id)
                ->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('manageFestivals', $edition->account);
            $entry = FestivalEntry::query()->whereKey($entry->id)->where('account_id', $edition->account_id)
                ->where('festival_edition_id', $edition->id)
                ->whereHas('category', fn ($query) => $query->where('account_id', $edition->account_id)
                    ->where('festival_edition_id', $edition->id)->where('competition_format', FestivalCompetitionFormat::Knockout))
                ->lockForUpdate()->firstOrFail();
            if ($entry->battle_eliminated !== $eliminated) {
                $entry->forceFill(['battle_eliminated' => $eliminated])->save();
                $this->activity->record($entry, 'battle.elimination_updated', $edition, $actor, ['eliminated' => $eliminated]);
            }

            return $entry;
        }, 3);
    }
}
