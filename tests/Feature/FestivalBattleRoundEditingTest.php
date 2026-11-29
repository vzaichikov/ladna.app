<?php

namespace Tests\Feature;

use App\Actions\Festivals\GenerateFestivalBattleBracket;
use App\Actions\Festivals\UpdateFestivalBattleRound;
use App\Enums\FestivalBattleMatchStatus;
use App\Models\Account;
use App\Models\FestivalBattleJudgeVote;
use App\Models\FestivalBattleMatch;
use App\Models\FestivalCategory;
use App\Models\FestivalEdition;
use App\Models\FestivalEntry;
use App\Models\FestivalJudgeAssignment;
use App\Models\FestivalSeries;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class FestivalBattleRoundEditingTest extends TestCase
{
    use DatabaseTransactions;

    public function test_remaining_pairs_can_change_after_a_completed_contest_without_changing_its_result(): void
    {
        [$edition, $category, $actor, $matches] = $this->bracket(8);
        $firstRound = $matches->where('round', 1)->values();
        $completed = $firstRound[0];
        $this->complete($completed);
        $before = $completed->refresh()->getAttributes();
        $pairs = $this->pairs($firstRound->slice(1));
        [$pairs[0]['entry_b_id'], $pairs[1]['entry_a_id']] = [$pairs[1]['entry_a_id'], $pairs[0]['entry_b_id']];

        app(UpdateFestivalBattleRound::class)->execute($edition, $category, $actor, 1, $pairs);

        $this->assertSame($before, $completed->refresh()->getAttributes());
        foreach ($pairs as $pair) {
            $match = FestivalBattleMatch::query()->findOrFail($pair['match_id']);
            $this->assertSame($pair['entry_a_id'], $match->entry_a_id);
            $this->assertSame($pair['entry_b_id'], $match->entry_b_id);
        }
        $next = FestivalBattleMatch::query()->findOrFail($completed->next_match_id);
        $this->assertSame($completed->winner_entry_id, $next->getAttribute('entry_'.$completed->next_position.'_id'));
    }

    public function test_active_and_voted_matches_are_excluded_while_other_pairs_remain_editable(): void
    {
        [$edition, $category, $actor, $matches] = $this->bracket(8);
        $firstRound = $matches->where('round', 1)->values();
        $active = $firstRound[0];
        $voted = $firstRound[1];
        $edition->update(['active_battle_match_id' => $active->id]);
        $vote = $this->vote($voted);
        $protectedBefore = [$active->getAttributes(), $voted->getAttributes()];
        $this->rejectsWithoutChanges($edition, $category, $actor, 1, $this->pairs($firstRound));
        $pairs = $this->pairs($firstRound->slice(2));
        [$pairs[0]['entry_a_id'], $pairs[1]['entry_a_id']] = [$pairs[1]['entry_a_id'], $pairs[0]['entry_a_id']];

        app(UpdateFestivalBattleRound::class)->execute($edition, $category, $actor, 1, $pairs);

        $this->assertSame($protectedBefore, [$active->refresh()->getAttributes(), $voted->refresh()->getAttributes()]);
        $this->assertModelExists($vote);
        $this->assertSame($active->id, $edition->refresh()->active_battle_match_id);
    }

    public function test_zero_audience_score_also_protects_a_match(): void
    {
        [$edition, $category, $actor, $matches] = $this->bracket(4);
        $firstRound = $matches->where('round', 1)->values();
        $firstRound[0]->update(['audience_votes_b' => 0]);
        $this->rejectsWithoutChanges($edition, $category, $actor, 1, $this->pairs($firstRound));
    }

    public function test_invalid_match_ids_duplicates_and_outside_entries_roll_back_the_whole_edit(): void
    {
        [$edition, $category, $actor, $matches] = $this->bracket(4);
        $pairs = $this->pairs($matches->where('round', 1));
        [$otherEdition, $otherCategory, $otherActor, $otherMatches] = $this->bracket(4);
        $invalid = $pairs;
        $invalid[0]['match_id'] = $otherMatches->first()->id;
        $this->rejectsWithoutChanges($edition, $category, $actor, 1, $invalid);
        $invalid = $pairs;
        $invalid[0]['entry_a_id'] = $otherMatches->first()->entry_a_id;
        $this->rejectsWithoutChanges($edition, $category, $actor, 1, $invalid);
        $invalid = $pairs;
        $invalid[0]['entry_a_id'] = $invalid[1]['entry_a_id'];
        $this->rejectsWithoutChanges($edition, $category, $actor, 1, $invalid);
        $invalid = $pairs;
        $invalid[0]['entry_a_id'] = null;
        $this->rejectsWithoutChanges($edition, $category, $actor, 1, $invalid);
        $this->rejectsWithoutChanges($edition, $category, $actor, 1, array_slice($pairs, 0, 1));
    }

    public function test_automatic_mode_and_current_round_are_required_and_started_future_matches_block_changes(): void
    {
        [$edition, $category, $actor, $matches] = $this->bracket(4);
        $pairs = $this->pairs($matches->where('round', 1));
        $edition->update(['manual_battle_control' => true]);
        $this->rejectsWithoutChanges($edition, $category, $actor, 1, $pairs);
        $edition->update(['manual_battle_control' => false]);
        $this->rejectsWithoutChanges($edition, $category, $actor, 2, $this->pairs($matches->where('round', 2)));
        $future = $matches->firstWhere('round', 2);
        $future->update(['audience_votes_a' => 0]);
        $this->rejectsWithoutChanges($edition, $category, $actor, 1, $pairs);
    }

    public function test_rearranging_byes_replaces_their_propagated_winners_in_unplayed_future_matches(): void
    {
        [$edition, $category, $actor, $matches] = $this->bracket(5);
        $firstRound = $matches->where('round', 1)->values();
        $pairs = $this->pairs($firstRound);
        [$pairs[0]['entry_a_id'], $pairs[1]['entry_a_id']] = [$pairs[1]['entry_a_id'], $pairs[0]['entry_a_id']];

        app(UpdateFestivalBattleRound::class)->execute($edition, $category, $actor, 1, $pairs);

        foreach ($pairs as $pair) {
            $match = FestivalBattleMatch::query()->findOrFail($pair['match_id']);
            $next = FestivalBattleMatch::query()->findOrFail($match->next_match_id);
            if ($pair['entry_b_id'] === null) {
                $this->assertSame(FestivalBattleMatchStatus::Completed, $match->status);
                $this->assertSame($pair['entry_a_id'], $match->winner_entry_id);
                $this->assertSame($pair['entry_a_id'], $next->getAttribute('entry_'.$match->next_position.'_id'));
            } else {
                $this->assertSame(FestivalBattleMatchStatus::Ready, $match->status);
                $this->assertNull($next->getAttribute('entry_'.$match->next_position.'_id'));
            }
        }
    }

    public function test_next_round_pair_changes_rewire_sources_but_preserve_every_past_result(): void
    {
        [$edition, $category, $actor, $matches] = $this->bracket(8);
        $past = $matches->where('round', 1);
        foreach ($past as $match) {
            $this->complete($match);
        }
        $pastResults = $past->mapWithKeys(fn (FestivalBattleMatch $match): array => [$match->id => $this->resultAttributes($match)]);
        $round = FestivalBattleMatch::query()->where('festival_category_id', $category->id)->where('round', 2)->orderBy('position')->get();
        $pairs = $this->pairs($round);
        [$pairs[0]['entry_b_id'], $pairs[1]['entry_a_id']] = [$pairs[1]['entry_a_id'], $pairs[0]['entry_b_id']];

        app(UpdateFestivalBattleRound::class)->execute($edition, $category, $actor, 2, $pairs);

        foreach ($past as $match) {
            $this->assertSame($pastResults[$match->id], $this->resultAttributes($match->refresh()));
            $destination = FestivalBattleMatch::query()->findOrFail($match->next_match_id);
            $this->assertSame($match->winner_entry_id, $destination->getAttribute('entry_'.$match->next_position.'_id'));
        }
        $this->rejectsWithoutChanges($edition, $category, $actor, 1, $this->pairs($past));
    }

    /** @return array{FestivalEdition, FestivalCategory, User, Collection<int, FestivalBattleMatch>} */
    private function bracket(int $entryCount): array
    {
        $account = Account::factory()->create(['enable_festivals' => true]);
        $actor = User::factory()->create();
        $series = FestivalSeries::factory()->for($account)->create();
        $edition = FestivalEdition::factory()->published()->for($series)->create(['account_id' => $account->id, 'manual_battle_control' => false]);
        $category = FestivalCategory::factory()->for($edition)->create(['account_id' => $account->id, 'competition_format' => 'knockout']);
        $entries = collect(range(1, $entryCount))->map(function () use ($category, $account, $edition): FestivalEntry {
            $entry = FestivalEntry::factory()->create([
                'account_id' => $account->id, 'festival_edition_id' => $edition->id,
                'festival_category_id' => $category->id, 'status' => 'accepted',
            ]);
            $entry->charges()->create([
                'account_id' => $account->id, 'code' => 'FC-'.Str::upper(Str::random(12)),
                'kind' => 'participation', 'name' => 'Battle participation', 'status' => 'paid',
                'amount_cents' => 180000, 'currency' => 'UAH', 'paid_at' => now(),
            ]);

            return $entry;
        });
        $size = 2;
        while ($size < $entryCount) {
            $size *= 2;
        }
        $half = intdiv($size, 2);
        $pairs = collect(range(0, $half - 1))->map(fn (int $index): array => [
            'entry_a_id' => $entries[$index]->id, 'entry_b_id' => $entries->get($half + $index)?->id,
        ])->all();
        $matches = app(GenerateFestivalBattleBracket::class)->execute($edition, $category, $actor, false, $pairs);

        return [$edition, $category, $actor, $matches];
    }

    /** @param Collection<int, FestivalBattleMatch> $matches
     * @return list<array{match_id: int, entry_a_id: int, entry_b_id: int|null}>
     */
    private function pairs(Collection $matches): array
    {
        return $matches->values()->map(fn (FestivalBattleMatch $match): array => [
            'match_id' => $match->id, 'entry_a_id' => $match->entry_a_id, 'entry_b_id' => $match->entry_b_id,
        ])->all();
    }

    private function complete(FestivalBattleMatch $match): void
    {
        $match->update([
            'status' => FestivalBattleMatchStatus::Completed, 'winner_entry_id' => $match->entry_a_id,
            'audience_votes_a' => 10, 'audience_votes_b' => 5, 'judge_votes_a' => 3, 'judge_votes_b' => 1,
            'finalized_at' => now(),
        ]);
        if ($match->next_match_id !== null) {
            $next = FestivalBattleMatch::query()->findOrFail($match->next_match_id);
            $next->setAttribute('entry_'.$match->next_position.'_id', $match->winner_entry_id);
            if ($next->entry_a_id !== null && $next->entry_b_id !== null) {
                $next->status = FestivalBattleMatchStatus::Ready;
            }
            $next->save();
        }
    }

    private function vote(FestivalBattleMatch $match): FestivalBattleJudgeVote
    {
        $assignment = FestivalJudgeAssignment::factory()->for($match->loadMissing('edition')->edition)->create(['account_id' => $match->account_id]);

        return FestivalBattleJudgeVote::factory()->for($match, 'match')->for($assignment, 'assignment')->create([
            'account_id' => $match->account_id, 'festival_edition_id' => $match->festival_edition_id,
            'festival_category_id' => $match->festival_category_id, 'selected_entry_id' => $match->entry_a_id,
        ]);
    }

    /** @param list<array{match_id: int, entry_a_id: int|null, entry_b_id: int|null}> $pairs */
    private function rejectsWithoutChanges(FestivalEdition $edition, FestivalCategory $category, User $actor, int $round, array $pairs): void
    {
        $before = FestivalBattleMatch::query()->where('festival_category_id', $category->id)->orderBy('id')->get()->map->getAttributes()->all();
        try {
            app(UpdateFestivalBattleRound::class)->execute($edition, $category, $actor, $round, $pairs);
            $this->fail('An invalid round edit was accepted.');
        } catch (ValidationException) {
            $this->assertSame($before, FestivalBattleMatch::query()->where('festival_category_id', $category->id)->orderBy('id')->get()->map->getAttributes()->all());
        }
    }

    /** @return array<string, mixed> */
    private function resultAttributes(FestivalBattleMatch $match): array
    {
        return collect($match->getAttributes())->except(['next_match_id', 'next_position', 'updated_at'])->all();
    }
}
