<?php

namespace Tests\Feature;

use App\Actions\Festivals\ManageManualFestivalBattles;
use App\Enums\FestivalBattleMatchStatus;
use App\Models\Account;
use App\Models\FestivalBattleMatch;
use App\Models\FestivalBattleRound;
use App\Models\FestivalCategory;
use App\Models\FestivalEdition;
use App\Models\FestivalEntry;
use App\Models\FestivalSeries;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

class FestivalManualBattleWorkspaceTest extends TestCase
{
    use DatabaseTransactions;

    public function test_manager_starts_final_round_calls_edits_and_deletes_pair_through_workspace(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        $a = $this->entry($category, 'Alpha');
        $b = $this->entry($category, 'Beta');
        $c = $this->entry($category, 'Gamma');
        $this->actingAs($owner)->get($this->index($account, $edition))->assertOk()
            ->assertSee(__('app.festival_battle_mode_manual'))->assertSee(__('app.festival_battle_start_round'));
        $create = $this->url('rounds.create', [$account, $edition, $category]);
        $this->get($create)->assertOk()->assertSee(__('app.festival_battle_mark_final'));
        $this->post($this->url('rounds.store', [$account, $edition, $category]), ['is_final' => true])->assertSessionHasNoErrors();
        $round = FestivalBattleRound::where('festival_category_id', $category->id)->sole();
        $this->assertTrue($round->is_final);
        $this->get($this->url('matches.create', [$account, $edition, $round]))->assertOk()
            ->assertSee('Alpha')->assertSee('Beta')->assertSee('Gamma')
            ->assertDontSee(__('app.festival_battle_quick_add'))->assertDontSee('id="battle-participant-name"', false);
        $this->post($this->url('matches.store', [$account, $edition, $round]), ['entry_a_id' => $a->id, 'entry_b_id' => $b->id])
            ->assertRedirect($this->index($account, $edition))->assertSessionHasNoErrors();
        $match = FestivalBattleMatch::findOrFail($edition->refresh()->active_battle_match_id);
        $this->get($this->index($account, $edition))->assertOk()->assertSee('data-battle-match="'.$match->id.'"', false)
            ->assertSee(__('app.festival_battle_current'))->assertSee(__('app.festival_battle_final'));
        $this->get($this->url('matches.edit', [$account, $edition, $match]))->assertOk();
        $this->put($this->url('matches.update', [$account, $edition, $match]), ['entry_a_id' => $a->id, 'entry_b_id' => $c->id])->assertSessionHasNoErrors();
        $replacement = FestivalBattleMatch::findOrFail($edition->refresh()->active_battle_match_id);
        $this->assertNotSame($match->id, $replacement->id);
        $this->assertSame($c->id, $replacement->entry_b_id);
        $this->assertModelMissing($match);
        $this->delete($this->url('matches.destroy', [$account, $edition, $replacement]))->assertSessionHasNoErrors();
        $this->assertNull($edition->refresh()->active_battle_match_id);
        $this->assertModelMissing($replacement);
    }

    public function test_completed_winner_is_prominent_and_result_cannot_be_edited(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        $a = $this->entry($category, 'Winner Alpha');
        $b = $this->entry($category, 'Runner Beta');
        $round = app(ManageManualFestivalBattles::class)->startRound($edition, $category, $owner);
        $match = app(ManageManualFestivalBattles::class)->saveMatch($edition, $round, $owner, $a->id, $b->id);
        $match->update(['status' => FestivalBattleMatchStatus::Completed, 'winner_entry_id' => $a->id, 'combined_percentage_a' => 70, 'combined_percentage_b' => 30, 'finalized_at' => now()]);
        $edition->update(['active_battle_match_id' => null]);
        $this->actingAs($owner)->get($this->index($account, $edition))->assertOk()
            ->assertSee('data-battle-winner="'.$a->id.'"', false)
            ->assertSee(__('app.festival_battle_winner', ['entry' => 'Winner Alpha']))
            ->assertDontSee($this->url('matches.edit', [$account, $edition, $match]), false);
        $this->get($this->url('matches.edit', [$account, $edition, $match]))->assertStatus(409);
        $this->putJson($this->url('matches.update', [$account, $edition, $match]), ['entry_a_id' => $b->id, 'entry_b_id' => $a->id])->assertUnprocessable();
        $this->post($this->url('rounds.close', [$account, $edition, $round]))->assertSessionHasNoErrors();
        $this->assertNotNull($round->refresh()->closed_at);
        $this->get($this->url('matches.create', [$account, $edition, $round]))->assertStatus(409);
        $this->get($this->url('rounds.edit', [$account, $edition, $round]))->assertOk();
        $this->put($this->url('rounds.update', [$account, $edition, $round]), ['is_final' => true])->assertSessionHasNoErrors();
        $this->assertTrue($round->refresh()->is_final);
        $this->assertSame($a->id, $match->refresh()->winner_entry_id);
        $this->assertSame(FestivalBattleMatchStatus::Completed, $match->status);
        $edition->update(['manual_battle_control' => false]);
        $this->get($this->index($account, $edition))->assertOk()
            ->assertSee('data-battle-winner="'.$a->id.'"', false)
            ->assertSee(__('app.festival_battle_final'))
            ->assertSee(__('app.festival_battle_manual_history_round', ['round' => $round->number]));
    }

    public function test_manual_pair_deletion_is_confirmed_for_active_completed_and_closed_round_pairs(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        $a = $this->entry($category, 'Delete Alpha');
        $b = $this->entry($category, 'Delete Beta');
        $manual = app(ManageManualFestivalBattles::class);
        $round = $manual->startRound($edition, $category, $owner);
        $completed = $manual->saveMatch($edition, $round, $owner, $a->id, $b->id);
        $completed->update(['status' => 'completed', 'winner_entry_id' => $a->id]);
        $edition->update(['active_battle_match_id' => null]);
        $active = $manual->saveMatch($edition, $round, $owner, $a->id, $b->id);
        $automatic = FestivalBattleMatch::factory()->create([
            'account_id' => $account->id, 'festival_edition_id' => $edition->id,
            'festival_category_id' => $category->id, 'entry_a_id' => $a->id,
            'entry_b_id' => $b->id, 'winner_entry_id' => $a->id, 'status' => 'completed',
        ]);
        $this->actingAs($owner);
        foreach ([false, true] as $closed) {
            if ($closed) {
                $manual->closeRound($edition, $round, $owner);
            }
            $response = $this->get($this->index($account, $edition))->assertOk();
            $document = new \DOMDocument;
            @$document->loadHTML($response->getContent());
            $xpath = new \DOMXPath($document);
            foreach ([$completed, $active] as $match) {
                $deleteUrl = $this->url('matches.destroy', [$account, $edition, $match]);
                $forms = $xpath->query('//form[@action="'.$deleteUrl.'" and @data-confirm-action and @data-confirm-variant="danger"]');
                $this->assertSame(1, $forms->length);
                $this->assertStringContainsString('Delete Alpha', $forms->item(0)->getAttribute('data-confirm-body'));
                $this->assertStringContainsString('Delete Beta', $forms->item(0)->getAttribute('data-confirm-body'));
                $this->assertSame(1, $xpath->query('//form[@action="'.$deleteUrl.'"]/input[@name="_method" and @value="DELETE"]')->length);
            }
            $response->assertDontSee('action="'.$this->url('matches.destroy', [$account, $edition, $automatic]).'"', false);
        }
        $edition->update(['manual_battle_control' => false]);
        $this->get($this->index($account, $edition))->assertOk()
            ->assertDontSee('action="'.$this->url('matches.destroy', [$account, $edition, $completed]).'"', false);
        $edition->update(['manual_battle_control' => true]);
        foreach ([$completed, $active] as $match) {
            $this->delete($this->url('matches.destroy', [$account, $edition, $match]))
                ->assertRedirect($this->index($account, $edition))->assertSessionHasNoErrors()
                ->assertSessionHas('status', __('app.festival_battle_pair_deleted'));
            $this->assertModelMissing($match);
        }
        $this->assertModelExists($automatic);
        $this->assertNotNull($round->refresh()->closed_at);
    }

    public function test_pair_deletion_rejects_unauthorized_foreign_and_automatic_matches(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        [$foreignAccount, $foreignEdition, $foreignCategory, $foreignOwner] = $this->festival();
        $manual = app(ManageManualFestivalBattles::class);
        $round = $manual->startRound($edition, $category, $owner);
        $a = $this->entry($category, 'Alpha');
        $b = $this->entry($category, 'Beta');
        $match = $manual->saveMatch($edition, $round, $owner, $a->id, $b->id);
        $automatic = FestivalBattleMatch::factory()->create([
            'account_id' => $account->id, 'festival_edition_id' => $edition->id,
            'festival_category_id' => $category->id, 'entry_a_id' => $a->id, 'entry_b_id' => $b->id,
        ]);
        $foreignMatch = FestivalBattleMatch::factory()->create([
            'account_id' => $foreignAccount->id, 'festival_edition_id' => $foreignEdition->id,
            'festival_category_id' => $foreignCategory->id,
            'entry_a_id' => $this->entry($foreignCategory, 'Foreign Alpha')->id,
            'entry_b_id' => $this->entry($foreignCategory, 'Foreign Beta')->id,
        ]);
        $deleteUrl = $this->url('matches.destroy', [$account, $edition, $match]);
        $this->actingAs($foreignOwner)->delete($deleteUrl)->assertForbidden();
        $this->actingAs($owner)->delete($this->url('matches.destroy', [$account, $edition, $foreignMatch]))->assertNotFound();
        $this->delete($this->url('matches.destroy', [$account, $edition, $automatic]))->assertNotFound();
        $edition->update(['manual_battle_control' => false]);
        $this->deleteJson($deleteUrl)->assertUnprocessable();
        $this->assertModelExists($match);
        $edition->update(['manual_battle_control' => true]);
        $this->delete($deleteUrl)->assertSessionHasNoErrors();
        $this->delete($deleteUrl)->assertNotFound();
        $this->assertModelExists($automatic);
        $this->assertModelExists($foreignMatch);
    }

    public function test_pair_form_marks_only_completed_participation_in_its_current_manual_round(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        $a = $this->entry($category, 'Already danced Alpha');
        $b = $this->entry($category, 'Already danced Beta');
        $c = $this->entry($category, 'Previous round Gamma');
        $d = $this->entry($category, 'Called Delta');
        $previousRound = FestivalBattleRound::factory()->create([
            'account_id' => $account->id, 'festival_edition_id' => $edition->id,
            'festival_category_id' => $category->id, 'number' => 1, 'closed_at' => now(),
        ]);
        $round = app(ManageManualFestivalBattles::class)->startRound($edition, $category, $owner);
        $attributes = [
            'account_id' => $account->id, 'festival_edition_id' => $edition->id,
            'festival_category_id' => $category->id, 'round' => $round->number,
            'entry_a_id' => $a->id, 'entry_b_id' => $b->id, 'status' => 'completed',
        ];
        FestivalBattleMatch::factory()->create([...$attributes, 'festival_battle_round_id' => $round->id, 'position' => 1]);
        FestivalBattleMatch::factory()->create([...$attributes, 'festival_battle_round_id' => $previousRound->id, 'round' => 1, 'entry_a_id' => $c->id, 'position' => 1]);
        FestivalBattleMatch::factory()->create([...$attributes, 'entry_a_id' => $d->id, 'position' => 1]);
        $called = FestivalBattleMatch::factory()->create([
            ...$attributes, 'festival_battle_round_id' => $round->id, 'position' => 2,
            'entry_a_id' => $c->id, 'entry_b_id' => $d->id, 'status' => 'ready',
        ]);

        $this->actingAs($owner);
        foreach ([$this->url('matches.create', [$account, $edition, $round]), $this->url('matches.edit', [$account, $edition, $called])] as $url) {
            $response = $this->get($url)->assertOk()
                ->assertViewHas('participatedEntryIds', fn ($ids): bool => $ids->sort()->values()->all() === [$a->id, $b->id])
                ->assertSee('data-battle-random-pair', false);
            $document = new \DOMDocument;
            @$document->loadHTML(mb_convert_encoding($response->getContent(), 'HTML-ENTITIES', 'UTF-8'));
            $xpath = new \DOMXPath($document);
            foreach ([$a, $b, $c, $d] as $entry) {
                $label = $xpath->query('//input[@name="entry_a_id" and @value="'.$entry->id.'"]/ancestor::label[1]')->item(0);
                $this->assertNotNull($label);
                $this->assertStringContainsString($entry->entry_name, $label->textContent);
                $this->assertStringContainsString(__($entry->is($a) || $entry->is($b) ? 'app.festival_battle_participated_in_round' : 'app.festival_battle_not_participated_in_round'), $label->textContent);
            }
            $isEditing = $url === $this->url('matches.edit', [$account, $edition, $called]);
            $this->assertSame($isEditing ? 1 : 0, $xpath->query('//input[@name="entry_a_id" and @value="'.$c->id.'" and @checked]')->length);
            $this->assertSame($isEditing ? 1 : 0, $xpath->query('//input[@name="entry_b_id" and @value="'.$d->id.'" and @checked]')->length);
        }

        $response = $this->withSession(['_old_input' => ['entry_a_id' => $a->id, 'entry_b_id' => $b->id]])
            ->get($this->url('matches.edit', [$account, $edition, $called]))->assertOk();
        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertSame(1, $xpath->query('//input[@name="entry_a_id" and @value="'.$a->id.'" and @checked]')->length);
        $this->assertSame(1, $xpath->query('//input[@name="entry_b_id" and @value="'.$b->id.'" and @checked]')->length);
        $this->assertSame(2, $xpath->query('//input[@type="radio" and @checked]')->length);
    }

    public function test_random_pair_is_disabled_with_fewer_than_two_unused_entries_but_manual_choices_remain_available(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        $a = $this->entry($category, 'Already danced Alpha');
        $b = $this->entry($category, 'Already danced Beta');
        $this->entry($category, 'Unused Gamma');
        $round = app(ManageManualFestivalBattles::class)->startRound($edition, $category, $owner);
        FestivalBattleMatch::factory()->create([
            'account_id' => $account->id, 'festival_edition_id' => $edition->id,
            'festival_category_id' => $category->id, 'festival_battle_round_id' => $round->id,
            'entry_a_id' => $a->id, 'entry_b_id' => $b->id, 'status' => 'completed',
        ]);
        $url = $this->url('matches.create', [$account, $edition, $round]);
        $this->actingAs($owner);

        foreach ([true, false] as $disabled) {
            if (! $disabled) {
                $this->entry($category, 'Unused Delta');
            }
            $response = $this->get($url)->assertOk();
            $document = new \DOMDocument;
            @$document->loadHTML($response->getContent());
            $xpath = new \DOMXPath($document);
            $button = $xpath->query('//button[@data-battle-random-pair]')->item(0);
            $this->assertNotNull($button);
            $this->assertSame($disabled, $button->hasAttribute('disabled'));
            $this->assertSame(2, $xpath->query('//input[@type="radio" and (@name="entry_a_id" or @name="entry_b_id") and @data-participated="true" and @value="'.$a->id.'" and not(@disabled)]')->length);
            $response->assertSee(__($disabled ? 'app.festival_battle_random_pair_unavailable' : 'app.festival_battle_random_pair_copy'));
        }
    }

    public function test_round_close_requires_confirmation_and_workspace_can_reopen_with_both_pairs_preserved(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        $a = $this->entry($category, 'Completed Alpha');
        $b = $this->entry($category, 'Completed Beta');
        $c = $this->entry($category, 'Unfinished Gamma');
        $d = $this->entry($category, 'Unfinished Delta');
        $manual = app(ManageManualFestivalBattles::class);
        $round = $manual->startRound($edition, $category, $owner);
        $completed = FestivalBattleMatch::factory()->create([
            'account_id' => $account->id, 'festival_edition_id' => $edition->id,
            'festival_category_id' => $category->id, 'festival_battle_round_id' => $round->id,
            'entry_a_id' => $a->id, 'entry_b_id' => $b->id, 'status' => 'completed',
            'winner_entry_id' => $a->id, 'position' => 1,
        ]);
        $unfinished = $manual->saveMatch($edition, $round, $owner, $c->id, $d->id);
        $this->actingAs($owner);
        $response = $this->get($this->index($account, $edition))->assertOk();
        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $closeUrl = $this->url('rounds.close', [$account, $edition, $round]);
        $this->assertSame(1, $xpath->query('//form[@action="'.$closeUrl.'" and @data-confirm-action]')->length);

        $this->post($closeUrl)->assertRedirect($this->index($account, $edition))->assertSessionHasNoErrors();
        $this->assertNotNull($round->refresh()->closed_at);
        $this->assertNull($edition->refresh()->active_battle_match_id);
        $reopenUrl = $this->url('rounds.reopen', [$account, $edition, $round]);
        $this->get($this->index($account, $edition))->assertOk()
            ->assertSee('action="'.$reopenUrl.'"', false)
            ->assertSee('data-battle-match="'.$completed->id.'"', false)
            ->assertSee('data-battle-match="'.$unfinished->id.'"', false);
        $this->post($reopenUrl)->assertRedirect($this->index($account, $edition))->assertSessionHasNoErrors();
        $this->assertNull($round->refresh()->closed_at);
        $this->assertSame($unfinished->id, $edition->refresh()->active_battle_match_id);
        $this->assertSame($a->id, $completed->refresh()->winner_entry_id);
        $this->get($this->index($account, $edition))->assertOk()->assertDontSee('action="'.$reopenUrl.'"', false);
    }

    public function test_round_reopen_rejects_unauthorized_and_foreign_rounds(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        [$foreignAccount, $foreignEdition, $foreignCategory, $foreignOwner] = $this->festival();
        $round = app(ManageManualFestivalBattles::class)->startRound($edition, $category, $owner);
        $foreignRound = app(ManageManualFestivalBattles::class)->startRound($foreignEdition, $foreignCategory, $foreignOwner);
        $round->update(['closed_at' => now()]);
        $this->actingAs($foreignOwner)->post($this->url('rounds.reopen', [$account, $edition, $round]))->assertForbidden();
        $this->actingAs($owner)->post($this->url('rounds.reopen', [$account, $edition, $foreignRound]))->assertNotFound();
        $this->assertNotNull($round->refresh()->closed_at);
    }

    public function test_manual_workspace_does_not_show_unplayed_automatic_bracket_slots(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        $a = $this->entry($category, 'Old bracket placeholder');
        $auto = FestivalBattleMatch::factory()->create(['account_id' => $account->id, 'festival_edition_id' => $edition->id, 'festival_category_id' => $category->id, 'entry_a_id' => $a->id, 'entry_b_id' => null, 'status' => 'completed', 'winner_entry_id' => $a->id, 'combined_percentage_a' => 100, 'combined_percentage_b' => 0, 'round' => 1, 'position' => 1]);
        $this->actingAs($owner)->get($this->index($account, $edition))->assertOk()->assertDontSee('data-battle-match="'.$auto->id.'"', false)
            ->assertDontSee('Old bracket placeholder')->assertSee(__('app.festival_battle_manual_empty'));
        $edition->update(['manual_battle_control' => false]);
        $response = $this->get($this->index($account, $edition))->assertOk()->assertSee('Old bracket placeholder')
            ->assertSee(__('app.festival_battle_bye_label'))->assertSee(__('app.festival_battle_bye_copy'))
            ->assertDontSee('data-battle-winner', false)
            ->assertDontSee(__('app.festival_battle_completed_label'))->assertDontSee(__('app.festival_battle_winner_badge'))
            ->assertDontSee(__('app.festival_battle_waiting'))->assertDontSee('100.0000%')->assertDontSee('0.0000%')
            ->assertDontSee(__('app.festival_battle_vote_progress', ['submitted' => 0, 'total' => 0]));
        $card = Str::between($response->getContent(), 'data-battle-match="'.$auto->id.'">', '</article>');
        $this->assertStringNotContainsString('data-lucide="trophy"', $card);
        $this->assertSame($a->id, $auto->refresh()->winner_entry_id);
    }

    public function test_manual_routes_reject_unauthorized_and_foreign_resources(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        [$foreignAccount, $foreignEdition, $foreignCategory, $foreignOwner] = $this->festival();
        $round = app(ManageManualFestivalBattles::class)->startRound($edition, $category, $owner);
        $foreignRound = app(ManageManualFestivalBattles::class)->startRound($foreignEdition, $foreignCategory, $foreignOwner);
        $this->actingAs($foreignOwner)->get($this->url('rounds.create', [$account, $edition, $category]))->assertForbidden();
        $this->post($this->url('rounds.store', [$account, $edition, $category]), ['is_final' => false])->assertForbidden();
        $this->actingAs($owner)->get($this->url('matches.create', [$account, $edition, $foreignRound]))->assertNotFound();
        $this->post($this->url('rounds.close', [$account, $edition, $foreignRound]))->assertNotFound();
        $this->get($this->url('rounds.create', [$account, $edition, $foreignCategory]))->assertNotFound();
        $this->postJson($this->url('matches.store', [$account, $edition, $round]), ['entry_a_id' => 1, 'entry_b_id' => 1])->assertUnprocessable();
        $this->assertNull($edition->refresh()->active_battle_match_id);
    }

    public function test_legacy_round_editor_only_reads_automatic_matches(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        $autoA = $this->entry($category, 'Automatic Alpha');
        $autoB = $this->entry($category, 'Automatic Beta');
        FestivalBattleMatch::factory()->create([
            'account_id' => $account->id, 'festival_edition_id' => $edition->id, 'festival_category_id' => $category->id,
            'entry_a_id' => $autoA->id, 'entry_b_id' => $autoB->id, 'status' => 'ready', 'round' => 1, 'position' => 1,
        ]);
        $manualA = $this->entry($category, 'Manual Alpha');
        $manualB = $this->entry($category, 'Manual Beta');
        $round = app(ManageManualFestivalBattles::class)->startRound($edition, $category, $owner);
        app(ManageManualFestivalBattles::class)->saveMatch($edition, $round, $owner, $manualA->id, $manualB->id);
        $url = route('dashboard.accounts.festivals.judging.battles.rounds.edit', [$account, $edition, $category, 1]);
        $this->actingAs($owner)->get($url)->assertNotFound();
        $edition->update(['manual_battle_control' => false, 'active_battle_match_id' => null]);
        $this->get($url)->assertOk()->assertSee('Automatic Alpha')->assertSee('Automatic Beta')
            ->assertDontSee('Manual Alpha')->assertDontSee('Manual Beta');
    }

    public function test_quick_add_returns_to_pair_selection_and_rejects_foreign_or_closed_round_before_creating_entry(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        $round = app(ManageManualFestivalBattles::class)->startRound($edition, $category, $owner);
        $url = $this->url('entries.store', [$account, $edition, $category]);
        $this->actingAs($owner)->post($url, ['name' => 'New Star', 'round_id' => $round->id])
            ->assertRedirect($this->url('matches.create', [$account, $edition, $round]))->assertSessionHasNoErrors();
        $entry = FestivalEntry::where('festival_category_id', $category->id)->where('entry_name', 'New Star')->sole();
        $this->assertSame('accepted', $entry->status->value);
        $this->assertTrue($entry->charges()->where('status', 'paid')->exists());
        $this->get($this->url('matches.create', [$account, $edition, $round]))->assertOk()->assertSee('New Star');
        [$otherAccount, $otherEdition, $otherCategory, $otherOwner] = $this->festival();
        $otherRound = app(ManageManualFestivalBattles::class)->startRound($otherEdition, $otherCategory, $otherOwner);
        $this->post($url, ['name' => 'Foreign Attempt', 'round_id' => $otherRound->id])->assertNotFound();
        $round->update(['closed_at' => now()]);
        $this->post($url, ['name' => 'Closed Attempt', 'round_id' => $round->id])->assertStatus(409);
        $this->assertDatabaseMissing('festival_entries', ['festival_category_id' => $category->id, 'entry_name' => 'Foreign Attempt']);
        $this->assertDatabaseMissing('festival_entries', ['festival_category_id' => $category->id, 'entry_name' => 'Closed Attempt']);
    }

    public function test_quick_add_is_accessible_from_battle_index_in_both_modes_without_a_round(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        $create = route('dashboard.accounts.festivals.judging.battles.participants.create', [$account, $edition]);
        $store = route('dashboard.accounts.festivals.judging.battles.participants.store', [$account, $edition]);
        $this->actingAs($owner);

        foreach ([true, false] as $manual) {
            $edition->update(['manual_battle_control' => $manual]);
            $this->get($this->index($account, $edition))->assertOk()->assertSee('href="'.$create.'"', false)
                ->assertSee(__('app.festival_battle_quick_add'));
            $this->get($create)->assertOk()->assertSee($category->name)->assertSee('name="name"', false)
                ->assertSee('action="'.$store.'"', false);
            $name = $manual ? 'Manual newcomer' : 'Automatic newcomer';
            $this->post($store, ['name' => $name, 'category_id' => $category->id])
                ->assertRedirect($this->index($account, $edition))->assertSessionHasNoErrors();
            $entry = FestivalEntry::where('festival_category_id', $category->id)->where('entry_name', $name)->sole();
            $this->assertSame('accepted', $entry->status->value);
            $this->assertTrue($entry->charges()->where('status', 'paid')->exists());
        }

        $this->assertFalse(FestivalBattleRound::where('festival_edition_id', $edition->id)->exists());
        $this->assertNull($edition->refresh()->active_battle_match_id);
    }

    public function test_quick_add_from_index_validates_input_and_rejects_unauthorized_or_unavailable_categories(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        [$foreignAccount, $foreignEdition, $foreignCategory, $foreignOwner] = $this->festival();
        $create = route('dashboard.accounts.festivals.judging.battles.participants.create', [$account, $edition]);
        $store = route('dashboard.accounts.festivals.judging.battles.participants.store', [$account, $edition]);
        $this->actingAs($foreignOwner)->get($create)->assertForbidden();
        $this->post($store, ['name' => 'Rejected', 'category_id' => $category->id])->assertForbidden();
        $this->actingAs($owner)->postJson($store, [])->assertUnprocessable()->assertJsonValidationErrors(['name', 'category_id']);
        $this->post($store, ['name' => 'Rejected', 'category_id' => $foreignCategory->id])->assertNotFound();
        $category->update(['is_active' => false]);
        $this->get($create)->assertOk()->assertSee(__('app.festival_battle_categories_empty'))->assertDontSee('name="name"', false);
        $this->post($store, ['name' => 'Rejected', 'category_id' => $category->id])->assertNotFound();
        $category->update(['is_active' => true, 'competition_format' => 'scored']);
        $this->post($store, ['name' => 'Rejected', 'category_id' => $category->id])->assertNotFound();
        $this->assertDatabaseMissing('festival_entries', ['festival_edition_id' => $edition->id, 'entry_name' => 'Rejected']);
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

    private function index(Account $account, FestivalEdition $edition): string
    {
        return route('dashboard.accounts.festivals.judging.battles.index', [$account, $edition]);
    }

    private function url(string $suffix, array $parameters): string
    {
        return route('dashboard.accounts.festivals.judging.battles.manual.'.$suffix, $parameters);
    }
}
