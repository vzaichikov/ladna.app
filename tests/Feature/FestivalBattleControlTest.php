<?php

namespace Tests\Feature;

use App\Actions\Festivals\ControlFestivalBattles;
use App\Actions\Festivals\FinalizeFestivalBattleMatch;
use App\Actions\Festivals\GenerateFestivalBattleBracket;
use App\Actions\Festivals\RecordFestivalBattleJudgeVote;
use App\Actions\Festivals\SubmitFestivalBattleAudienceScore;
use App\Enums\AccountApiTokenAbility;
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

class FestivalBattleControlTest extends TestCase
{
    use DatabaseTransactions;

    public function test_control_calls_one_pair_and_api_waits_between_matches(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        foreach (range(1, 4) as $unused) {
            $this->entry($category);
        }
        $matches = app(GenerateFestivalBattleBracket::class)->execute($edition, $category, $owner);
        $first = $matches->first();
        $second = $matches->where('round', 1)->last();
        $url = route('dashboard.accounts.festivals.judging.battles.control', [$account, $edition]);
        $this->actingAs($owner)->put($url, ['manual' => true])->assertRedirect()->assertSessionHasNoErrors();
        $token = app(AccountApiTokenIssuer::class)->issue($account, 'Battle operator', [AccountApiTokenAbility::FestivalBattlesOperate]);
        $this->withToken($token->tokenValue())->getJson(route('api.v1.festival-battles.matches.index'))->assertOk()->assertJsonCount(0, 'data');
        $this->put($url, ['manual' => true, 'match_id' => $first->id])->assertRedirect()->assertSessionHasNoErrors();
        $this->getJson(route('api.v1.festival-battles.matches.index'))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $first->id);
        $this->getJson(route('api.v1.festival-battles.matches.show', $second))->assertNotFound();
        $this->putJson(route('api.v1.festival-battles.matches.audience-score.update', $second), ['audience_score_a' => 600000, 'audience_score_b' => 400000])->assertNotFound();
        $this->put($url, ['manual' => true, 'match_id' => $second->id])->assertSessionHasErrors('match');
        $this->put($url, ['manual' => false])->assertSessionHasErrors('match');
        $this->assertSame($first->id, $edition->refresh()->active_battle_match_id);
        foreach (range(1, 4) as $unused) {
            $assignment = FestivalJudgeAssignment::factory()->for($edition)->create(['account_id' => $account->id]);
            $assignment->categories()->attach($category->id, ['account_id' => $account->id]);
            FestivalBattleJudgeVote::factory()->for($first, 'match')->for($assignment, 'assignment')->create([
                'account_id' => $account->id, 'festival_edition_id' => $edition->id, 'festival_category_id' => $category->id, 'selected_entry_id' => $first->entry_a_id,
            ]);
        }
        $this->putJson(route('api.v1.festival-battles.matches.audience-score.update', $first), ['audience_score_a' => 600000, 'audience_score_b' => 400000])->assertOk();
        $this->assertNull($edition->refresh()->active_battle_match_id);
        $this->assertTrue($edition->manual_battle_control);
        $this->getJson(route('api.v1.festival-battles.matches.index'))->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(route('api.v1.festival-battles.matches.show', $first))->assertOk();
        $this->put($url, ['manual' => true, 'match_id' => $second->id])->assertRedirect()->assertSessionHasNoErrors();
        $this->getJson(route('api.v1.festival-battles.matches.index'))->assertJsonPath('data.0.id', $second->id);
    }

    public function test_control_rejects_foreign_matches_future_rounds_and_non_managers(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        [$otherAccount, $otherEdition, $otherCategory, $otherOwner] = $this->festival();
        foreach (range(1, 4) as $unused) {
            $this->entry($category);
        }
        foreach (range(1, 2) as $unused) {
            $this->entry($otherCategory);
        }
        $matches = app(GenerateFestivalBattleBracket::class)->execute($edition, $category, $owner);
        $foreign = app(GenerateFestivalBattleBracket::class)->execute($otherEdition, $otherCategory, $otherOwner)->first();
        $url = route('dashboard.accounts.festivals.judging.battles.control', [$account, $edition]);
        $this->actingAs($otherOwner)->put($url, ['manual' => true])->assertForbidden();
        $this->actingAs($owner)->put($url, ['manual' => true, 'match_id' => $foreign->id])->assertNotFound();
        $this->put($url, ['manual' => true, 'match_id' => $matches->where('round', 2)->first()->id])->assertSessionHasErrors('match');
        $this->assertFalse($edition->refresh()->manual_battle_control);
    }

    public function test_active_pair_cannot_be_regenerated_and_remaining_pairs_edit_in_place(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        foreach (range(1, 8) as $unused) {
            $this->entry($category);
        }
        $matches = app(GenerateFestivalBattleBracket::class)->execute($edition, $category, $owner);
        $first = $matches->first();
        app(ControlFestivalBattles::class)->execute($edition, $owner, true, $first->id);
        $this->actingAs($owner)->post($this->url('generate', $account, $edition, $category), ['regenerate' => true])->assertSessionHasErrors();
        $edit = route('dashboard.accounts.festivals.judging.battles.rounds.edit', [$account, $edition, $category, 1]);
        $this->get($edit)->assertOk()->assertSee(__('app.festival_battle_pair_locked'));
        $before = $first->refresh()->getAttributes();
        $remaining = $matches->where('round', 1)->where('id', '!=', $first->id)->values();
        $pairs = $remaining->map(fn ($m): array => ['match_id' => $m->id, 'entry_a_id' => $m->entry_a_id, 'entry_b_id' => $m->entry_b_id])->all();
        [$pairs[0]['entry_b_id'],$pairs[1]['entry_b_id']] = [$pairs[1]['entry_b_id'], $pairs[0]['entry_b_id']];
        $this->put(route('dashboard.accounts.festivals.judging.battles.rounds.update', [$account, $edition, $category, 1]), ['pairs' => $pairs])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($before, $first->refresh()->getAttributes());
        $this->assertSame($pairs[0]['entry_b_id'], $remaining[0]->refresh()->entry_b_id);
    }

    public function test_stale_judge_and_score_writes_cannot_score_a_pair_that_was_not_called(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        foreach (range(1, 4) as $unused) {
            $this->entry($category);
        }
        $matches = app(GenerateFestivalBattleBracket::class)->execute($edition, $category, $owner);
        app(ControlFestivalBattles::class)->execute($edition, $owner, true, $matches->first()->id);
        $other = $matches->where('round', 1)->last();
        $judge = User::factory()->create();
        $assignment = FestivalJudgeAssignment::factory()->for($edition)->for($judge)->create(['account_id' => $account->id]);
        $assignment->categories()->attach($category->id, ['account_id' => $account->id]);
        $token = app(AccountApiTokenIssuer::class)->issue($account, 'Operator', [AccountApiTokenAbility::FestivalBattlesOperate]);
        foreach ([
            fn () => app(RecordFestivalBattleJudgeVote::class)->execute($other, $assignment, $other->entry_a_id, $judge),
            fn () => app(SubmitFestivalBattleAudienceScore::class)->execute($other, 600000, 400000, $token),
            fn () => app(FinalizeFestivalBattleMatch::class)->execute($other, 60, 40, $owner),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('An uncalled match accepted a score.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('match', $e->errors());
            }
        }
        $this->assertNull($other->refresh()->audience_votes_a);
        $this->assertSame(0, $other->votes()->count());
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
