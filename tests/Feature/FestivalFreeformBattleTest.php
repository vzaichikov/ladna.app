<?php

namespace Tests\Feature;

use App\Actions\Festivals\ControlFestivalBattles;
use App\Actions\Festivals\FinalizeFestivalBattleMatch;
use App\Actions\Festivals\GenerateFestivalBattleBracket;
use App\Actions\Festivals\ManageManualFestivalBattles;
use App\Models\Account;
use App\Models\FestivalActivityLog;
use App\Models\FestivalBattleJudgeVote;
use App\Models\FestivalBattleMatch;
use App\Models\FestivalCategory;
use App\Models\FestivalEdition;
use App\Models\FestivalEntry;
use App\Models\FestivalJudgeAssignment;
use App\Models\FestivalSeries;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class FestivalFreeformBattleTest extends TestCase
{
    use DatabaseTransactions;

    public function test_five_people_create_only_called_pairs_and_can_repeat_until_organizer_closes_round(): void
    {
        [$edition, $category, $owner] = $this->festival();
        $entries = $this->entries($category, 5);
        $flow = app(ManageManualFestivalBattles::class);
        $round = $flow->startRound($edition, $category, $owner);
        $this->assertSame(1, $round->number);
        $this->assertFalse($round->is_final);
        $this->assertSame(0, $round->matches()->count());
        $first = $flow->saveMatch($edition, $round, $owner, $entries[0]->id, $entries[1]->id);
        $this->assertSame(1, $round->matches()->count());
        $this->assertSame(1, $first->position);
        $this->assertNull($first->next_match_id);
        $this->assertSame($first->id, $edition->refresh()->active_battle_match_id);
        $this->complete($first, $owner);
        $this->assertNull($edition->refresh()->active_battle_match_id);
        $completed = $first->refresh()->getAttributes();
        $second = $flow->saveMatch($edition, $round, $owner, $entries[1]->id, $entries[2]->id);
        $this->assertSame(2, $second->position);
        $this->complete($second, $owner);
        $flow->closeRound($edition, $round, $owner);
        $final = $flow->startRound($edition, $category, $owner, true);
        $last = $flow->saveMatch($edition, $final, $owner, $entries[3]->id, $entries[4]->id);
        $this->assertSame(2, $final->number);
        $this->assertTrue($final->is_final);
        $this->assertSame(1, $last->position);
        $this->assertSame(3, FestivalBattleMatch::where('festival_edition_id', $edition->id)->count());
        $this->assertSame($completed, $first->refresh()->getAttributes());
    }

    public function test_changing_active_participants_discards_only_unfinished_votes_and_assigns_a_new_match_id(): void
    {
        [$edition, $category, $owner] = $this->festival();
        $entries = $this->entries($category, 3);
        $flow = app(ManageManualFestivalBattles::class);
        $round = $flow->startRound($edition, $category, $owner);
        $first = $flow->saveMatch($edition, $round, $owner, $entries[0]->id, $entries[1]->id);
        $this->vote($first);
        $first->update(['audience_votes_a' => 20, 'audience_votes_b' => 80]);
        $replacement = $flow->saveMatch($edition, $round, $owner, $entries[0]->id, $entries[2]->id, $first);
        $this->assertNotSame($first->id, $replacement->id);
        $this->assertSame(1, $replacement->position);
        $this->assertModelMissing($first);
        $this->assertSame(0, FestivalBattleJudgeVote::where('festival_battle_match_id', $first->id)->count());
        $this->assertNull($replacement->audience_votes_a);
        $this->assertSame($replacement->id, $edition->refresh()->active_battle_match_id);
        $this->expectException(ModelNotFoundException::class);
        $flow->saveMatch($edition, $round, $owner, $entries[1]->id, $entries[2]->id, $first);
    }

    public function test_saving_the_same_active_pair_preserves_its_votes_and_identity(): void
    {
        [$edition, $category, $owner] = $this->festival();
        $entries = $this->entries($category, 2);
        $flow = app(ManageManualFestivalBattles::class);
        $round = $flow->startRound($edition, $category, $owner);
        $first = $flow->saveMatch($edition, $round, $owner, $entries[0]->id, $entries[1]->id);
        $this->vote($first);
        $second = $flow->saveMatch($edition, $round, $owner, $entries[0]->id, $entries[1]->id);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, $second->votes()->count());
    }

    public function test_completed_matches_cannot_be_reassigned(): void
    {
        [$edition, $category, $owner] = $this->festival();
        $entries = $this->entries($category, 3);
        $flow = app(ManageManualFestivalBattles::class);
        $round = $flow->startRound($edition, $category, $owner);
        $match = $flow->saveMatch($edition, $round, $owner, $entries[0]->id, $entries[1]->id);
        $this->complete($match, $owner);
        $before = $match->refresh()->getAttributes();
        try {
            $flow->saveMatch($edition, $round, $owner, $entries[0]->id, $entries[2]->id, $match);
            $this->fail('Completed match was changed.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('match', $exception->errors());
        }
        $this->assertSame($before, $match->refresh()->getAttributes());
    }

    public function test_deleting_completed_pair_removes_its_votes_result_and_history_even_in_closed_round(): void
    {
        [$edition, $category, $owner] = $this->festival();
        $entries = $this->entries($category, 3);
        $flow = app(ManageManualFestivalBattles::class);
        $round = $flow->startRound($edition, $category, $owner);
        $match = $flow->saveMatch($edition, $round, $owner, $entries[0]->id, $entries[1]->id);
        $this->complete($match, $owner);
        $flow->closeRound($edition, $round, $owner);
        $nextRound = $flow->startRound($edition, $category, $owner);
        $other = $flow->saveMatch($edition, $nextRound, $owner, $entries[1]->id, $entries[2]->id);
        $this->assertGreaterThan(0, $match->votes()->count());
        $this->assertGreaterThan(0, FestivalActivityLog::where('subject_type', $match->getMorphClass())->where('subject_id', $match->id)->count());

        $flow->removeMatch($edition, $match, $owner);

        $this->assertModelMissing($match);
        $this->assertSame(0, FestivalBattleJudgeVote::where('festival_battle_match_id', $match->id)->count());
        $this->assertSame(0, FestivalActivityLog::where('subject_type', $match->getMorphClass())->where('subject_id', $match->id)->count());
        $this->assertSame($other->id, $edition->refresh()->active_battle_match_id);
        $this->assertModelExists($other);
        $this->assertModelExists($round);
        foreach ($entries as $entry) {
            $this->assertModelExists($entry);
        }
        $this->assertTrue(FestivalActivityLog::where('subject_type', $other->getMorphClass())->where('subject_id', $other->id)->exists());
    }

    public function test_deleting_active_pair_clears_active_pointer_and_does_not_write_deletion_history(): void
    {
        [$edition, $category, $owner] = $this->festival();
        $entries = $this->entries($category, 2);
        $flow = app(ManageManualFestivalBattles::class);
        $round = $flow->startRound($edition, $category, $owner);
        $match = $flow->saveMatch($edition, $round, $owner, $entries[0]->id, $entries[1]->id);
        $this->vote($match);
        $flow->removeMatch($edition, $match, $owner);
        $this->assertModelMissing($match);
        $this->assertNull($edition->refresh()->active_battle_match_id);
        $this->assertSame(0, FestivalBattleJudgeVote::where('festival_battle_match_id', $match->id)->count());
        $this->assertFalse(FestivalActivityLog::where('subject_type', $match->getMorphClass())->where('subject_id', $match->id)->exists());
    }

    public function test_closing_and_reopening_a_round_preserves_unfinished_votes_and_completed_history(): void
    {
        [$edition, $category, $owner] = $this->festival();
        $entries = $this->entries($category, 3);
        $flow = app(ManageManualFestivalBattles::class);
        $round = $flow->startRound($edition, $category, $owner);
        $completed = $flow->saveMatch($edition, $round, $owner, $entries[0]->id, $entries[1]->id);
        $this->complete($completed, $owner);
        $active = $flow->saveMatch($edition, $round, $owner, $entries[1]->id, $entries[2]->id);
        $this->vote($active);
        $active->update(['audience_votes_a' => 30, 'audience_votes_b' => 70]);
        $before = $active->refresh()->getAttributes();
        $completedBefore = $completed->refresh()->getAttributes();
        $flow->closeRound($edition, $round, $owner);
        $this->assertNotNull($round->refresh()->closed_at);
        $this->assertNull($edition->refresh()->active_battle_match_id);
        $this->assertModelExists($completed);
        $this->assertSame($before, $active->refresh()->getAttributes());
        $this->assertSame(1, $active->votes()->count());
        $this->assertSame(2, $round->matches()->count());
        $this->assertFalse($active->isOpenForScoring($edition));
        $flow->reopenRound($edition, $round, $owner);
        $this->assertNull($round->refresh()->closed_at);
        $this->assertSame($active->id, $edition->refresh()->active_battle_match_id);
        $this->assertSame($before, $active->refresh()->getAttributes());
        $this->assertSame($completedBefore, $completed->refresh()->getAttributes());
        $this->assertTrue($active->isOpenForScoring($edition));
        $this->assertSame(1, $active->votes()->count());
        $flow->closeRound($edition, $round, $owner);
        $this->expectException(ValidationException::class);
        $flow->saveMatch($edition, $round, $owner, $entries[0]->id, $entries[2]->id);
    }

    public function test_reopening_does_not_replace_another_open_round_or_active_pair(): void
    {
        [$edition, $category, $owner] = $this->festival();
        $entries = $this->entries($category, 2);
        $flow = app(ManageManualFestivalBattles::class);
        $round = $flow->startRound($edition, $category, $owner);
        $original = $flow->saveMatch($edition, $round, $owner, $entries[0]->id, $entries[1]->id);
        $flow->closeRound($edition, $round, $owner);
        $nextRound = $flow->startRound($edition, $category, $owner);
        try {
            $flow->reopenRound($edition, $round, $owner);
            $this->fail('Reopened alongside another open round in the category.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('round', $exception->errors());
        }
        $flow->closeRound($edition, $nextRound, $owner);
        $otherCategory = FestivalCategory::factory()->for($edition)->create([
            'account_id' => $edition->account_id, 'competition_format' => 'knockout',
        ]);
        $otherEntries = $this->entries($otherCategory, 2);
        $otherRound = $flow->startRound($edition, $otherCategory, $owner);
        $active = $flow->saveMatch($edition, $otherRound, $owner, $otherEntries[0]->id, $otherEntries[1]->id);
        try {
            $flow->reopenRound($edition, $round, $owner);
            $this->fail('Reopening replaced another active pair.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('round', $exception->errors());
        }
        $this->assertNotNull($round->refresh()->closed_at);
        $this->assertSame($active->id, $edition->refresh()->active_battle_match_id);
        $this->assertModelExists($original);
        $this->assertModelExists($active);
    }

    public function test_closed_round_can_be_restored_after_switching_battle_modes(): void
    {
        [$edition, $category, $owner] = $this->festival();
        $entries = $this->entries($category, 2);
        $flow = app(ManageManualFestivalBattles::class);
        $round = $flow->startRound($edition, $category, $owner);
        $match = $flow->saveMatch($edition, $round, $owner, $entries[0]->id, $entries[1]->id);
        $this->vote($match);
        $flow->closeRound($edition, $round, $owner);
        app(ControlFestivalBattles::class)->execute($edition, $owner, false);
        app(ControlFestivalBattles::class)->execute($edition, $owner, true);
        $this->assertModelExists($match);
        $this->assertSame(1, $match->votes()->count());
        $flow->reopenRound($edition, $round, $owner);
        $this->assertSame($match->id, $edition->refresh()->active_battle_match_id);
    }

    public function test_reopening_an_empty_round_is_idempotent_and_does_not_change_another_category_active_pair(): void
    {
        [$edition, $category, $owner] = $this->festival();
        $flow = app(ManageManualFestivalBattles::class);
        $round = $flow->startRound($edition, $category, $owner, true);
        $flow->closeRound($edition, $round, $owner);
        $otherCategory = FestivalCategory::factory()->for($edition)->create([
            'account_id' => $edition->account_id, 'competition_format' => 'knockout',
        ]);
        $entries = $this->entries($otherCategory, 2);
        $otherRound = $flow->startRound($edition, $otherCategory, $owner);
        $active = $flow->saveMatch($edition, $otherRound, $owner, $entries[0]->id, $entries[1]->id);
        $flow->reopenRound($edition, $round, $owner);
        $flow->reopenRound($edition, $round, $owner);
        $this->assertNull($round->refresh()->closed_at);
        $this->assertTrue($round->is_final);
        $this->assertSame($active->id, $edition->refresh()->active_battle_match_id);
        $this->assertSame(0, $round->matches()->count());
        $this->assertSame(1, FestivalActivityLog::where('festival_edition_id', $edition->id)->where('action', 'battle.manual_round_reopened')->count());
    }

    public function test_empty_rounds_can_close_and_final_designation_can_change_without_touching_matches(): void
    {
        [$edition, $category, $owner] = $this->festival();
        $flow = app(ManageManualFestivalBattles::class);
        $round = $flow->startRound($edition, $category, $owner, true);
        $flow->closeRound($edition, $round, $owner);
        $flow->updateRound($edition, $round, $owner, false);
        $this->assertFalse($round->refresh()->is_final);
        $this->assertNotNull($round->closed_at);
        $this->assertSame(0, $round->matches()->count());
        $this->assertSame(2, $flow->startRound($edition, $category, $owner)->number);
    }

    public function test_starting_another_round_requires_closing_the_current_round(): void
    {
        [$edition, $category, $owner] = $this->festival();
        $flow = app(ManageManualFestivalBattles::class);
        $flow->startRound($edition, $category, $owner);
        $this->expectException(ValidationException::class);
        $flow->startRound($edition, $category, $owner);
    }

    public function test_switching_modes_and_auto_regeneration_preserve_completed_manual_matches(): void
    {
        [$edition, $category, $owner] = $this->festival();
        $entries = $this->entries($category, 5);
        foreach ($entries as $entry) {
            $entry->charges()->create(['account_id' => $edition->account_id, 'code' => 'B-'.$entry->id, 'kind' => 'participation', 'name' => 'Battle', 'status' => 'paid', 'amount_cents' => 100, 'currency' => 'UAH', 'paid_at' => now()]);
        }
        $flow = app(ManageManualFestivalBattles::class);
        $round = $flow->startRound($edition, $category, $owner);
        $completed = $flow->saveMatch($edition, $round, $owner, $entries[0]->id, $entries[1]->id);
        $this->complete($completed, $owner);
        $before = $completed->refresh()->getAttributes();
        $active = $flow->saveMatch($edition, $round, $owner, $entries[2]->id, $entries[3]->id);
        app(ControlFestivalBattles::class)->execute($edition, $owner, false);
        $this->assertModelMissing($active);
        $this->assertNull($edition->refresh()->active_battle_match_id);
        $auto = app(GenerateFestivalBattleBracket::class)->execute($edition, $category, $owner);
        $this->assertSame(7, $auto->count());
        $this->assertTrue($auto->every(fn (FestivalBattleMatch $match): bool => $match->festival_battle_round_id === null));
        $this->assertSame(1, $auto->first()->round);
        $this->assertSame(1, $auto->first()->position);
        app(GenerateFestivalBattleBracket::class)->execute($edition, $category, $owner, true);
        $this->assertSame($before, $completed->refresh()->getAttributes());
        app(ControlFestivalBattles::class)->execute($edition, $owner, true);
        $this->assertSame($before, $completed->refresh()->getAttributes());
    }

    public function test_switching_to_current_mode_does_not_cancel_active_pair(): void
    {
        [$edition, $category, $owner] = $this->festival();
        $entries = $this->entries($category, 2);
        $flow = app(ManageManualFestivalBattles::class);
        $round = $flow->startRound($edition, $category, $owner);
        $match = $flow->saveMatch($edition, $round, $owner, $entries[0]->id, $entries[1]->id);
        app(ControlFestivalBattles::class)->execute($edition, $owner, true);
        $this->assertSame($match->id, $edition->refresh()->active_battle_match_id);
        $this->assertModelExists($match);
    }

    public function test_calling_a_different_category_replaces_previous_unfinished_active_pair(): void
    {
        [$edition, $category, $owner] = $this->festival();
        $other = FestivalCategory::factory()->for($edition)->create(['account_id' => $edition->account_id, 'competition_format' => 'knockout']);
        $entries = $this->entries($category, 2);
        $otherEntries = $this->entries($other, 2);
        $flow = app(ManageManualFestivalBattles::class);
        $round = $flow->startRound($edition, $category, $owner);
        $otherRound = $flow->startRound($edition, $other, $owner);
        $first = $flow->saveMatch($edition, $round, $owner, $entries[0]->id, $entries[1]->id);
        $second = $flow->saveMatch($edition, $otherRound, $owner, $otherEntries[0]->id, $otherEntries[1]->id);
        $this->assertModelMissing($first);
        $this->assertSame($second->id, $edition->refresh()->active_battle_match_id);
    }

    public function test_invalid_pair_does_not_discard_active_match(): void
    {
        [$edition, $category, $owner] = $this->festival();
        $entries = $this->entries($category, 2);
        $flow = app(ManageManualFestivalBattles::class);
        $round = $flow->startRound($edition, $category, $owner);
        $match = $flow->saveMatch($edition, $round, $owner, $entries[0]->id, $entries[1]->id);
        try {
            $flow->saveMatch($edition, $round, $owner, $entries[0]->id, $entries[0]->id, $match);
            $this->fail('Same person selected twice.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('entry_a_id', $exception->errors());
        }
        $this->assertModelExists($match);
        $this->assertSame($match->id, $edition->refresh()->active_battle_match_id);
    }

    public function test_foreign_category_round_entry_and_match_cannot_be_used(): void
    {
        [$edition, $category, $owner] = $this->festival();
        [$otherEdition, $otherCategory, $otherOwner] = $this->festival();
        $entries = $this->entries($category, 2);
        $foreignEntries = $this->entries($otherCategory, 2);
        $flow = app(ManageManualFestivalBattles::class);
        $round = $flow->startRound($edition, $category, $owner);
        $foreignRound = $flow->startRound($otherEdition, $otherCategory, $otherOwner);
        $foreignMatch = $flow->saveMatch($otherEdition, $foreignRound, $otherOwner, $foreignEntries[0]->id, $foreignEntries[1]->id);
        foreach ([
            fn () => $flow->startRound($edition, $otherCategory, $owner),
            fn () => $flow->closeRound($edition, $foreignRound, $owner),
            fn () => $flow->reopenRound($edition, $foreignRound, $owner),
            fn () => $flow->removeMatch($edition, $foreignMatch, $owner),
            fn () => $flow->saveMatch($edition, $foreignRound, $owner, $entries[0]->id, $entries[1]->id),
            fn () => $flow->saveMatch($edition, $round, $owner, $entries[0]->id, $foreignEntries[0]->id),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('Foreign Festival data accepted.');
            } catch (ModelNotFoundException|ValidationException $exception) {
                $this->assertTrue(true);
            }
        }
        $this->assertModelExists($foreignMatch);
        $this->assertSame(0, $round->matches()->count());
    }

    public function test_automatic_mode_rejects_manual_actions_and_manual_mode_rejects_automatic_generation(): void
    {
        [$edition, $category, $owner] = $this->festival();
        try {
            app(GenerateFestivalBattleBracket::class)->execute($edition, $category, $owner);
            $this->fail('Automatic bracket was generated in manual mode.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('manual', $exception->errors());
        }
        app(ControlFestivalBattles::class)->execute($edition, $owner, false);
        $this->expectException(ValidationException::class);
        app(ManageManualFestivalBattles::class)->startRound($edition, $category, $owner);
    }

    /** @return array{FestivalEdition, FestivalCategory, User} */
    private function festival(): array
    {
        $account = Account::factory()->create(['enable_festivals' => true]);
        $owner = User::factory()->create();
        $account->addOwner($owner);
        $series = FestivalSeries::factory()->for($account)->create();
        $edition = FestivalEdition::factory()->published()->for($series)->create(['account_id' => $account->id, 'manual_battle_control' => true]);
        $category = FestivalCategory::factory()->for($edition)->create(['account_id' => $account->id, 'competition_format' => 'knockout', 'minimum_entries_to_run' => 2]);

        return [$edition, $category, $owner];
    }

    /** @return Collection<int, FestivalEntry> */
    private function entries(FestivalCategory $category, int $count): Collection
    {
        return FestivalEntry::factory()->count($count)->create([
            'account_id' => $category->account_id,
            'festival_edition_id' => $category->festival_edition_id,
            'festival_category_id' => $category->id,
            'status' => 'accepted',
        ]);
    }

    private function vote(FestivalBattleMatch $match): void
    {
        $assignment = FestivalJudgeAssignment::factory()->create(['account_id' => $match->account_id, 'festival_edition_id' => $match->festival_edition_id]);
        $assignment->categories()->attach($match->festival_category_id, ['account_id' => $match->account_id]);
        FestivalBattleJudgeVote::factory()->create([
            'account_id' => $match->account_id, 'festival_edition_id' => $match->festival_edition_id, 'festival_category_id' => $match->festival_category_id,
            'festival_battle_match_id' => $match->id, 'festival_judge_assignment_id' => $assignment->id, 'selected_entry_id' => $match->entry_a_id,
        ]);
    }

    private function complete(FestivalBattleMatch $match, User $owner): void
    {
        $assignments = FestivalJudgeAssignment::query()->where('festival_edition_id', $match->festival_edition_id)
            ->whereHas('categories', fn ($query) => $query->whereKey($match->festival_category_id))->get();
        if ($assignments->isEmpty()) {
            foreach (range(1, 4) as $unused) {
                $this->vote($match);
            }
        } else {
            foreach ($assignments as $assignment) {
                FestivalBattleJudgeVote::factory()->create([
                    'account_id' => $match->account_id, 'festival_edition_id' => $match->festival_edition_id, 'festival_category_id' => $match->festival_category_id,
                    'festival_battle_match_id' => $match->id, 'festival_judge_assignment_id' => $assignment->id, 'selected_entry_id' => $match->entry_a_id,
                ]);
            }
        }
        app(FinalizeFestivalBattleMatch::class)->execute($match, 90, 10, $owner);
    }
}
