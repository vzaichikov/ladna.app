<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\FestivalBattleMatch;
use App\Models\FestivalCategory;
use App\Models\FestivalEdition;
use App\Models\FestivalEntry;
use App\Models\FestivalJudgeAssignment;
use App\Models\FestivalPortalUser;
use App\Models\FestivalSeries;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class FestivalBattleVotingLiveTest extends TestCase
{
    use DatabaseTransactions;

    public function test_staff_judge_fragment_tracks_current_pair_and_waiting_state(): void
    {
        [$account, $edition, $category, $judge, $assignment] = $this->festival();
        $first = $this->match($category, 1, 'First dancer');
        $second = $this->match($category, 2, 'Second dancer');
        $url = route('dashboard.accounts.festivals.judging.battle-votes.index', [$account, $edition, 'fragment' => 1]);
        $edition->update(['manual_battle_control' => true, 'active_battle_match_id' => $first->id]);

        $this->actingAs($judge)->get($url)->assertOk()
            ->assertSee('data-festival-battle-voting', false)
            ->assertSee('First dancer')->assertDontSee('Second dancer')->assertDontSee('<html', false);

        $edition->update(['active_battle_match_id' => $second->id]);
        $this->get($url)->assertOk()->assertSee('Second dancer')->assertDontSee('First dancer');
        $edition->update(['active_battle_match_id' => null]);
        $this->get($url)->assertOk()->assertSee(__('app.festival_battle_live_waiting'))
            ->assertDontSee('data-battle-vote-form', false);
        $assignment->update(['is_active' => false]);
        $this->get($url)->assertNotFound();
    }

    public function test_guest_judge_fragment_is_scoped_to_assigned_categories(): void
    {
        [$account, $edition, $category] = $this->festival();
        $judge = FestivalPortalUser::factory()->for($account)->judge()->create();
        $assignment = FestivalJudgeAssignment::factory()->for($edition)->create([
            'account_id' => $account->id,
            'user_id' => null,
            'festival_portal_user_id' => $judge->id,
        ]);
        $assignment->categories()->attach($category->id, ['account_id' => $account->id]);
        $match = $this->match($category, 1, 'Assigned dancer');
        $otherCategory = FestivalCategory::factory()->for($edition)->create(['account_id' => $account->id, 'competition_format' => 'knockout']);
        $other = $this->match($otherCategory, 1, 'Other category dancer');
        $edition->update(['manual_battle_control' => true, 'active_battle_match_id' => $match->id]);
        $url = route('festival.portal.battle-votes.index', [$account->slug, $edition->slug, 'fragment' => 1]);

        $this->actingAs($judge, 'festival')->get($url)->assertOk()
            ->assertSee('Assigned dancer')->assertDontSee('Other category dancer')->assertDontSee('<html', false);
        $edition->update(['active_battle_match_id' => $other->id]);
        $this->get($url)->assertOk()->assertDontSee('data-battle-vote-form', false)->assertDontSee('Other category dancer');
        $assignment->update(['is_active' => false]);
        $this->get($url)->assertNotFound();
    }

    public function test_automatic_mode_keeps_all_ready_matches_and_full_page_refresh_target(): void
    {
        [$account, $edition, $category, $judge] = $this->festival();
        $this->match($category, 1, 'First dancer');
        $this->match($category, 2, 'Second dancer');
        $url = route('dashboard.accounts.festivals.judging.battle-votes.index', [$account, $edition]);

        $this->actingAs($judge)->get($url)->assertOk()
            ->assertSee('First dancer')->assertSee('Second dancer')
            ->assertSee('data-refresh-url=', false)->assertSee('fragment=1', false);
    }

    /** @return array{Account, FestivalEdition, FestivalCategory, User, FestivalJudgeAssignment} */
    private function festival(): array
    {
        $account = Account::factory()->create(['enable_festivals' => true, 'default_language' => 'en']);
        $judge = User::factory()->create();
        $account->addOwner($judge);
        $series = FestivalSeries::factory()->for($account)->create();
        $edition = FestivalEdition::factory()->published()->for($series)->create(['account_id' => $account->id]);
        $category = FestivalCategory::factory()->for($edition)->create(['account_id' => $account->id, 'competition_format' => 'knockout']);
        $assignment = FestivalJudgeAssignment::factory()->for($edition)->for($judge)->create(['account_id' => $account->id]);
        $assignment->categories()->attach($category->id, ['account_id' => $account->id]);

        return [$account, $edition, $category, $judge, $assignment];
    }

    private function match(FestivalCategory $category, int $position, string $label): FestivalBattleMatch
    {
        $entries = collect([' A', ' B'])->map(fn (string $suffix): FestivalEntry => FestivalEntry::factory()->create([
            'account_id' => $category->account_id,
            'festival_edition_id' => $category->festival_edition_id,
            'festival_category_id' => $category->id,
            'entry_name' => $label.$suffix,
            'status' => 'accepted',
        ]));

        return FestivalBattleMatch::query()->create([
            'account_id' => $category->account_id,
            'festival_edition_id' => $category->festival_edition_id,
            'festival_category_id' => $category->id,
            'round' => 1,
            'position' => $position,
            'entry_a_id' => $entries[0]->id,
            'entry_b_id' => $entries[1]->id,
            'status' => 'ready',
        ]);
    }
}
