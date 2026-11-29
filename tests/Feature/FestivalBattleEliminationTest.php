<?php

namespace Tests\Feature;

use App\Actions\Festivals\GenerateFestivalBattleBracket;
use App\Actions\Festivals\ManageManualFestivalBattles;
use App\Actions\Festivals\QuickAddFestivalBattleParticipant;
use App\Actions\Festivals\UpdateFestivalBattleRound;
use App\Models\Account;
use App\Models\FestivalBattleMatch;
use App\Models\FestivalCategory;
use App\Models\FestivalEdition;
use App\Models\FestivalEntrancePass;
use App\Models\FestivalEntry;
use App\Models\FestivalSeries;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class FestivalBattleEliminationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_elimination_is_reversible_and_only_filters_future_manual_selection(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        $a = app(QuickAddFestivalBattleParticipant::class)->execute($edition, $category, $owner, 'Eliminated dancer');
        $b = $this->entry($category, 'Available dancer');
        $c = $this->entry($category, 'Another dancer');
        $round = app(ManageManualFestivalBattles::class)->startRound($edition, $category, $owner);
        $active = app(ManageManualFestivalBattles::class)->saveMatch($edition, $round, $owner, $a->id, $b->id);
        $completed = FestivalBattleMatch::factory()->create([
            'account_id' => $account->id, 'festival_edition_id' => $edition->id, 'festival_category_id' => $category->id,
            'festival_battle_round_id' => $round->id, 'round' => $round->number, 'position' => 2,
            'entry_a_id' => $a->id, 'entry_b_id' => $c->id, 'status' => 'completed', 'winner_entry_id' => $c->id,
            'combined_percentage_a' => 40, 'combined_percentage_b' => 60, 'finalized_at' => now(),
        ]);
        $beforeActive = $active->refresh()->getRawOriginal();
        $beforeCompleted = $completed->refresh()->getRawOriginal();
        $beforeCharges = $a->charges()->get()->toArray();
        $beforePasses = FestivalEntrancePass::whereIn('festival_participant_id', $a->participants()->pluck('festival_participants.id'))->get()->toArray();
        $this->assertNotEmpty($beforePasses);
        $this->actingAs($owner)->patchJson($this->url($account, $edition, $a), ['eliminated' => true])
            ->assertOk()->assertJsonPath('eliminated', true);
        $this->assertTrue($a->refresh()->battle_eliminated);
        $this->assertSame('accepted', $a->status->value);
        $this->assertSame($beforeCharges, $a->charges()->get()->toArray());
        $this->assertSame($beforePasses, FestivalEntrancePass::whereIn('festival_participant_id', $a->participants()->pluck('festival_participants.id'))->get()->toArray());
        $this->assertSame($beforeActive, $active->refresh()->getRawOriginal());
        $this->assertSame($beforeCompleted, $completed->refresh()->getRawOriginal());
        $this->assertSame($active->id, $edition->refresh()->active_battle_match_id);
        $this->assertTrue($active->isOpenForScoring($edition));

        $picker = route('dashboard.accounts.festivals.judging.battles.manual.matches.create', [$account, $edition, $round]);
        $this->get($picker)->assertOk()->assertDontSee('Eliminated dancer')->assertSee('Available dancer')->assertSee('Another dancer');
        $this->postJson(route('dashboard.accounts.festivals.judging.battles.manual.matches.store', [$account, $edition, $round]), ['entry_a_id' => $a->id, 'entry_b_id' => $b->id])
            ->assertUnprocessable();
        $this->assertSame($active->id, $edition->refresh()->active_battle_match_id);
        $this->get(route('dashboard.accounts.festivals.judging.battles.index', [$account, $edition]))->assertOk()
            ->assertSee('data-battle-eliminations-open', false)->assertSee('Eliminated dancer')
            ->assertViewHas('battleEntries', fn ($groups) => $groups->get($category->id)->firstWhere('id', $a->id)->battle_eliminated);
        $this->patch($this->url($account, $edition, $a), ['eliminated' => false])->assertRedirect(route('dashboard.accounts.festivals.judging.battles.index', [$account, $edition]));
        $this->assertFalse($a->refresh()->battle_eliminated);
        $this->get($picker)->assertOk()->assertSee('Eliminated dancer');
    }

    public function test_new_automatic_brackets_and_pair_options_exclude_eliminated_entries(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        $edition->update(['manual_battle_control' => false]);
        $entries = collect(range(1, 4))->map(fn ($number) => app(QuickAddFestivalBattleParticipant::class)->execute($edition, $category, $owner, 'Dancer '.$number));
        $generate = app(GenerateFestivalBattleBracket::class);
        $generate->execute($edition, $category, $owner);
        $a = $entries->first();
        $this->actingAs($owner)->patchJson($this->url($account, $edition, $a), ['eliminated' => true])->assertOk();
        $this->get(route('dashboard.accounts.festivals.judging.battles.index', [$account, $edition]))->assertOk()->assertSee('data-battle-eliminations-open', false);
        $this->get(route('dashboard.accounts.festivals.judging.battles.edit', [$account, $edition, $category]))->assertOk()
            ->assertViewHas('entries', fn ($options) => ! $options->contains('id', $a->id))
            ->assertViewHas('pairs', fn ($pairs) => ! collect($pairs)->flatten()->contains($a->id));
        $matches = $generate->execute($edition, $category, $owner, regenerate: true);
        $this->assertFalse($matches->contains(fn ($match) => $match->entry_a_id === $a->id || $match->entry_b_id === $a->id));
        $this->patchJson($this->url($account, $edition, $a), ['eliminated' => false])->assertOk();
        $matches = $generate->execute($edition, $category, $owner, regenerate: true);
        $this->assertTrue($matches->contains(fn ($match) => $match->entry_a_id === $a->id || $match->entry_b_id === $a->id));
    }

    public function test_existing_automatic_pair_with_eliminated_entry_stays_in_place_while_other_pairs_can_be_edited(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        $edition->update(['manual_battle_control' => false]);
        $entries = collect(range(1, 4))->map(fn ($number) => app(QuickAddFestivalBattleParticipant::class)->execute($edition, $category, $owner, 'Dancer '.$number));
        $matches = app(GenerateFestivalBattleBracket::class)->execute($edition, $category, $owner)->where('round', 1)->values();
        $frozen = $matches[0];
        $editable = $matches[1];
        $a = $entries->firstWhere('id', $frozen->entry_a_id);
        $this->actingAs($owner)->patchJson($this->url($account, $edition, $a), ['eliminated' => true])->assertOk();
        $this->get(route('dashboard.accounts.festivals.judging.battles.rounds.edit', [$account, $edition, $category, 1]))->assertOk()
            ->assertViewHas('entries', fn ($options) => ! $options->contains('id', $a->id))
            ->assertViewHas('frozenMatches', fn ($rows) => $rows->contains('id', $frozen->id));
        $this->get(route('dashboard.accounts.festivals.judging.battles.rounds.edit', [$account, $edition, $category, 1]))
            ->assertSee(__('app.festival_battle_pair_eliminated'));
        app(UpdateFestivalBattleRound::class)->execute($edition, $category, $owner, 1, [
            ['match_id' => $editable->id, 'entry_a_id' => $editable->entry_b_id, 'entry_b_id' => $editable->entry_a_id],
        ]);
        $this->assertSame($a->id, $frozen->refresh()->entry_a_id);
        $this->patchJson($this->url($account, $edition, $a), ['eliminated' => false])->assertOk();
        $this->get(route('dashboard.accounts.festivals.judging.battles.rounds.edit', [$account, $edition, $category, 1]))->assertOk()
            ->assertViewHas('entries', fn ($options) => $options->contains('id', $a->id));
    }

    public function test_toggle_requires_manager_valid_boolean_and_same_edition_knockout_entry(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        [$otherAccount, $otherEdition, $otherCategory, $otherOwner] = $this->festival();
        $entry = $this->entry($category, 'Same name');
        $foreign = $this->entry($otherCategory, 'Same name');
        $url = $this->url($account, $edition, $entry);
        $this->actingAs($otherOwner)->patchJson($url, ['eliminated' => true])->assertForbidden();
        $this->actingAs($owner)->patchJson($url, [])->assertUnprocessable()->assertJsonValidationErrors('eliminated');
        $this->patchJson($url, ['eliminated' => 'yes'])->assertUnprocessable();
        $this->patchJson($this->url($account, $edition, $foreign), ['eliminated' => true])->assertNotFound();
        $anotherEdition = FestivalEdition::factory()->create(['account_id' => $account->id, 'festival_series_id' => $edition->festival_series_id]);
        $anotherCategory = FestivalCategory::factory()->for($anotherEdition)->create(['account_id' => $account->id, 'competition_format' => 'knockout']);
        $anotherEntry = $this->entry($anotherCategory, 'Same name');
        $this->patchJson($this->url($account, $edition, $anotherEntry), ['eliminated' => true])->assertNotFound();
        $category->update(['competition_format' => 'scored']);
        $this->patchJson($url, ['eliminated' => true])->assertNotFound();
        $this->assertFalse($entry->refresh()->battle_eliminated);
        $this->assertFalse($foreign->refresh()->battle_eliminated);
        $this->assertFalse($anotherEntry->refresh()->battle_eliminated);
    }

    /** @return array{Account, FestivalEdition, FestivalCategory, User} */
    private function festival(): array
    {
        $account = Account::factory()->create(['enable_festivals' => true, 'default_language' => 'en']);
        $owner = User::factory()->create();
        $account->addOwner($owner);
        $series = FestivalSeries::factory()->for($account)->create();
        $edition = FestivalEdition::factory()->published()->for($series)->create(['account_id' => $account->id, 'manual_battle_control' => true]);
        $category = FestivalCategory::factory()->for($edition)->create(['account_id' => $account->id, 'competition_format' => 'knockout', 'minimum_entries_to_run' => 2]);

        return [$account, $edition, $category, $owner];
    }

    private function entry(FestivalCategory $category, string $name): FestivalEntry
    {
        return FestivalEntry::factory()->create(['account_id' => $category->account_id, 'festival_edition_id' => $category->festival_edition_id, 'festival_category_id' => $category->id, 'entry_name' => $name, 'status' => 'accepted']);
    }

    private function url(Account $account, FestivalEdition $edition, FestivalEntry $entry): string
    {
        return route('dashboard.accounts.festivals.judging.battles.entries.elimination', [$account, $edition, $entry]);
    }
}
