<?php

namespace App\Actions\Festivals;

use App\Enums\FestivalBattleMatchStatus;
use App\Enums\FestivalCompetitionFormat;
use App\Models\FestivalBattleJudgeVote;
use App\Models\FestivalBattleMatch;
use App\Models\FestivalCategory;
use App\Models\FestivalEdition;
use App\Models\FestivalEntry;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UpdateFestivalBattleRound
{
    public function __construct(private readonly FestivalActivityRecorder $activity) {}

    /**
     * @param  list<array{match_id: int, entry_a_id: int, entry_b_id: int|null}>  $pairs
     * @return Collection<int, FestivalBattleMatch>
     */
    public function execute(FestivalEdition $edition, FestivalCategory $category, User $actor, int $round, array $pairs): Collection
    {
        return DB::transaction(function () use ($edition, $category, $actor, $round, $pairs): Collection {
            $edition = FestivalEdition::query()->whereKey($edition->id)->where('account_id', $edition->account_id)
                ->lockForUpdate()->firstOrFail();
            $category = FestivalCategory::query()->whereKey($category->id)->where('account_id', $edition->account_id)
                ->where('festival_edition_id', $edition->id)->where('is_active', true)->lockForUpdate()->firstOrFail();
            abort_unless($category->competition_format === FestivalCompetitionFormat::Knockout, 404);
            $matches = FestivalBattleMatch::query()->where('account_id', $edition->account_id)
                ->where('festival_edition_id', $edition->id)->where('festival_category_id', $category->id)
                ->whereNull('festival_battle_round_id')
                ->orderBy('id')->lockForUpdate()->get();
            $votedMatchIds = FestivalBattleJudgeVote::query()->whereIn('festival_battle_match_id', $matches->modelKeys())
                ->lockForUpdate()->pluck('festival_battle_match_id')->unique();
            $currentRound = $matches->where('status', '!=', FestivalBattleMatchStatus::Completed)->min('round');
            $eliminatedIds = FestivalEntry::query()->where('account_id', $edition->account_id)
                ->where('festival_edition_id', $edition->id)->where('festival_category_id', $category->id)
                ->where('battle_eliminated', true)->lockForUpdate()->pluck('id');

            if ($edition->manual_battle_control || $round !== $currentRound) {
                $this->locked();
            }

            $roundMatches = $matches->where('round', $round);
            $futureMatches = $matches->where('round', '>', $round);
            $protected = fn (FestivalBattleMatch $match): bool => $match->id === $edition->active_battle_match_id
                || $eliminatedIds->contains($match->entry_a_id) || $eliminatedIds->contains($match->entry_b_id)
                || $votedMatchIds->contains($match->id)
                || $match->audience_votes_a !== null || $match->audience_votes_b !== null
                || ($match->status === FestivalBattleMatchStatus::Completed && $match->entry_a_id !== null && $match->entry_b_id !== null);
            if ($futureMatches->contains($protected)) {
                $this->locked();
            }

            $editable = $roundMatches->reject($protected);
            $submittedMatchIds = collect($pairs)->map(fn (array $pair): int => (int) ($pair['match_id'] ?? 0))->sort()->values();
            if ($editable->isEmpty() || $submittedMatchIds->all() !== $editable->pluck('id')->sort()->values()->all()) {
                $this->invalid();
            }

            $existingEntries = $editable->flatMap(fn (FestivalBattleMatch $match): array => [$match->entry_a_id, $match->entry_b_id])->filter()->values();
            $selectedEntries = collect($pairs)->flatMap(fn (array $pair): array => [
                (int) ($pair['entry_a_id'] ?? 0),
                isset($pair['entry_b_id']) ? (int) $pair['entry_b_id'] : null,
            ])->filter(fn (?int $id): bool => $id !== null)->values();
            $protectedEntries = $roundMatches->filter($protected)
                ->flatMap(fn (FestivalBattleMatch $match): array => [$match->entry_a_id, $match->entry_b_id])->filter();
            if ($selectedEntries->unique()->count() !== $selectedEntries->count()
                || $selectedEntries->intersect($protectedEntries)->isNotEmpty()
                || $selectedEntries->sort()->values()->all() !== $existingEntries->sort()->values()->all()
                || FestivalEntry::query()->where('account_id', $edition->account_id)->where('festival_edition_id', $edition->id)
                    ->where('festival_category_id', $category->id)->whereKey($selectedEntries->all())->count() !== $selectedEntries->count()) {
                $this->invalid();
            }

            foreach ($futureMatches as $future) {
                $future->forceFill($this->emptyResult() + [
                    'entry_a_id' => null,
                    'entry_b_id' => null,
                    'status' => FestivalBattleMatchStatus::Pending,
                ])->save();
            }

            foreach ($pairs as $pair) {
                $match = $editable->firstWhere('id', (int) $pair['match_id']);
                $entryAId = (int) $pair['entry_a_id'];
                $entryBId = isset($pair['entry_b_id']) ? (int) $pair['entry_b_id'] : null;
                $match->forceFill($this->emptyResult());
                $match->forceFill([
                    'entry_a_id' => $entryAId,
                    'entry_b_id' => $entryBId,
                    'status' => $entryBId === null ? FestivalBattleMatchStatus::Completed : FestivalBattleMatchStatus::Ready,
                    'winner_entry_id' => $entryBId === null ? $entryAId : null,
                    'combined_percentage_a' => $entryBId === null ? 100 : null,
                    'combined_percentage_b' => $entryBId === null ? 0 : null,
                    'finalized_at' => $entryBId === null ? now() : null,
                ])->save();
            }

            if ($round > 1) {
                $this->rewirePreviousRound($matches->where('round', $round - 1), $roundMatches);
            }

            foreach ($roundMatches->where('status', FestivalBattleMatchStatus::Completed) as $completed) {
                if ($completed->next_match_id === null) {
                    continue;
                }
                $next = $futureMatches->firstWhere('id', $completed->next_match_id);
                if (! $next || $next->round !== $round + 1 || ! in_array($completed->next_position, ['a', 'b'], true)) {
                    $this->invalid();
                }
                $column = 'entry_'.$completed->next_position.'_id';
                if ($next->getAttribute($column) !== null) {
                    $this->invalid();
                }
                $next->setAttribute($column, $completed->winner_entry_id);
                $next->status = $next->entry_a_id !== null && $next->entry_b_id !== null
                    ? FestivalBattleMatchStatus::Ready : FestivalBattleMatchStatus::Pending;
                $next->save();
            }

            $this->activity->record($category, 'battle.round_updated', $edition, $actor, ['round' => $round, 'pairs' => $pairs]);

            return $matches->sortBy(fn (FestivalBattleMatch $match): array => [$match->round, $match->position])->values();
        }, 3);
    }

    /**
     * @param  Collection<int, FestivalBattleMatch>  $previousMatches
     * @param  Collection<int, FestivalBattleMatch>  $roundMatches
     */
    private function rewirePreviousRound(Collection $previousMatches, Collection $roundMatches): void
    {
        $destinations = [];
        foreach ($roundMatches as $match) {
            foreach (['a', 'b'] as $side) {
                $entryId = $match->getAttribute('entry_'.$side.'_id');
                if ($entryId !== null) {
                    if (isset($destinations[$entryId])) {
                        $this->invalid();
                    }
                    $destinations[$entryId] = ['next_match_id' => $match->id, 'next_position' => $side];
                }
            }
        }
        $winnerIds = $previousMatches->pluck('winner_entry_id')->sort()->values()->all();
        $entryIds = array_keys($destinations);
        sort($entryIds);
        if ($winnerIds !== $entryIds || $previousMatches->contains(fn (FestivalBattleMatch $match): bool => $match->status !== FestivalBattleMatchStatus::Completed)) {
            $this->invalid();
        }
        foreach ($previousMatches as $previous) {
            $previous->forceFill($destinations[$previous->winner_entry_id])->save();
        }
    }

    /** @return array<string, null> */
    private function emptyResult(): array
    {
        return array_fill_keys([
            'winner_entry_id', 'audience_votes_a', 'audience_votes_b', 'judge_votes_a', 'judge_votes_b',
            'jury_percentage_a', 'jury_percentage_b', 'audience_percentage_a', 'audience_percentage_b',
            'combined_percentage_a', 'combined_percentage_b', 'decided_by', 'decided_by_account_api_token_id',
            'tie_break_reason', 'finalized_at',
        ], null);
    }

    private function locked(): never
    {
        throw ValidationException::withMessages(['pairs' => __('app.festival_battle_round_edit_locked')]);
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['pairs' => __('app.festival_battle_manual_invalid')]);
    }
}
