<?php

namespace Tests\Feature;

use App\Actions\Festivals\GenerateFestivalBattleBracket;
use App\Enums\AccountApiTokenAbility;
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
use App\Support\AccountApiTokenIssuer;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class FestivalManualBattleBracketTest extends TestCase
{
    use DatabaseTransactions;

    public function test_manager_can_save_explicit_pairs_and_byes_after_registration_closes(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        $category->update(['registration_closes_at' => now()->subDay()]);
        $entries = collect(range(1, 5))->map(fn (): FestivalEntry => $this->entry($category));
        $pairs = [
            ['entry_a_id' => $entries[4]->id, 'entry_b_id' => $entries[1]->id],
            ['entry_a_id' => $entries[0]->id, 'entry_b_id' => null],
            ['entry_a_id' => $entries[3]->id, 'entry_b_id' => null],
            ['entry_a_id' => $entries[2]->id, 'entry_b_id' => null],
        ];

        $this->actingAs($owner)->get($this->url('edit', $account, $edition, $category))
            ->assertOk()->assertSee($entries[4]->entry_name);
        $this->put($this->url('update', $account, $edition, $category), ['pairs' => $pairs])
            ->assertRedirect()->assertSessionHasNoErrors();

        $matches = $this->categoryMatches($category);
        $this->assertCount(7, $matches);
        foreach ($matches->where('round', 1)->values() as $index => $match) {
            $this->assertSame($pairs[$index]['entry_a_id'], $match->entry_a_id);
            $this->assertSame($pairs[$index]['entry_b_id'], $match->entry_b_id);
            if ($pairs[$index]['entry_b_id'] === null) {
                $this->assertSame(FestivalBattleMatchStatus::Completed, $match->status);
                $this->assertSame($match->entry_a_id, $match->winner_entry_id);
                $next = $matches->firstWhere('id', $match->next_match_id);
                $this->assertSame($match->winner_entry_id, $next->getAttribute('entry_'.$match->next_position.'_id'));
            }
        }
    }

    public function test_existing_pairs_can_be_rebuilt_to_include_a_late_accepted_paid_entry(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        $entries = collect(range(1, 4))->map(fn (): FestivalEntry => $this->entry($category));
        $original = app(GenerateFestivalBattleBracket::class)->execute($edition, $category, $owner);
        $late = $this->entry($category);
        $category->update(['registration_closes_at' => now()->subWeek()]);
        $pairs = [
            ['entry_a_id' => $entries[0]->id, 'entry_b_id' => $late->id],
            ['entry_a_id' => $entries[1]->id, 'entry_b_id' => null],
            ['entry_a_id' => $entries[2]->id, 'entry_b_id' => null],
            ['entry_a_id' => $entries[3]->id, 'entry_b_id' => null],
        ];

        $this->actingAs($owner)->put($this->url('update', $account, $edition, $category), ['pairs' => $pairs])
            ->assertRedirect()->assertSessionHasNoErrors();

        $updated = $this->categoryMatches($category);
        $this->assertCount(7, $updated);
        $this->assertEmpty(array_intersect($original->modelKeys(), $updated->modelKeys()));
        $this->assertSame($late->id, $updated->first()->entry_b_id);
    }

    public function test_invalid_manual_pairs_preserve_the_existing_bracket(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        $a = $this->entry($category);
        $b = $this->entry($category);
        $unpaid = $this->entry($category, paid: false);
        $unaccepted = $this->entry($category, status: 'submitted');
        $otherCategory = FestivalCategory::factory()->for($edition)->create(['account_id' => $account->id, 'competition_format' => 'knockout']);
        $other = $this->entry($otherCategory);
        $existing = app(GenerateFestivalBattleBracket::class)->execute($edition, $category, $owner)->toArray();
        $invalidPairs = [
            [['entry_a_id' => $a->id, 'entry_b_id' => $a->id]],
            [['entry_a_id' => $a->id, 'entry_b_id' => null]],
            [['entry_a_id' => $a->id, 'entry_b_id' => $unpaid->id]],
            [['entry_a_id' => $a->id, 'entry_b_id' => $unaccepted->id]],
            [['entry_a_id' => $a->id, 'entry_b_id' => $other->id]],
            [['entry_a_id' => null, 'entry_b_id' => $b->id]],
            [['entry_a_id' => $a->id, 'entry_b_id' => $b->id], ['entry_a_id' => $a->id, 'entry_b_id' => null]],
        ];

        foreach ($invalidPairs as $pairs) {
            $this->actingAs($owner)->put($this->url('update', $account, $edition, $category), ['pairs' => $pairs])
                ->assertRedirect()->assertSessionHasErrors();
            $this->assertSame($existing, $this->categoryMatches($category)->load(['entryA', 'entryB', 'winner'])->toArray());
        }
    }

    public function test_manual_pairs_cannot_exclude_a_newly_eligible_entry(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        $a = $this->entry($category);
        $b = $this->entry($category);
        $this->entry($category);

        $this->actingAs($owner)->put($this->url('update', $account, $edition, $category), [
            'pairs' => [['entry_a_id' => $a->id, 'entry_b_id' => $b->id]],
        ])->assertRedirect()->assertSessionHasErrors();

        $this->assertCount(0, $this->categoryMatches($category));
    }

    public function test_manual_and_automatic_rebuilds_preserve_recorded_audience_scores_including_zero(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        $a = $this->entry($category);
        $b = $this->entry($category);
        $match = app(GenerateFestivalBattleBracket::class)->execute($edition, $category, $owner)->first();
        $match->update(['audience_votes_a' => 0]);
        $before = $match->getAttributes();

        $this->actingAs($owner)->put($this->url('update', $account, $edition, $category), [
            'pairs' => [['entry_a_id' => $b->id, 'entry_b_id' => $a->id]],
        ])->assertRedirect()->assertSessionHasErrors();
        $this->post($this->url('generate', $account, $edition, $category), ['regenerate' => true])
            ->assertRedirect()->assertSessionHasErrors();

        $this->assertSame($before, $match->refresh()->getAttributes());
    }

    public function test_manual_rebuild_preserves_judge_votes_and_completed_contests(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        $a = $this->entry($category);
        $b = $this->entry($category);
        $match = app(GenerateFestivalBattleBracket::class)->execute($edition, $category, $owner)->first();
        $assignment = FestivalJudgeAssignment::factory()->for($edition)->create(['account_id' => $account->id]);
        $vote = FestivalBattleJudgeVote::factory()->for($match, 'match')->for($assignment, 'assignment')->create([
            'account_id' => $account->id,
            'festival_edition_id' => $edition->id,
            'festival_category_id' => $category->id,
            'selected_entry_id' => $a->id,
        ]);
        $pairs = [['entry_a_id' => $b->id, 'entry_b_id' => $a->id]];

        $this->actingAs($owner)->put($this->url('update', $account, $edition, $category), ['pairs' => $pairs])
            ->assertRedirect()->assertSessionHasErrors();
        $this->assertModelExists($vote);
        $vote->delete();
        $match->update(['status' => FestivalBattleMatchStatus::Completed, 'winner_entry_id' => $a->id, 'finalized_at' => now()]);

        $this->put($this->url('update', $account, $edition, $category), ['pairs' => $pairs])
            ->assertRedirect()->assertSessionHasErrors();
        $this->assertSame($a->id, $match->refresh()->winner_entry_id);
    }

    public function test_manual_builder_enforces_minimum_category_size(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        $category->update(['minimum_entries_to_run' => 4]);
        $a = $this->entry($category);
        $b = $this->entry($category);

        $this->expectException(ValidationException::class);
        app(GenerateFestivalBattleBracket::class)->execute($edition, $category, $owner, false, [
            ['entry_a_id' => $a->id, 'entry_b_id' => $b->id],
        ]);
    }

    public function test_builder_rejects_other_tenants_editions_and_non_managers(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        [$otherAccount, $otherEdition, $otherCategory, $otherOwner] = $this->festival();
        $a = $this->entry($category);
        $b = $this->entry($category);
        $data = ['pairs' => [['entry_a_id' => $a->id, 'entry_b_id' => $b->id]]];

        $this->actingAs($otherOwner)->get($this->url('edit', $account, $edition, $category))->assertForbidden();
        $this->put($this->url('update', $account, $edition, $category), $data)->assertForbidden();
        $this->actingAs($owner)->get($this->url('edit', $account, $edition, $otherCategory))->assertNotFound();
        $this->put($this->url('update', $account, $edition, $otherCategory), $data)->assertNotFound();

        $sameAccountEdition = FestivalEdition::factory()->for($edition->series)->create(['account_id' => $account->id]);
        $sameAccountCategory = FestivalCategory::factory()->for($sameAccountEdition)->create(['account_id' => $account->id, 'competition_format' => 'knockout']);
        $this->get($this->url('edit', $account, $edition, $sameAccountCategory))->assertNotFound();
        $this->put($this->url('update', $account, $edition, $sameAccountCategory), $data)->assertNotFound();
        $this->assertCount(0, $this->categoryMatches($category));
    }

    public function test_builder_rejects_scored_and_inactive_categories_and_invalid_input(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        $a = $this->entry($category);
        $b = $this->entry($category);
        $data = ['pairs' => [['entry_a_id' => $a->id, 'entry_b_id' => $b->id]]];
        $category->update(['competition_format' => 'scored']);
        $this->actingAs($owner)->put($this->url('update', $account, $edition, $category), $data)
            ->assertRedirect()->assertSessionHasErrors();
        $category->update(['competition_format' => 'knockout', 'is_active' => false]);
        $this->put($this->url('update', $account, $edition, $category), $data)->assertNotFound();
        $category->update(['is_active' => true]);
        foreach ([[], ['pairs' => 'invalid'], ['pairs' => [['entry_a_id' => 'wrong', 'entry_b_id' => -1]]]] as $invalid) {
            $this->put($this->url('update', $account, $edition, $category), $invalid)
                ->assertRedirect()->assertSessionHasErrors();
        }
        $this->assertCount(0, $this->categoryMatches($category));
    }

    public function test_manual_selection_excludes_another_accounts_entry_even_with_matching_edition_and_category(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        $a = $this->entry($category);
        $b = $this->entry($category);
        $foreign = $this->entry($category);
        $foreign->update(['account_id' => Account::factory()->create()->id]);

        $this->actingAs($owner)->get($this->url('edit', $account, $edition, $category))
            ->assertOk()->assertDontSee($foreign->code);
        $this->put($this->url('update', $account, $edition, $category), [
            'pairs' => [['entry_a_id' => $a->id, 'entry_b_id' => $foreign->id]],
        ])->assertRedirect()->assertSessionHasErrors();
        $this->put($this->url('update', $account, $edition, $category), [
            'pairs' => [['entry_a_id' => $a->id, 'entry_b_id' => $b->id]],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertCount(1, $this->categoryMatches($category));
    }

    public function test_invalid_pair_schema_and_duplicates_preserve_old_input_and_existing_matches(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        $a = $this->entry($category);
        $b = $this->entry($category);
        $originalIds = app(GenerateFestivalBattleBracket::class)->execute($edition, $category, $owner)->modelKeys();
        $invalidInputs = [
            ['pairs' => []],
            ['pairs' => [['entry_a_id' => $a->id]]],
            ['pairs' => [['entry_a_id' => $a->id, 'entry_b_id' => $b->id, 'unexpected' => 1]]],
            ['pairs' => [['entry_a_id' => $a->id, 'entry_b_id' => $a->id]]],
        ];

        foreach ($invalidInputs as $data) {
            $this->actingAs($owner)->from($this->url('edit', $account, $edition, $category))
                ->put($this->url('update', $account, $edition, $category), $data)
                ->assertRedirect($this->url('edit', $account, $edition, $category))
                ->assertSessionHasErrors()
                ->assertSessionHasInput('pairs', $data['pairs']);
            $this->assertSame($originalIds, $this->categoryMatches($category)->modelKeys());
        }
    }

    public function test_battle_api_lists_and_shows_the_manually_selected_pairs(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        $entries = collect(range(1, 4))->map(fn (): FestivalEntry => $this->entry($category));
        $pairs = [
            ['entry_a_id' => $entries[3]->id, 'entry_b_id' => $entries[0]->id],
            ['entry_a_id' => $entries[1]->id, 'entry_b_id' => $entries[2]->id],
        ];
        $matches = app(GenerateFestivalBattleBracket::class)->execute($edition, $category, $owner, false, $pairs);
        $token = app(AccountApiTokenIssuer::class)->issue($account, 'Manual battle test', [AccountApiTokenAbility::FestivalBattlesOperate]);

        $this->withToken($token->tokenValue())->getJson(route('api.v1.festival-battles.matches.index'))
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.performer_a.id', $entries[3]->id)
            ->assertJsonPath('data.0.performer_b.id', $entries[0]->id)
            ->assertJsonPath('data.1.performer_a.id', $entries[1]->id)
            ->assertJsonPath('data.1.performer_b.id', $entries[2]->id);
        $this->getJson(route('api.v1.festival-battles.matches.show', $matches->first()))
            ->assertOk()->assertJsonPath('data.performer_a.id', $entries[3]->id)
            ->assertJsonPath('data.performer_b.id', $entries[0]->id)
            ->assertJsonPath('data.state', 'ready');
    }

    /** @return array{Account, FestivalEdition, FestivalCategory, User} */
    private function festival(): array
    {
        $account = Account::factory()->create(['enable_festivals' => true, 'default_language' => 'en']);
        $owner = User::factory()->create();
        $account->addOwner($owner);
        $series = FestivalSeries::factory()->for($account)->create();
        $edition = FestivalEdition::factory()->published()->for($series)->create(['account_id' => $account->id]);
        $category = FestivalCategory::factory()->for($edition)->create([
            'account_id' => $account->id,
            'competition_format' => 'knockout',
            'minimum_entries_to_run' => 2,
        ]);

        return [$account, $edition, $category, $owner];
    }

    private function entry(FestivalCategory $category, bool $paid = true, string $status = 'accepted'): FestivalEntry
    {
        $entry = FestivalEntry::factory()->create([
            'festival_category_id' => $category->id,
            'account_id' => $category->account_id,
            'festival_edition_id' => $category->festival_edition_id,
            'status' => $status,
        ]);
        $entry->charges()->create([
            'account_id' => $category->account_id,
            'code' => 'FC-'.Str::upper(Str::random(12)),
            'kind' => 'participation',
            'name' => 'Battle participation',
            'status' => $paid ? 'paid' : 'pending',
            'amount_cents' => 180000,
            'currency' => 'UAH',
            'paid_at' => $paid ? now() : null,
        ]);

        return $entry;
    }

    private function categoryMatches(FestivalCategory $category): Collection
    {
        return FestivalBattleMatch::query()->where('festival_category_id', $category->id)->orderBy('round')->orderBy('position')->get();
    }

    private function url(string $action, Account $account, FestivalEdition $edition, FestivalCategory $category): string
    {
        return route('dashboard.accounts.festivals.judging.battles.'.$action, [$account, $edition, $category]);
    }
}
