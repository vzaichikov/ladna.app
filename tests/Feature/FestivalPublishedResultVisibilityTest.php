<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\FestivalCategory;
use App\Models\FestivalEdition;
use App\Models\FestivalEntry;
use App\Models\FestivalJudgeAssignment;
use App\Models\FestivalNomination;
use App\Models\FestivalParticipant;
use App\Models\FestivalPortalUser;
use App\Models\FestivalResult;
use App\Models\FestivalRubric;
use App\Models\FestivalScoreSheet;
use App\Models\FestivalSeries;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FestivalPublishedResultVisibilityTest extends TestCase
{
    use DatabaseTransactions;

    #[DataProvider('publicTemplates')]
    public function test_public_results_show_category_podium_and_published_nomination_recipients_without_private_details(string $template): void
    {
        [$account, $edition, $category] = $this->festival($template);
        $winner = $this->entry($category, 'WINNING-PERFORMANCE', 'Public Winner');
        $tiedWinner = $this->entry($category, 'TIED-PERFORMANCE', 'Tied Winner');
        $third = $this->entry($category, 'THIRD-PERFORMANCE', 'Bronze Winner');
        $nonWinner = $this->entry($category, 'PRIVATE-FOURTH-PERFORMANCE', 'Nomination Recipient');
        $unpublished = $this->entry($category, 'UNPUBLISHED-PERFORMANCE', 'Unpublished Recipient');
        foreach ([[$winner, 1], [$tiedWinner, 1], [$third, 3], [$nonWinner, 4]] as [$entry, $rank]) {
            $this->publish($entry, $rank);
        }
        $this->sheet($winner, 'SECRET-SHEET-COMMENT', 'SECRET-CRITERION-COMMENT');
        $winner->penalties()->create(['account_id' => $account->id, 'points' => 0.75, 'reason' => 'SECRET-PENALTY-REASON']);
        $award = $this->nomination($edition, 'PUBLIC-NOMINATION', $nonWinner);
        $award->participants()->attach($unpublished->participants->sole()->id, ['account_id' => $account->id]);
        $this->nomination($edition, 'INACTIVE-NOMINATION', $winner)->update(['is_active' => false]);
        $otherEdition = FestivalEdition::factory()->published()->for($edition->series)->create(['account_id' => $account->id]);
        $this->nomination($otherEdition, 'OTHER-EDITION-NOMINATION', $winner);
        $secondCategory = FestivalCategory::factory()->for($edition)->create(['account_id' => $account->id, 'name' => 'SECOND-PUBLISHED-CATEGORY']);
        $secondWinner = $this->entry($secondCategory, 'SECOND-CATEGORY-PERFORMANCE', 'Second Category Winner');
        $this->publish($secondWinner);

        $response = $this->get(route('public.festivals.show', [$account->slug, $edition->slug]))->assertOk()
            ->assertSee('data-festival-public-results', false)
            ->assertSee($category->name)->assertSee($secondCategory->name)
            ->assertSee('WINNING-PERFORMANCE')->assertSee('TIED-PERFORMANCE')->assertSee('THIRD-PERFORMANCE')
            ->assertSee('SECOND-CATEGORY-PERFORMANCE')->assertSee('PUBLIC-NOMINATION')->assertSee('PRIVATE-FOURTH-PERFORMANCE');
        foreach (['Public Winner', 'Tied Winner', 'Bronze Winner', 'Second Category Winner', 'Nomination Recipient', '87.4321', 'SECRET-SHEET-COMMENT', 'SECRET-CRITERION-COMMENT', 'SECRET-PENALTY-REASON', 'UNPUBLISHED-PERFORMANCE', 'Unpublished Recipient', 'INACTIVE-NOMINATION', 'OTHER-EDITION-NOMINATION', 'PRIVATE-CRITERION'] as $privateText) {
            $response->assertDontSee($privateText);
        }
    }

    #[DataProvider('publicTemplates')]
    public function test_unpublished_results_and_nomination_recipients_are_not_public(string $template): void
    {
        [$account, $edition, $category] = $this->festival($template);
        $entry = $this->entry($category, 'UNPUBLISHED-PERFORMANCE', 'Unpublished Performer');
        $this->publish($entry)->update(['published_at' => null]);
        $this->nomination($edition, 'UNPUBLISHED-AWARD', $entry);

        $this->get(route('public.festivals.show', [$account->slug, $edition->slug]))->assertOk()
            ->assertDontSee('data-festival-public-results', false)
            ->assertDontSee('Unpublished Performer')->assertDontSee('UNPUBLISHED-AWARD')->assertDontSee('87.4321');
    }

    public function test_own_published_results_include_complete_feedback_and_penalties_at_the_top(): void
    {
        [$account, $edition, $category] = $this->festival();
        $entry = $this->entry($category, 'OWN-PERFORMANCE', 'Own Performer');
        $this->publish($entry);
        $sheet = $this->sheet($entry, 'OWN-OVERALL-FEEDBACK', 'OWN-CRITERION-FEEDBACK');
        $penalties = $sheet->rubric->sections()->create(['account_id' => $account->id, 'name' => 'Timing', 'contribution' => 'deduction']);
        $timing = $penalties->criteria()->create(['account_id' => $account->id, 'name' => 'Time limit', 'max_score' => 5]);
        $penalties->criteria()->create(['account_id' => $account->id, 'name' => 'No penalty', 'max_score' => 5]);
        $sheet->scores()->create(['account_id' => $account->id, 'festival_rubric_criterion_id' => $timing->id, 'score' => '1.2500']);
        $entry->penalties()->create(['account_id' => $account->id, 'points' => 0.75, 'reason' => 'OWN-PENALTY-REASON']);
        $this->nomination($edition, 'OWN-SPECIAL-AWARD', $entry);
        $other = $this->entry($category, 'OTHER-PERFORMANCE', 'Other Performer');
        $this->publish($other);
        $this->sheet($other, 'OTHER-OVERALL-FEEDBACK', 'OTHER-CRITERION-FEEDBACK');
        $this->nomination($edition, 'OTHER-SPECIAL-AWARD', $other);

        $this->actingAs($entry->portalUser, 'festival')
            ->get(route('festival.portal.entries.show', [$account->slug, $entry]))->assertOk()
            ->assertSee('data-festival-personal-results', false)
            ->assertSeeInOrder(['data-festival-personal-results', __('app.festival_registration_progress')], false)
            ->assertSee('87.4')->assertSee('PRIVATE-CRITERION')->assertSee('8.3')
            ->assertSee('Штрафи')->assertSee('Додаткові штрафи')
            ->assertSee('−1.3')->assertSee('−0.8')->assertSee('0.0')
            ->assertDontSee('−8.3')->assertDontSee('−0.0')
            ->assertDontSee('Віднімає бали')->assertDontSee('Відрахування за критеріями')
            ->assertDontSee('87.4321')->assertDontSee('8.2500')->assertDontSee('0.0000')
            ->assertSee(__('app.festival_judge_total'))->assertSee(__('app.festival_criterion_feedback'))
            ->assertSee('OWN-OVERALL-FEEDBACK')->assertSee('OWN-CRITERION-FEEDBACK')
            ->assertSee('OWN-PENALTY-REASON')->assertSee('OWN-SPECIAL-AWARD')
            ->assertDontSee('OTHER-OVERALL-FEEDBACK')->assertDontSee('OTHER-CRITERION-FEEDBACK')->assertDontSee('OTHER-SPECIAL-AWARD');

        $this->assertSame('87.4321', $entry->result()->sole()->total_score);
        $this->assertSame('8.2500', $entry->scoreSheets()->sole()->total_score);
    }

    public function test_private_judging_details_remain_hidden_until_the_entry_result_is_published(): void
    {
        [$account, $edition, $category] = $this->festival();
        $entry = $this->entry($category, 'PENDING-PERFORMANCE', 'Pending Performer');
        $this->sheet($entry, 'PENDING-OVERALL-FEEDBACK', 'PENDING-CRITERION-FEEDBACK');
        $entry->penalties()->create(['account_id' => $account->id, 'points' => 0.75, 'reason' => 'PENDING-PENALTY-REASON']);
        $this->nomination($edition, 'PENDING-SPECIAL-AWARD', $entry);

        $this->actingAs($entry->portalUser, 'festival')
            ->get(route('festival.portal.entries.show', [$account->slug, $entry]))->assertOk()
            ->assertDontSee('PENDING-OVERALL-FEEDBACK')->assertDontSee('PENDING-CRITERION-FEEDBACK')
            ->assertDontSee('PRIVATE-CRITERION')->assertDontSee('PENDING-PENALTY-REASON')->assertDontSee('PENDING-SPECIAL-AWARD');
    }

    public function test_other_portal_users_cannot_open_private_results_even_in_the_same_account(): void
    {
        [$account, , $category] = $this->festival();
        $entry = $this->entry($category, 'PRIVATE-PERFORMANCE', 'Private Performer');
        $this->publish($entry);
        $sameAccountUser = FestivalPortalUser::factory()->create(['account_id' => $account->id]);
        $otherAccountUser = FestivalPortalUser::factory()->create();
        foreach ([$sameAccountUser, $otherAccountUser] as $unauthorized) {
            $this->actingAs($unauthorized, 'festival')
                ->get(route('festival.portal.entries.show', [$account->slug, $entry]))->assertNotFound();
        }
    }

    public function test_private_results_exclude_inactive_judges_and_obsolete_rubrics(): void
    {
        [$account, , $category] = $this->festival();
        $entry = $this->entry($category, 'CURRENT-PERFORMANCE', 'Current Performer');
        $this->publish($entry);
        $current = $this->sheet($entry, 'CURRENT-JUDGE-COMMENT', 'CURRENT-CRITERION-COMMENT');
        $inactive = $this->sheet($entry, 'INACTIVE-JUDGE-COMMENT', 'INACTIVE-CRITERION-COMMENT', $current->rubric);
        $inactive->assignment->update(['is_active' => false]);
        $obsolete = $this->sheet($entry, 'OBSOLETE-JUDGE-COMMENT', 'OBSOLETE-CRITERION-COMMENT');
        $obsolete->rubric->update(['is_active' => false]);

        $this->actingAs($entry->portalUser, 'festival')
            ->get(route('festival.portal.entries.show', [$account->slug, $entry]))->assertOk()
            ->assertSee('CURRENT-JUDGE-COMMENT')->assertSee('CURRENT-CRITERION-COMMENT')
            ->assertDontSee('INACTIVE-JUDGE-COMMENT')->assertDontSee('INACTIVE-CRITERION-COMMENT')
            ->assertDontSee('OBSOLETE-JUDGE-COMMENT')->assertDontSee('OBSOLETE-CRITERION-COMMENT');
    }

    public function test_cabinet_lists_all_own_published_performances_without_other_users_results(): void
    {
        [$account, $edition, $category] = $this->festival();
        $first = $this->entry($category, 'OWN-FIRST-PERFORMANCE', 'Own Performer');
        $secondEdition = FestivalEdition::factory()->published()->for($edition->series)->create(['account_id' => $account->id]);
        $secondCategory = FestivalCategory::factory()->for($secondEdition)->create(['account_id' => $account->id]);
        $second = $this->entry($secondCategory, 'OWN-SECOND-PERFORMANCE', 'Own Second Performer', $first->portalUser);
        $other = $this->entry($category, 'FOREIGN-PERFORMANCE', 'Foreign Performer');
        foreach ([$first, $second, $other] as $entry) {
            $this->publish($entry);
        }
        foreach (['festival.portal.dashboard', 'festival.portal.entries.index'] as $route) {
            $this->actingAs($first->portalUser, 'festival')->get(route($route, $account->slug))->assertOk()
                ->assertSee('data-festival-my-results', false)
                ->assertSee('OWN-FIRST-PERFORMANCE')->assertSee('OWN-SECOND-PERFORMANCE')
                ->assertSee(route('festival.portal.entries.show', [$account->slug, $first]), false)
                ->assertSee(route('festival.portal.entries.show', [$account->slug, $second]), false)
                ->assertDontSee('FOREIGN-PERFORMANCE')->assertDontSee('Foreign Performer');
        }
    }

    public static function publicTemplates(): array
    {
        return ['general' => ['general'], 'velvet' => ['velvet_night']];
    }

    /** @return array{Account, FestivalEdition, FestivalCategory} */
    private function festival(string $template = 'general'): array
    {
        $account = Account::factory()->create(['enable_festivals' => true, 'default_language' => 'en', 'allowed_festival_landing_templates' => ['general', 'velvet_night']]);
        $series = FestivalSeries::factory()->for($account)->create();
        $edition = FestivalEdition::factory()->published()->for($series)->create(['account_id' => $account->id, 'landing_template' => $template]);
        $category = FestivalCategory::factory()->for($edition)->create(['account_id' => $account->id]);

        return [$account, $edition, $category];
    }

    private function entry(FestivalCategory $category, string $name, string $performer, ?FestivalPortalUser $portalUser = null): FestivalEntry
    {
        $portalUser ??= FestivalPortalUser::factory()->create(['account_id' => $category->account_id]);
        $entry = FestivalEntry::factory()->for($category)->create(['account_id' => $category->account_id, 'festival_edition_id' => $category->festival_edition_id, 'festival_portal_user_id' => $portalUser->id, 'entry_name' => $name, 'status' => 'accepted']);
        $participant = FestivalParticipant::factory()->create(['account_id' => $category->account_id, 'festival_portal_user_id' => $portalUser->id, 'first_name' => $performer, 'last_name' => '']);
        $entry->participants()->attach($participant->id, ['account_id' => $category->account_id]);

        return $entry;
    }

    private function publish(FestivalEntry $entry, int $rank = 1): FestivalResult
    {
        return $entry->result()->create(['account_id' => $entry->account_id, 'festival_edition_id' => $entry->festival_edition_id, 'rank' => $rank, 'medal' => $rank === 1 ? 'gold' : null, 'total_score' => '87.4321', 'publication_details' => ['award_total' => '88.1821', 'rubric_deductions' => '0.0000', 'ad_hoc_penalties' => '0.7500'], 'published_at' => now()]);
    }

    private function nomination(FestivalEdition $edition, string $name, FestivalEntry $entry): FestivalNomination
    {
        $nomination = FestivalNomination::factory()->for($edition)->create(['account_id' => $edition->account_id, 'name' => $name, 'is_active' => true]);
        $nomination->participants()->attach($entry->participants->sole()->id, ['account_id' => $edition->account_id]);

        return $nomination;
    }

    private function sheet(FestivalEntry $entry, string $comments, string $criterionComment, ?FestivalRubric $rubric = null): FestivalScoreSheet
    {
        $rubric ??= FestivalRubric::factory()->create(['account_id' => $entry->account_id, 'festival_edition_id' => $entry->festival_edition_id, 'festival_category_id' => $entry->festival_category_id]);
        $section = $rubric->sections()->first() ?? $rubric->sections()->create(['account_id' => $entry->account_id, 'name' => 'PRIVATE-SECTION', 'contribution' => 'award']);
        $criterion = $section->criteria()->first() ?? $section->criteria()->create(['account_id' => $entry->account_id, 'name' => 'PRIVATE-CRITERION', 'max_score' => 10, 'weight' => 1]);
        $assignment = FestivalJudgeAssignment::factory()->create(['account_id' => $entry->account_id, 'festival_edition_id' => $entry->festival_edition_id]);
        $assignment->categories()->attach($entry->festival_category_id, ['account_id' => $entry->account_id]);
        $sheet = $entry->scoreSheets()->create(['account_id' => $entry->account_id, 'festival_judge_assignment_id' => $assignment->id, 'festival_rubric_id' => $rubric->id, 'status' => 'submitted', 'total_score' => '8.2500', 'comments' => $comments, 'submitted_at' => now()]);
        $sheet->scores()->create(['account_id' => $entry->account_id, 'festival_rubric_criterion_id' => $criterion->id, 'score' => '8.2500', 'comment' => $criterionComment]);

        return $sheet;
    }
}
