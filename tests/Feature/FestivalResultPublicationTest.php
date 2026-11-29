<?php

namespace Tests\Feature;

use App\Actions\Festivals\SaveFestivalPenalty;
use App\Actions\Festivals\SaveFestivalScoreSheet;
use App\Enums\AccountRole;
use App\Enums\StudioPermission;
use App\Models\Account;
use App\Models\FestivalActivityLog;
use App\Models\FestivalCategory;
use App\Models\FestivalEdition;
use App\Models\FestivalEntry;
use App\Models\FestivalJudgeAssignment;
use App\Models\FestivalPortalUser;
use App\Models\FestivalResult;
use App\Models\FestivalRubric;
use App\Models\FestivalRubricCriterion;
use App\Models\FestivalScoreSheet;
use App\Models\FestivalSeries;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FestivalResultPublicationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_owner_publishes_current_results_and_repeat_click_is_harmless(): void
    {
        [$account, $edition, $owner] = $this->festival();
        [$category, $sheet] = $this->scoredCategory($edition);
        $sheet->entry->penalties()->create(['account_id' => $account->id, 'points' => 1.5, 'reason' => 'Timing']);
        $show = route('dashboard.accounts.festivals.judging.results.show', [$account, $edition, $category]);

        $this->actingAs($owner, 'web')->get($show)->assertOk()->assertSee('data-publish-results', false);
        $this->post($show.'/publish', ['total_score' => 999, 'rank' => 99])->assertRedirect($show)->assertSessionHasNoErrors();
        $result = $sheet->entry->result()->sole();
        $this->assertSame('7.0000', $result->total_score);
        $this->assertSame(1, $result->rank);
        $this->assertSame('gold', $result->medal);
        $this->assertNotNull($result->published_at);
        $this->assertDatabaseHas('festival_activity_logs', ['action' => 'results.published', 'subject_id' => $category->id, 'actor_user_id' => $owner->id]);
        $this->get($show.'?fragment=1')->assertOk()->assertSee(__('app.festival_results_published'));

        $this->travel(1)->minutes();
        $this->post($show.'/publish')->assertRedirect($show)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('festival_results', 1);
        $this->assertEquals($result->published_at, $result->fresh()->published_at);
        $this->assertSame(1, FestivalActivityLog::query()->where('festival_edition_id', $edition->id)->where('action', 'results.published')->count());
    }

    public function test_publication_unlocks_own_cabinet_and_keeps_judge_comments_private(): void
    {
        [$account, $edition, $owner] = $this->festival();
        [$category, $sheet] = $this->scoredCategory($edition);
        $entry = $sheet->entry;
        $portalUrl = route('festival.portal.entries.show', [$account->slug, $entry]);
        $publicUrl = route('public.festivals.show', [$account->slug, $edition->slug]);
        $this->actingAs($entry->portalUser, 'festival')->get($portalUrl)->assertOk()->assertSee(__('app.festival_results_pending'))->assertDontSee('PRIVATE-JUDGE-COMMENT');

        $this->actingAs($owner, 'web')->post(route('dashboard.accounts.festivals.judging.results.publish', [$account, $edition, $category]))->assertSessionHasNoErrors();
        $this->actingAs($entry->portalUser, 'festival')->get($portalUrl)->assertOk()->assertDontSee(__('app.festival_results_pending'))->assertSee('PRIVATE-JUDGE-COMMENT')->assertSee('8.5')->assertDontSee('8.5000');
        $this->get($publicUrl)->assertOk()->assertDontSee('8.5000')->assertDontSee('PRIVATE-JUDGE-COMMENT');
    }

    public function test_publish_all_includes_ready_categories_beyond_filters_and_reports_incomplete_categories(): void
    {
        [$account, $edition, $owner] = $this->festival();
        [$first] = $this->scoredCategory($edition);
        [$second] = $this->scoredCategory($edition);
        [$incomplete, $sheet] = $this->scoredCategory($edition);
        $sheet->scores()->delete();
        [$missingRubric, $otherSheet] = $this->scoredCategory($edition);
        $otherSheet->rubric->update(['is_active' => false]);
        [$battle] = $this->scoredCategory($edition);
        $battle->update(['competition_format' => 'knockout']);
        $index = route('dashboard.accounts.festivals.judging.results.index', [$account, $edition]);

        $this->actingAs($owner, 'web')->get($index.'?q=nonexistent')->assertOk()->assertSee('data-publish-all-results', false);
        $this->post($index.'/publish-all?q=nonexistent&page=99')->assertRedirect($index)->assertSessionHasNoErrors()
            ->assertSessionHas('status', fn (string $message): bool => str_contains($message, $incomplete->name) && str_contains($message, $missingRubric->name));
        $this->assertDatabaseCount('festival_results', 2);
        $this->assertEqualsCanonicalizing([$first->id, $second->id], FestivalResult::with('entry')->get()->pluck('entry.festival_category_id')->all());
        $this->post($index.'/publish-all')->assertSessionHasNoErrors();
        $this->assertDatabaseCount('festival_results', 2);
    }

    #[DataProvider('incompleteCategories')]
    public function test_incomplete_categories_cannot_be_published(string $reason): void
    {
        [$account, $edition, $owner] = $this->festival();
        [$category, $sheet] = $this->scoredCategory($edition);
        match ($reason) {
            'scores' => $sheet->scores()->delete(),
            'rubric' => $sheet->rubric->update(['is_active' => false]),
            'judge' => $sheet->assignment->update(['is_active' => false]),
            'entries' => $sheet->entry->update(['status' => 'withdrawn']),
            'minimum' => $category->update(['minimum_entries_to_run' => 2]),
        };
        $this->actingAs($owner, 'web')->postJson(route('dashboard.accounts.festivals.judging.results.publish', [$account, $edition, $category]))->assertUnprocessable()->assertJsonValidationErrors('results');
        $this->assertDatabaseCount('festival_results', 0);
    }

    public static function incompleteCategories(): array
    {
        return array_map(fn (string $reason): array => [$reason], ['scores', 'rubric', 'judge', 'entries', 'minimum']);
    }

    public function test_tied_scores_keep_the_current_shared_rank(): void
    {
        [$account, $edition, $owner] = $this->festival();
        [$category, $sheet, $criterion] = $this->scoredCategory($edition);
        foreach ([8.5, 7] as $mark) {
            $entry = FestivalEntry::factory()->for($category)->create(['account_id' => $edition->account_id, 'festival_edition_id' => $edition->id, 'festival_portal_user_id' => FestivalPortalUser::factory()->create(['account_id' => $edition->account_id])->id, 'status' => 'accepted']);
            $otherSheet = $sheet->replicate();
            $otherSheet->festival_entry_id = $entry->id;
            $otherSheet->save();
            $otherSheet->scores()->create(['account_id' => $account->id, 'festival_rubric_criterion_id' => $criterion->id, 'score' => $mark]);
        }
        $this->actingAs($owner, 'web')->post(route('dashboard.accounts.festivals.judging.results.publish', [$account, $edition, $category]))->assertSessionHasNoErrors();
        $this->assertSame([1, 1, 3], FestivalResult::orderBy('festival_entry_id')->pluck('rank')->all());
    }

    public function test_head_judge_can_only_publish_assigned_categories_including_bulk(): void
    {
        [$account, $edition] = $this->festival();
        [$category, $sheet] = $this->scoredCategory($edition);
        [$other] = $this->scoredCategory($edition);
        $judge = $sheet->assignment->user;
        $account->users()->attach($judge->id, ['role' => AccountRole::Trainer->value, 'permissions' => [StudioPermission::JudgeFestivals->value]]);
        $sheet->assignment->update(['is_head_judge' => true]);
        $this->actingAs($judge)->post(route('dashboard.accounts.festivals.judging.results.publish', [$account, $edition, $other]))->assertForbidden();
        $this->post(route('dashboard.accounts.festivals.judging.results.publish-all', [$account, $edition]))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('festival_results', 1);
        $this->assertDatabaseHas('festival_results', ['festival_entry_id' => $sheet->festival_entry_id]);
        $sheet->assignment->update(['is_active' => false]);
        $this->post(route('dashboard.accounts.festivals.judging.results.publish', [$account, $edition, $category]))->assertForbidden();
    }

    public function test_manager_without_result_edit_access_cannot_publish(): void
    {
        [$account, $edition] = $this->festival();
        [$category] = $this->scoredCategory($edition);
        $manager = User::factory()->create();
        $account->users()->attach($manager->id, ['role' => AccountRole::Admin->value, 'permissions' => [StudioPermission::ManageFestivals->value]]);
        $this->actingAs($manager)->get(route('dashboard.accounts.festivals.judging.results.show', [$account, $edition, $category]))->assertOk()->assertDontSee('data-publish-results', false);
        $this->post(route('dashboard.accounts.festivals.judging.results.publish', [$account, $edition, $category]))->assertForbidden();
        $this->post(route('dashboard.accounts.festivals.judging.results.publish-all', [$account, $edition]))->assertForbidden();
        $this->assertDatabaseCount('festival_results', 0);
    }

    public function test_cross_account_and_cross_edition_publication_are_rejected(): void
    {
        [$account, $edition, $owner] = $this->festival();
        [, $otherEdition] = $this->festival();
        [$otherCategory] = $this->scoredCategory($otherEdition);
        $this->actingAs($owner, 'web')->post(route('dashboard.accounts.festivals.judging.results.publish', [$account, $edition, $otherCategory]))->assertNotFound();
        $this->post(route('dashboard.accounts.festivals.judging.results.publish-all', [$account, $otherEdition]))->assertNotFound();
        $this->assertDatabaseCount('festival_results', 0);
    }

    public function test_score_and_penalty_changes_require_republication(): void
    {
        [$account, $edition, $owner] = $this->festival();
        [$category, $sheet, $criterion] = $this->scoredCategory($edition);
        $url = route('dashboard.accounts.festivals.judging.results.publish', [$account, $edition, $category]);
        $this->actingAs($owner, 'web')->post($url)->assertSessionHasNoErrors();
        app(SaveFestivalScoreSheet::class)->execute($sheet, $sheet->assignment, ['scores' => [['criterion_id' => $criterion->id, 'score' => 9]]], $owner);
        $this->assertDatabaseCount('festival_results', 0);
        $this->post($url)->assertSessionHasNoErrors();
        $this->assertSame('9.0000', $sheet->entry->result()->sole()->total_score);
        $penalty = app(SaveFestivalPenalty::class)->execute($sheet->entry, null, ['points' => 2, 'reason' => 'Timing'], $owner);
        $this->assertDatabaseCount('festival_results', 0);
        $this->post($url)->assertSessionHasNoErrors();
        $this->assertSame('7.0000', $sheet->entry->result()->sole()->total_score);
        app(SaveFestivalPenalty::class)->delete($penalty, $owner);
        $this->assertDatabaseCount('festival_results', 0);
    }

    public function test_owner_judge_assignment_does_not_limit_publication_to_assigned_categories(): void
    {
        [$account, $edition, $owner] = $this->festival();
        [$first, $sheet] = $this->scoredCategory($edition);
        [$second] = $this->scoredCategory($edition);
        $sheet->assignment->update(['user_id' => $owner->id, 'is_head_judge' => true]);
        $index = route('dashboard.accounts.festivals.judging.results.index', [$account, $edition]);
        $this->actingAs($owner, 'web')->get($index)->assertOk()->assertSee($second->name);
        $this->post(route('dashboard.accounts.festivals.judging.results.publish', [$account, $edition, $second]))->assertSessionHasNoErrors()->assertRedirect();
        $this->post($index.'/publish-all')->assertSessionHasNoErrors();
        $this->assertDatabaseCount('festival_results', 2);
    }

    public function test_judge_activation_edit_invalidates_results_without_category_changes(): void
    {
        [$account, $edition, $owner] = $this->festival();
        [$category, $sheet, $criterion] = $this->scoredCategory($edition);
        $sheet->assignment->rubricSections()->attach($criterion->festival_rubric_section_id, ['account_id' => $account->id]);
        $this->actingAs($owner, 'web')->post(route('dashboard.accounts.festivals.judging.results.publish', [$account, $edition, $category]))->assertSessionHasNoErrors();
        $this->put(route('dashboard.accounts.festivals.judging.judges.update', [$account, $edition, $sheet->assignment]), [
            'display_name' => $sheet->assignment->display_name,
            'category_ids' => [$category->id],
            'section_ids' => [$criterion->festival_rubric_section_id],
            'is_active' => false,
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('festival_results', 0);
    }

    public function test_adding_a_judge_to_a_published_category_invalidates_results_without_prepared_sheets(): void
    {
        [$account, $edition, $owner] = $this->festival();
        [$category] = $this->scoredCategory($edition);
        $this->actingAs($owner, 'web')->post(route('dashboard.accounts.festivals.judging.results.publish', [$account, $edition, $category]))->assertSessionHasNoErrors();
        $guest = FestivalPortalUser::factory()->judge()->create(['account_id' => $account->id]);
        $this->post(route('dashboard.accounts.festivals.judging.judges.store', [$account, $edition]), [
            'festival_portal_user_id' => $guest->id,
            'display_name' => 'Additional judge',
            'category_ids' => [$category->id],
            'is_active' => true,
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('festival_results', 0);
    }

    public function test_assigning_an_existing_judge_to_another_category_invalidates_that_category(): void
    {
        [$account, $edition, $owner] = $this->festival();
        [$first, $sheet] = $this->scoredCategory($edition);
        [$second] = $this->scoredCategory($edition);
        $this->actingAs($owner, 'web')->post(route('dashboard.accounts.festivals.judging.results.publish-all', [$account, $edition]))->assertSessionHasNoErrors();
        $this->put(route('dashboard.accounts.festivals.judging.judges.update', [$account, $edition, $sheet->assignment]), [
            'display_name' => $sheet->assignment->display_name,
            'category_ids' => [$first->id, $second->id],
            'is_active' => true,
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('festival_results', 0);
    }

    public function test_toggling_a_rubric_invalidates_results_but_preserves_judge_scores(): void
    {
        [$account, $edition, $owner] = $this->festival();
        [$category, $sheet] = $this->scoredCategory($edition);
        $this->actingAs($owner, 'web')->post(route('dashboard.accounts.festivals.judging.results.publish', [$account, $edition, $category]))->assertSessionHasNoErrors();
        $this->patch(route('dashboard.accounts.festivals.judging.criteria.toggle', [$account, $edition, $sheet->rubric]))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('festival_results', 0);
        $this->assertSame('8.5000', $sheet->fresh()->total_score);
        $this->assertSame(1, $sheet->scores()->count());
    }

    public function test_new_category_rubric_invalidates_published_results_from_the_default_rubric(): void
    {
        [$account, $edition, $owner] = $this->festival();
        [$category, $sheet] = $this->scoredCategory($edition);
        $sheet->rubric->update(['festival_category_id' => null]);
        $this->actingAs($owner, 'web')->post(route('dashboard.accounts.festivals.judging.results.publish', [$account, $edition, $category]))->assertSessionHasNoErrors();
        $this->post(route('dashboard.accounts.festivals.judging.criteria.store', [$account, $edition]), [
            'name' => 'Category-specific rubric',
            'festival_category_id' => $category->id,
            'is_active' => true,
            'sections' => [['name' => 'Artistry', 'contribution' => 'award', 'weight' => 1, 'criteria' => [['name' => 'Expression', 'max_score' => 10, 'weight' => 1]]]],
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('festival_results', 0);
    }

    public function test_reordering_rubrics_invalidates_results_when_the_selected_rubric_changes(): void
    {
        [$account, $edition, $owner] = $this->festival();
        [$category, $sheet] = $this->scoredCategory($edition);
        $other = FestivalRubric::factory()->for($edition)->create(['account_id' => $account->id, 'festival_category_id' => $category->id, 'sort_order' => 10]);
        $this->actingAs($owner, 'web')->post(route('dashboard.accounts.festivals.judging.results.publish', [$account, $edition, $category]))->assertSessionHasNoErrors();
        $this->patch(route('dashboard.accounts.festivals.judging.criteria.move', [$account, $edition, $other]), ['direction' => 'up'])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('festival_results', 0);
    }

    public function test_global_rubric_toggle_preserves_publication_of_categories_with_dedicated_rubrics(): void
    {
        [$account, $edition, $owner] = $this->festival();
        [$defaultCategory, $defaultSheet] = $this->scoredCategory($edition);
        $defaultSheet->rubric->update(['festival_category_id' => null]);
        [$dedicatedCategory, $dedicatedSheet] = $this->scoredCategory($edition);
        $this->actingAs($owner, 'web')->post(route('dashboard.accounts.festivals.judging.results.publish-all', [$account, $edition]))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('festival_results', 2);
        $this->patch(route('dashboard.accounts.festivals.judging.criteria.toggle', [$account, $edition, $defaultSheet->rubric]))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('festival_results', 1);
        $this->assertDatabaseHas('festival_results', ['festival_entry_id' => $dedicatedSheet->festival_entry_id]);
    }

    /** @return array{Account, FestivalEdition, User} */
    private function festival(): array
    {
        $account = Account::factory()->create(['enable_festivals' => true, 'default_language' => 'en']);
        $series = FestivalSeries::factory()->for($account)->create();
        $edition = FestivalEdition::factory()->published()->for($series)->create(['account_id' => $account->id]);
        $owner = User::factory()->create();
        $account->addOwner($owner);

        return [$account, $edition, $owner];
    }

    /** @return array{FestivalCategory, FestivalScoreSheet, FestivalRubricCriterion} */
    private function scoredCategory(FestivalEdition $edition): array
    {
        $category = FestivalCategory::factory()->for($edition)->create(['account_id' => $edition->account_id]);
        $rubric = FestivalRubric::factory()->for($edition)->create(['account_id' => $edition->account_id, 'festival_category_id' => $category->id]);
        $section = $rubric->sections()->create(['account_id' => $edition->account_id, 'name' => 'Technique', 'contribution' => 'award']);
        $criterion = $section->criteria()->create(['account_id' => $edition->account_id, 'name' => 'Execution', 'max_score' => 10]);
        $assignment = FestivalJudgeAssignment::factory()->for($edition)->create(['account_id' => $edition->account_id]);
        $assignment->categories()->attach($category->id, ['account_id' => $edition->account_id]);
        $entry = FestivalEntry::factory()->for($category)->create(['account_id' => $edition->account_id, 'festival_edition_id' => $edition->id, 'festival_portal_user_id' => FestivalPortalUser::factory()->create(['account_id' => $edition->account_id])->id, 'status' => 'accepted']);
        $sheet = FestivalScoreSheet::query()->create(['account_id' => $edition->account_id, 'festival_entry_id' => $entry->id, 'festival_judge_assignment_id' => $assignment->id, 'festival_rubric_id' => $rubric->id, 'status' => 'submitted', 'total_score' => 8.5, 'submitted_at' => now()]);
        $sheet->scores()->create(['account_id' => $edition->account_id, 'festival_rubric_criterion_id' => $criterion->id, 'score' => 8.5, 'comment' => 'PRIVATE-JUDGE-COMMENT']);

        return [$category, $sheet, $criterion];
    }
}
