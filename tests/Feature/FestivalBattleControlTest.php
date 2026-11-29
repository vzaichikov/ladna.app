<?php

namespace Tests\Feature;

use App\Actions\Festivals\ControlFestivalBattles;
use App\Actions\Festivals\FinalizeFestivalBattleMatch;
use App\Actions\Festivals\GenerateFestivalBattleBracket;
use App\Actions\Festivals\ManageManualFestivalBattles;
use App\Actions\Festivals\RecordFestivalBattleJudgeVote;
use App\Actions\Festivals\SubmitFestivalBattleAudienceScore;
use App\Enums\AccountApiTokenAbility;
use App\Enums\FestivalBattleMatchStatus;
use App\Models\Account;
use App\Models\FestivalBattleMatch;
use App\Models\FestivalCategory;
use App\Models\FestivalEdition;
use App\Models\FestivalEntry;
use App\Models\FestivalJudgeAssignment;
use App\Models\FestivalSeries;
use App\Models\User;
use App\Support\AccountApiTokenIssuer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class FestivalBattleControlTest extends TestCase
{
    use DatabaseTransactions;

    public function test_manual_rounds_expose_only_the_active_pair_and_do_not_advance_automatic_brackets(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        $entries = collect(range(1, 4))->map(fn (): FestivalEntry => $this->entry($category));
        $automatic = app(GenerateFestivalBattleBracket::class)->execute($edition, $category, $owner);
        $automaticBefore = $automatic->mapWithKeys(fn (FestivalBattleMatch $match): array => [$match->id => $match->getAttributes()]);
        $controlUrl = route('dashboard.accounts.festivals.judging.battles.control', [$account, $edition]);
        $this->actingAs($owner)->put($controlUrl, ['manual' => true])->assertRedirect()->assertSessionHasNoErrors();
        $token = app(AccountApiTokenIssuer::class)->issue($account, 'Battle operator', [AccountApiTokenAbility::FestivalBattlesOperate]);
        $listUrl = route('api.v1.festival-battles.matches.index');
        $this->withToken($token->tokenValue())->getJson($listUrl)->assertOk()->assertJsonCount(0, 'data');

        $manual = app(ManageManualFestivalBattles::class);
        $round = $manual->startRound($edition, $category, $owner);
        $match = $manual->saveMatch($edition, $round, $owner, $entries[0]->id, $entries[1]->id);
        $this->getJson($listUrl)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $match->id);
        $this->getJson(route('api.v1.festival-battles.matches.show', $automatic->first()))->assertNotFound();
        $this->putJson(route('api.v1.festival-battles.matches.audience-score.update', $automatic->first()), $this->scores())->assertNotFound();

        foreach (range(1, 4) as $unused) {
            $assignment = $this->judge($edition, $category);
            app(RecordFestivalBattleJudgeVote::class)->execute($match, $assignment, $entries[0]->id, $assignment->user);
        }
        $this->putJson(route('api.v1.festival-battles.matches.audience-score.update', $match), $this->scores())
            ->assertOk()->assertJsonPath('data.state', 'completed')->assertJsonPath('data.winner.id', $entries[0]->id);
        $this->assertNull($edition->refresh()->active_battle_match_id);
        $this->assertSame(FestivalBattleMatchStatus::Completed, $match->refresh()->status);
        $this->assertNull($match->next_match_id);
        $this->getJson($listUrl)->assertOk()->assertJsonCount(0, 'data');
        foreach ($automatic as $automaticMatch) {
            $this->assertSame($automaticBefore[$automaticMatch->id], $automaticMatch->refresh()->getAttributes());
        }

        $manual->closeRound($edition, $round, $owner);
        $final = $manual->startRound($edition, $category, $owner, true);
        $next = $manual->saveMatch($edition, $final, $owner, $entries[1]->id, $entries[2]->id);
        $this->assertTrue($final->is_final);
        $this->getJson($listUrl)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $next->id)->assertJsonPath('data.0.round_number', 2);
        $this->getJson(route('api.v1.festival-battles.matches.show', $match))->assertOk()->assertJsonPath('data.state', 'completed');
        $this->putJson(route('api.v1.festival-battles.matches.audience-score.update', $match), $this->scores())->assertOk();
        $this->putJson(route('api.v1.festival-battles.matches.audience-score.update', $match), ['audience_score_a' => 700000, 'audience_score_b' => 300000])->assertConflict();
        $completed = $match->refresh()->getAttributes();
        app(ControlFestivalBattles::class)->execute($edition, $owner, false);
        $this->getJson(route('api.v1.festival-battles.matches.show', $match))->assertOk()->assertJsonPath('data.state', 'completed');
        $this->assertSame($completed, $match->refresh()->getAttributes());
    }

    public function test_replacing_an_unfinished_pair_discards_its_votes_and_rejects_stale_api_and_judge_writes(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        $entries = collect(range(1, 3))->map(fn (): FestivalEntry => $this->entry($category));
        app(ControlFestivalBattles::class)->execute($edition, $owner, true);
        $manual = app(ManageManualFestivalBattles::class);
        $round = $manual->startRound($edition, $category, $owner);
        $match = $manual->saveMatch($edition, $round, $owner, $entries[0]->id, $entries[1]->id);
        $assignment = $this->judge($edition, $category, $owner);
        app(RecordFestivalBattleJudgeVote::class)->execute($match, $assignment, $entries[0]->id, $owner);
        $token = app(AccountApiTokenIssuer::class)->issue($account, 'Operator', [AccountApiTokenAbility::FestivalBattlesOperate]);
        $this->withToken($token->tokenValue())->putJson(route('api.v1.festival-battles.matches.audience-score.update', $match), $this->scores())->assertStatus(202);

        $replacement = $manual->saveMatch($edition, $round, $owner, $entries[2]->id, $entries[0]->id, $match);
        $this->assertNotSame($match->id, $replacement->id);
        $this->assertModelMissing($match);
        $this->assertDatabaseMissing('festival_battle_judge_votes', ['festival_battle_match_id' => $match->id]);
        $this->getJson(route('api.v1.festival-battles.matches.show', $match))->assertNotFound();
        $this->putJson(route('api.v1.festival-battles.matches.audience-score.update', $match), $this->scores())->assertNotFound();
        $this->actingAs($owner)->put(route('dashboard.accounts.festivals.judging.battle-votes.update', [$account, $edition, $match]), ['selected_entry_id' => $entries[0]->id])->assertNotFound();
        $this->getJson(route('api.v1.festival-battles.matches.show', $replacement))
            ->assertOk()->assertJsonPath('data.performer_a.id', $entries[2]->id)
            ->assertJsonPath('data.judge_votes.submitted', 0)->assertJsonPath('data.audience.score_a', null);
    }

    public function test_switching_modes_hides_other_mode_matches(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        $entries = collect(range(1, 4))->map(fn (): FestivalEntry => $this->entry($category));
        $automatic = app(GenerateFestivalBattleBracket::class)->execute($edition, $category, $owner);
        app(ControlFestivalBattles::class)->execute($edition, $owner, true);
        $manual = app(ManageManualFestivalBattles::class);
        $round = $manual->startRound($edition, $category, $owner);
        $match = $manual->saveMatch($edition, $round, $owner, $entries[0]->id, $entries[1]->id);
        $token = app(AccountApiTokenIssuer::class)->issue($account, 'Operator', [AccountApiTokenAbility::FestivalBattlesOperate]);
        app(ControlFestivalBattles::class)->execute($edition, $owner, false);
        $this->withToken($token->tokenValue())->getJson(route('api.v1.festival-battles.matches.index'))
            ->assertOk()->assertJsonCount(2, 'data');
        $this->getJson(route('api.v1.festival-battles.matches.show', $match))->assertNotFound();
        $this->getJson(route('api.v1.festival-battles.matches.show', $automatic->first()))->assertOk();
        $this->assertNull($edition->refresh()->active_battle_match_id);
    }

    public function test_inactive_or_closed_manual_matches_and_hidden_automatic_matches_cannot_be_scored(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        $entries = collect(range(1, 4))->map(fn (): FestivalEntry => $this->entry($category));
        $automatic = app(GenerateFestivalBattleBracket::class)->execute($edition, $category, $owner)->first();
        app(ControlFestivalBattles::class)->execute($edition, $owner, true);
        $manual = app(ManageManualFestivalBattles::class);
        $round = $manual->startRound($edition, $category, $owner);
        $match = $manual->saveMatch($edition, $round, $owner, $entries[0]->id, $entries[1]->id);
        $assignment = $this->judge($edition, $category, $owner);
        $token = app(AccountApiTokenIssuer::class)->issue($account, 'Operator', [AccountApiTokenAbility::FestivalBattlesOperate]);
        $round->update(['closed_at' => now()]);
        foreach ([$automatic, $match] as $unavailable) {
            foreach ([
                fn () => app(RecordFestivalBattleJudgeVote::class)->execute($unavailable, $assignment, $unavailable->entry_a_id, $owner),
                fn () => app(SubmitFestivalBattleAudienceScore::class)->execute($unavailable, 600000, 400000, $token),
                fn () => app(FinalizeFestivalBattleMatch::class)->execute($unavailable, 60, 40, $owner),
            ] as $attempt) {
                try {
                    $attempt();
                    $this->fail('An unavailable match accepted a score.');
                } catch (ValidationException $exception) {
                    $this->assertArrayHasKey('match', $exception->errors());
                }
            }
        }
        $this->withToken($token->tokenValue())->getJson(route('api.v1.festival-battles.matches.index'))->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(route('api.v1.festival-battles.matches.show', $match))->assertNotFound();
    }

    public function test_mode_switch_is_manager_only_and_scoped_to_the_account(): void
    {
        [$account, $edition, , $owner] = $this->festival();
        [$otherAccount, $otherEdition, , $otherOwner] = $this->festival();
        $url = route('dashboard.accounts.festivals.judging.battles.control', [$account, $edition]);
        $this->actingAs($otherOwner)->put($url, ['manual' => true])->assertForbidden();
        $this->actingAs($owner)->put(route('dashboard.accounts.festivals.judging.battles.control', [$account, $otherEdition]), ['manual' => true])->assertNotFound();
        $this->assertFalse($edition->refresh()->manual_battle_control);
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

    private function entry(FestivalCategory $category): FestivalEntry
    {
        $entry = FestivalEntry::factory()->create([
            'festival_category_id' => $category->id,
            'account_id' => $category->account_id,
            'festival_edition_id' => $category->festival_edition_id,
            'status' => 'accepted',
        ]);
        $entry->charges()->create([
            'account_id' => $category->account_id,
            'code' => 'FC-'.Str::upper(Str::random(12)),
            'kind' => 'participation',
            'name' => 'Battle participation',
            'status' => 'paid',
            'amount_cents' => 180000,
            'currency' => 'UAH',
            'paid_at' => now(),
        ]);

        return $entry;
    }

    private function judge(FestivalEdition $edition, FestivalCategory $category, ?User $user = null): FestivalJudgeAssignment
    {
        $assignment = FestivalJudgeAssignment::factory()->for($edition)->create([
            'account_id' => $edition->account_id,
            'user_id' => ($user ?? User::factory()->create())->id,
        ]);
        $assignment->categories()->attach($category->id, ['account_id' => $edition->account_id]);

        return $assignment;
    }

    /** @return array{audience_score_a: int, audience_score_b: int} */
    private function scores(): array
    {
        return ['audience_score_a' => 600000, 'audience_score_b' => 400000];
    }
}
