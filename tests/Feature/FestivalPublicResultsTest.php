<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\FestivalCategory;
use App\Models\FestivalEdition;
use App\Models\FestivalEntry;
use App\Models\FestivalNomination;
use App\Models\FestivalParticipant;
use App\Models\FestivalPortalUser;
use App\Models\FestivalScheduleSlot;
use App\Models\FestivalSeries;
use App\Models\FestivalStage;
use App\Models\FestivalTimeline;
use App\Models\FestivalTimelineItem;
use App\Support\Festivals\FestivalTelegramMiniAppData;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FestivalPublicResultsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_results_include_every_published_place_in_category_order_without_private_details(): void
    {
        [$account, $edition, $category] = $this->festival();
        $fourth = $this->entry($category, 'Fourth Aurora', 'Aurora', 4, '75.2500');
        $first = $this->entry($category, 'First Luna', 'Luna', 1, '92.4321');
        $this->entry($category, 'Tied Nova', 'Nova', 1, '92.4321');
        $this->entry($category, 'Unpublished Real', 'UNPUBLISHED-STAGE', null);
        $secondCategory = FestivalCategory::factory()->for($edition)->create(['account_id' => $account->id, 'name' => 'Second category', 'sort_order' => 20]);
        $this->entry($secondCategory, 'Other Real', 'Other Stage', 1);
        $first->result()->update(['publication_details' => ['private' => 'PRIVATE-PUBLICATION-DETAIL']]);
        $first->penalties()->create(['account_id' => $account->id, 'points' => 2, 'reason' => 'PRIVATE-PENALTY']);

        $url = route('public.festivals.results', [$account->slug, $edition->slug]);
        $response = $this->get($url)->assertOk()
            ->assertSee('data-festival-template="velvet_night"', false)
            ->assertSee('data-festival-palette="velvet_theatre"', false)
            ->assertSeeInOrder([$category->name, 'Second category', 'Luna', 'Nova', 'Aurora'])
            ->assertSee('92.43')->assertSee('75.25')
            ->assertDontSee('Fourth Aurora')->assertDontSee('First Luna')->assertDontSee('Tied Nova')
            ->assertDontSee('UNPUBLISHED-STAGE')->assertDontSee('PRIVATE-PUBLICATION-DETAIL')->assertDontSee('PRIVATE-PENALTY');
        $this->assertSame([1, 1, 4], $response->viewData('activeResults')->pluck('rank')->all());
        $this->assertSame('75.2500', $fourth->result()->sole()->total_score);
        $this->get($url.'?category='.$secondCategory->id)->assertOk()->assertSee('Other Stage')->assertDontSee('Luna');
        $this->get($url.'?category=999999')->assertOk()->assertSee('Luna');
        $landing = $this->get(route('public.festivals.show', [$account->slug, $edition->slug]))->assertOk();
        $document = new \DOMDocument;
        @$document->loadHTML($landing->getContent());
        $firstAction = (new \DOMXPath($document))->query('//*[contains(@class, "velvet-actions")]/a[1]')->item(0);
        $this->assertSame($url, $firstAction?->getAttribute('href'));
    }

    public function test_results_have_an_empty_state_and_landing_has_no_link_before_publication(): void
    {
        [$account, $edition] = $this->festival();
        $this->get(route('public.festivals.results', [$account->slug, $edition->slug]))->assertOk()->assertSee(__('app.festival_results_pending'));
        $this->get(route('public.festivals.show', [$account->slug, $edition->slug]))->assertOk()->assertDontSee('data-festival-results-link', false);
    }

    #[DataProvider('unavailableEditions')]
    public function test_results_enforce_public_edition_and_account_access(string $condition): void
    {
        [$account, $edition] = $this->festival();
        match ($condition) {
            'private' => $edition->update(['is_private' => true]),
            'draft' => $edition->update(['status' => 'draft']),
            'disabled' => $account->update(['enable_festivals' => false]),
            'foreign' => $account = Account::factory()->create(['enable_festivals' => true]),
        };
        $this->get(route('public.festivals.results', [$account->slug, $edition->slug]))->assertNotFound();
    }

    public static function unavailableEditions(): array
    {
        return array_map(fn (string $condition): array => [$condition], ['private', 'draft', 'disabled', 'foreign']);
    }

    #[DataProvider('publicTemplates')]
    public function test_public_podium_and_nominations_prefer_stage_names_with_real_name_fallback(string $template): void
    {
        [$account, $edition, $category] = $this->festival($template);
        $entry = $this->entry($category, 'SECRET-REAL-NAME', 'Stage Aurora', 1);
        $fallback = $this->entry($category, 'Fallback Real Name', null, 2);
        $nomination = FestivalNomination::factory()->for($edition)->create(['account_id' => $account->id]);
        $nomination->participants()->attach([$entry->participants->sole()->id, $fallback->participants->sole()->id], ['account_id' => $account->id]);

        $this->get(route('public.festivals.show', [$account->slug, $edition->slug]))->assertOk()
            ->assertSee('Stage Aurora')->assertSee('Fallback Real Name')->assertDontSee('SECRET-REAL-NAME');
        $this->get(route('public.festivals.results', [$account->slug, $edition->slug]))->assertOk()
            ->assertSee('Stage Aurora')->assertSee('Fallback Real Name')->assertDontSee('SECRET-REAL-NAME');
        $this->actingAs($entry->portalUser, 'festival')->get(route('festival.portal.entries.show', [$account->slug, $entry]))->assertOk()->assertSee('SECRET-REAL-NAME');
    }

    public static function publicTemplates(): array
    {
        return [['general'], ['velvet_night']];
    }

    public function test_public_names_preserve_teams_and_do_not_use_a_coachs_stage_name_for_their_performer(): void
    {
        [$account, $edition, $category] = $this->festival();
        $team = $this->entry($category, 'PRIVATE-TEAM-OWNER', 'Owner Profile Stage', 1);
        $team->update(['entry_name' => 'Custom Team Stage']);
        $teammate = FestivalParticipant::factory()->create(['account_id' => $account->id, 'festival_portal_user_id' => $team->festival_portal_user_id, 'first_name' => 'PRIVATE-TEAMMATE']);
        $team->participants()->attach($teammate->id, ['account_id' => $account->id]);
        $child = $this->entry($category, 'PRIVATE-PERFORMER', 'Performer Stage', 2);
        $child->participants->sole()->update(['is_profile_owner' => null]);
        $child->portalUser->update(['stage_name' => 'PRIVATE-COACH-ALIAS']);
        $nomination = FestivalNomination::factory()->for($edition)->create(['account_id' => $account->id]);
        $nomination->participants()->attach($child->participants->sole()->id, ['account_id' => $account->id]);

        foreach (['public.festivals.show', 'public.festivals.results'] as $routeName) {
            $this->get(route($routeName, [$account->slug, $edition->slug]))->assertOk()
                ->assertSee('Custom Team Stage')->assertSee('Performer Stage')
                ->assertDontSee('PRIVATE-TEAM-OWNER')->assertDontSee('PRIVATE-TEAMMATE')
                ->assertDontSee('PRIVATE-PERFORMER')->assertDontSee('PRIVATE-COACH-ALIAS');
        }
    }

    public function test_velvet_night_keeps_current_public_labels_and_nomination_presenter_credits(): void
    {
        [$account, $edition, $category] = $this->festival();
        $account->update(['slug' => 'charmpole']);
        $edition->update(['slug' => 'charm-exotic-fest-velvet-night-autumn-2026']);
        $entry = $this->entry($category, 'PRIVATE-VELVET-NAME', 'Marsianka', 1);
        $entry->update(['entry_name' => 'Old public stage']);
        $fallback = $this->entry($category, 'Fallback Real Name', null, 2);
        $fallback->portalUser->update(['stage_name' => '—']);
        $nomination = FestivalNomination::factory()->for($edition)->create(['account_id' => $account->id, 'presented_by' => 'Demo presenter']);
        $nomination->participants()->attach([$entry->participants->sole()->id, $fallback->participants->sole()->id], ['account_id' => $account->id]);

        $this->get(route('public.festivals.show', [$account->slug, $edition->slug]))->assertOk()
            ->assertSee('Марсіанка')->assertSee('від Demo presenter')->assertSee('Fallback Real Name')
            ->assertDontSee('PRIVATE-VELVET-NAME')->assertDontSee('Old public stage')->assertDontSee('Marsianka');
        $this->get(route('public.festivals.results', [$account->slug, $edition->slug]))->assertOk()
            ->assertSee('Марсіанка')->assertSee('Fallback Real Name')
            ->assertDontSee('PRIVATE-VELVET-NAME')->assertDontSee('Old public stage')->assertDontSee('Marsianka');
    }

    public function test_public_program_live_timeline_and_mini_app_resolve_current_stage_names(): void
    {
        [$account, $edition, $category] = $this->festival();
        $entry = $this->entry($category, 'SECRET-PROGRAM-NAME', 'Program Aurora', 1);
        $stage = FestivalStage::factory()->for($edition)->create(['account_id' => $account->id]);
        FestivalScheduleSlot::query()->create([
            'account_id' => $account->id, 'festival_edition_id' => $edition->id, 'festival_stage_id' => $stage->id,
            'festival_entry_id' => $entry->id, 'type' => 'performance', 'published_at' => now(),
            'starts_at' => now(), 'ends_at' => now()->addMinutes(4),
        ]);
        $programUrl = route('public.festivals.program', [$account->slug, $edition->slug]);
        $this->get($programUrl)->assertOk()->assertSee('Program Aurora')->assertDontSee('SECRET-PROGRAM-NAME');
        $data = app(FestivalTelegramMiniAppData::class)->build($edition->series);
        $this->assertSame('Program Aurora', $data['editions'][0]['results'][0]['entry_name']);
        $this->assertStringNotContainsString('SECRET-PROGRAM-NAME', json_encode($data));

        $edition->update(['status' => 'in_progress', 'starts_at' => now()->startOfDay(), 'ends_at' => now()->endOfDay()]);
        $timeline = FestivalTimeline::factory()->for($stage, 'stage')->create(['started_at' => now()]);
        FestivalTimelineItem::factory()->for($timeline, 'timeline')->create(['festival_entry_id' => $entry->id, 'type' => 'performance', 'label' => 'SECRET-PROGRAM-NAME']);
        foreach ([$programUrl, $programUrl.'?fragment=1', route('public.festivals.timeline', [$account->slug, $edition->slug])] as $url) {
            $this->get($url)->assertOk()->assertSee('Program Aurora')->assertDontSee('SECRET-PROGRAM-NAME');
        }
        $data = app(FestivalTelegramMiniAppData::class)->build($edition->series);
        $this->assertStringNotContainsString('SECRET-PROGRAM-NAME', json_encode($data));
    }

    /** @return array{Account, FestivalEdition, FestivalCategory} */
    private function festival(string $template = 'velvet_night'): array
    {
        $account = Account::factory()->create(['enable_festivals' => true, 'default_language' => 'en', 'allowed_festival_landing_templates' => ['velvet_night']]);
        $series = FestivalSeries::factory()->for($account)->create();
        $edition = FestivalEdition::factory()->published()->for($series)->create(['account_id' => $account->id, 'landing_template' => $template, 'landing_palette' => 'velvet_theatre']);
        $category = FestivalCategory::factory()->for($edition)->create(['account_id' => $account->id, 'name' => 'First category', 'sort_order' => 10]);

        return [$account, $edition, $category];
    }

    private function entry(FestivalCategory $category, string $realName, ?string $stageName, ?int $rank, string $score = '80.0000'): FestivalEntry
    {
        $portalUser = FestivalPortalUser::factory()->create(['account_id' => $category->account_id, 'first_name' => $realName, 'last_name' => 'PrivateLast', 'stage_name' => $stageName]);
        $entry = FestivalEntry::factory()->for($category)->create(['account_id' => $category->account_id, 'festival_edition_id' => $category->festival_edition_id, 'festival_portal_user_id' => $portalUser->id, 'entry_name' => $stageName ?? $realName, 'status' => 'accepted']);
        $participant = FestivalParticipant::factory()->create(['account_id' => $category->account_id, 'festival_portal_user_id' => $portalUser->id, 'is_profile_owner' => true, 'first_name' => $realName, 'last_name' => '', 'patronymic' => null]);
        $entry->participants()->attach($participant->id, ['account_id' => $category->account_id]);
        if ($rank !== null) {
            $entry->result()->create(['account_id' => $category->account_id, 'festival_edition_id' => $category->festival_edition_id, 'rank' => $rank, 'total_score' => $score, 'published_at' => now()]);
        }

        return $entry;
    }
}
