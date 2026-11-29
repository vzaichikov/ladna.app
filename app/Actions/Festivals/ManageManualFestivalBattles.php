<?php

namespace App\Actions\Festivals;

use App\Enums\FestivalBattleMatchStatus;
use App\Enums\FestivalCompetitionFormat;
use App\Enums\FestivalEntryStatus;
use App\Models\FestivalActivityLog;
use App\Models\FestivalBattleMatch;
use App\Models\FestivalBattleRound;
use App\Models\FestivalCategory;
use App\Models\FestivalEdition;
use App\Models\FestivalEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManageManualFestivalBattles
{
    public function __construct(private readonly FestivalActivityRecorder $activity) {}

    public function startRound(FestivalEdition $edition, FestivalCategory $category, User $actor, bool $isFinal = false): FestivalBattleRound
    {
        return DB::transaction(function () use ($edition, $category, $actor, $isFinal): FestivalBattleRound {
            $edition = $this->lockEdition($edition);
            $category = FestivalCategory::query()->whereKey($category->id)->where('account_id', $edition->account_id)
                ->where('festival_edition_id', $edition->id)->where('is_active', true)->lockForUpdate()->firstOrFail();
            abort_unless($category->competition_format === FestivalCompetitionFormat::Knockout, 404);
            $rounds = FestivalBattleRound::query()->where('account_id', $edition->account_id)
                ->where('festival_edition_id', $edition->id)->where('festival_category_id', $category->id)->lockForUpdate()->get();
            if ($rounds->contains(fn (FestivalBattleRound $round): bool => $round->closed_at === null)) {
                throw ValidationException::withMessages(['round' => __('app.festival_battle_manual_round_open')]);
            }
            $round = FestivalBattleRound::query()->create([
                'account_id' => $edition->account_id,
                'festival_edition_id' => $edition->id,
                'festival_category_id' => $category->id,
                'number' => ((int) $rounds->max('number')) + 1,
                'is_final' => $isFinal,
            ]);
            $this->activity->record($round, 'battle.manual_round_started', $edition, $actor, ['number' => $round->number, 'is_final' => $isFinal]);

            return $round;
        }, 3);
    }

    public function updateRound(FestivalEdition $edition, FestivalBattleRound $round, User $actor, bool $isFinal): FestivalBattleRound
    {
        return DB::transaction(function () use ($edition, $round, $actor, $isFinal): FestivalBattleRound {
            $edition = $this->lockEdition($edition);
            $round = $this->lockRound($edition, $round);
            $round->update(['is_final' => $isFinal]);
            $this->activity->record($round, 'battle.manual_round_updated', $edition, $actor, ['is_final' => $isFinal]);

            return $round;
        }, 3);
    }

    public function closeRound(FestivalEdition $edition, FestivalBattleRound $round, User $actor): FestivalBattleRound
    {
        return DB::transaction(function () use ($edition, $round, $actor): FestivalBattleRound {
            $edition = $this->lockEdition($edition);
            $round = $this->lockRound($edition, $round);
            if ($round->closed_at !== null) {
                return $round;
            }
            $unfinished = $round->matches()->where('status', '!=', FestivalBattleMatchStatus::Completed->value)->lockForUpdate()->get();
            if ($unfinished->contains('id', $edition->active_battle_match_id)) {
                $edition->update(['active_battle_match_id' => null]);
            }
            $round->update(['closed_at' => now()]);
            $this->activity->record($round, 'battle.manual_round_closed', $edition, $actor);

            return $round;
        }, 3);
    }

    public function reopenRound(FestivalEdition $edition, FestivalBattleRound $round, User $actor): FestivalBattleRound
    {
        return DB::transaction(function () use ($edition, $round, $actor): FestivalBattleRound {
            $edition = $this->lockEdition($edition);
            $round = $this->lockRound($edition, $round);
            if ($round->closed_at === null) {
                return $round;
            }
            $otherOpenRound = FestivalBattleRound::query()->where('account_id', $edition->account_id)
                ->where('festival_edition_id', $edition->id)->where('festival_category_id', $round->festival_category_id)
                ->whereKeyNot($round->id)->whereNull('closed_at')->lockForUpdate()->first();
            if ($otherOpenRound !== null) {
                throw ValidationException::withMessages(['round' => __('app.festival_battle_reopen_other_round')]);
            }
            $unfinished = $round->matches()->where('status', '!=', FestivalBattleMatchStatus::Completed->value)
                ->lockForUpdate()->first();
            if ($unfinished !== null && $edition->active_battle_match_id !== null) {
                throw ValidationException::withMessages(['round' => __('app.festival_battle_reopen_active_pair')]);
            }
            $round->update(['closed_at' => null]);
            if ($unfinished !== null) {
                $edition->update(['active_battle_match_id' => $unfinished->id]);
            }
            $this->activity->record($round, 'battle.manual_round_reopened', $edition, $actor);

            return $round;
        }, 3);
    }

    public function saveMatch(
        FestivalEdition $edition,
        FestivalBattleRound $round,
        User $actor,
        int $entryAId,
        int $entryBId,
        ?FestivalBattleMatch $match = null,
    ): FestivalBattleMatch {
        return DB::transaction(function () use ($edition, $round, $actor, $entryAId, $entryBId, $match): FestivalBattleMatch {
            $edition = $this->lockEdition($edition);
            $round = $this->lockRound($edition, $round);
            if ($round->closed_at !== null) {
                throw ValidationException::withMessages(['round' => __('app.festival_battle_manual_round_closed')]);
            }
            $category = FestivalCategory::query()->whereKey($round->festival_category_id)->where('account_id', $edition->account_id)
                ->where('festival_edition_id', $edition->id)->where('is_active', true)->lockForUpdate()->firstOrFail();
            abort_unless($category->competition_format === FestivalCompetitionFormat::Knockout, 404);
            $entries = FestivalEntry::query()->where('account_id', $edition->account_id)->where('festival_edition_id', $edition->id)
                ->where('festival_category_id', $category->id)->where('status', FestivalEntryStatus::Accepted->value)
                ->where('battle_eliminated', false)
                ->whereKey([$entryAId, $entryBId])->orderBy('id')->lockForUpdate()->get();
            if ($entryAId === $entryBId || $entries->count() !== 2) {
                throw ValidationException::withMessages(['entry_a_id' => __('app.festival_battle_manual_pair_invalid')]);
            }

            if ($match !== null) {
                $match = $this->lockMatch($edition, $match);
                abort_unless($match->festival_battle_round_id === $round->id, 404);
                $this->assertUnfinished($match);
            }
            $active = $edition->active_battle_match_id === null ? null : FestivalBattleMatch::query()
                ->whereKey($edition->active_battle_match_id)->where('account_id', $edition->account_id)
                ->where('festival_edition_id', $edition->id)->lockForUpdate()->first();
            $current = $match ?? $active;
            if ($current && $current->status !== FestivalBattleMatchStatus::Completed
                && $current->festival_battle_round_id === $round->id
                && ($active === null || $active->id === $current->id)
                && $current->entry_a_id === $entryAId && $current->entry_b_id === $entryBId) {
                $edition->update(['active_battle_match_id' => $current->id]);

                return $current;
            }
            $position = $match?->position ?? ($active?->festival_battle_round_id === $round->id ? $active->position : null);
            $edition->update(['active_battle_match_id' => null]);
            foreach (collect([$match, $active])->filter()->unique('id') as $unfinished) {
                if ($unfinished->status !== FestivalBattleMatchStatus::Completed && $unfinished->festival_battle_round_id !== null) {
                    $this->discardMatch($unfinished, $edition, $actor);
                }
            }
            $match = FestivalBattleMatch::query()->create([
                'account_id' => $edition->account_id,
                'festival_edition_id' => $edition->id,
                'festival_category_id' => $category->id,
                'festival_battle_round_id' => $round->id,
                'round' => $round->number,
                'position' => $position ?? (((int) $round->matches()->max('position')) + 1),
                'entry_a_id' => $entryAId,
                'entry_b_id' => $entryBId,
                'status' => FestivalBattleMatchStatus::Ready,
            ]);
            $edition->update(['active_battle_match_id' => $match->id]);
            $this->activity->record($match, 'battle.manual_pair_called', $edition, $actor, ['entry_a_id' => $entryAId, 'entry_b_id' => $entryBId, 'round_id' => $round->id]);

            return $match;
        }, 3);
    }

    public function removeMatch(FestivalEdition $edition, FestivalBattleMatch $match, User $actor): void
    {
        DB::transaction(function () use ($edition, $match): void {
            $edition = $this->lockEdition($edition);
            $match = $this->lockMatch($edition, $match);
            abort_unless($match->festival_battle_round_id !== null, 404);
            if ($edition->active_battle_match_id === $match->id) {
                $edition->update(['active_battle_match_id' => null]);
            }
            FestivalActivityLog::query()
                ->where('account_id', $edition->account_id)
                ->where('festival_edition_id', $edition->id)
                ->where('subject_type', $match->getMorphClass())
                ->where('subject_id', $match->id)
                ->delete();
            $match->delete();
        }, 3);
    }

    private function lockEdition(FestivalEdition $edition): FestivalEdition
    {
        $edition = FestivalEdition::query()->whereKey($edition->id)->where('account_id', $edition->account_id)->lockForUpdate()->firstOrFail();
        if (! $edition->manual_battle_control) {
            throw ValidationException::withMessages(['manual' => __('app.festival_battle_manual_required')]);
        }

        return $edition;
    }

    private function lockRound(FestivalEdition $edition, FestivalBattleRound $round): FestivalBattleRound
    {
        return FestivalBattleRound::query()->whereKey($round->id)->where('account_id', $edition->account_id)
            ->where('festival_edition_id', $edition->id)->lockForUpdate()->firstOrFail();
    }

    private function lockMatch(FestivalEdition $edition, FestivalBattleMatch $match): FestivalBattleMatch
    {
        return FestivalBattleMatch::query()->whereKey($match->id)->where('account_id', $edition->account_id)
            ->where('festival_edition_id', $edition->id)->lockForUpdate()->firstOrFail();
    }

    private function assertUnfinished(FestivalBattleMatch $match): void
    {
        if ($match->status === FestivalBattleMatchStatus::Completed) {
            throw ValidationException::withMessages(['match' => __('app.festival_battle_completed_immutable')]);
        }
    }

    private function discardMatch(FestivalBattleMatch $match, FestivalEdition $edition, User $actor): void
    {
        $this->assertUnfinished($match);
        $this->activity->record($match, 'battle.manual_pair_cancelled', $edition, $actor);
        $match->delete();
    }
}
