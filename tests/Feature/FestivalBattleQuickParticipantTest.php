<?php

namespace Tests\Feature;

use App\Actions\Festivals\FestivalActivityRecorder;
use App\Actions\Festivals\QuickAddFestivalBattleParticipant;
use App\Actions\Festivals\RestoreFestivalEntryByOrganizer;
use App\Enums\FestivalEntryStatus;
use App\Models\Account;
use App\Models\FestivalCategory;
use App\Models\FestivalChargeDefinition;
use App\Models\FestivalEdition;
use App\Models\FestivalEntry;
use App\Models\FestivalNotification;
use App\Models\FestivalParticipant;
use App\Models\FestivalPortalUser;
use App\Models\FestivalRequirementDefinition;
use App\Models\FestivalSeries;
use App\Models\User;
use App\Support\Festivals\FestivalRuleRegistry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class FestivalBattleQuickParticipantTest extends TestCase
{
    use DatabaseTransactions;

    public function test_name_only_addition_is_accepted_paid_complete_and_has_a_pass_after_deadline(): void
    {
        [$account, $edition, $category, $owner] = $this->festival();
        $fee = FestivalChargeDefinition::factory()->create([
            'account_id' => $account->id, 'festival_edition_id' => $edition->id,
            'festival_category_id' => $category->id, 'amount_cents' => 180000,
            'due_policy' => 'approval_relative', 'due_days_after_approval' => 2,
        ]);
        FestivalRequirementDefinition::factory()->create([
            'account_id' => $account->id, 'festival_edition_id' => $edition->id, 'festival_category_id' => $category->id,
        ]);
        $notificationCount = FestivalNotification::count();
        $entry = app(QuickAddFestivalBattleParticipant::class)->execute($edition, $category, $owner, '  New dancer  ');
        $this->assertSame('New dancer', $entry->entry_name);
        $this->assertSame(FestivalEntryStatus::Accepted, $entry->status);
        $this->assertNotNull($entry->registration_completed_at);
        $this->assertSame($owner->id, $entry->reviewed_by);
        $this->assertTrue(FestivalEntry::eligibleForBattle()->whereKey($entry)->exists());
        $this->assertTrue($entry->steps->isNotEmpty());
        $this->assertTrue($entry->steps->every(fn ($step): bool => $step->status->value === 'approved'));
        $this->assertSame('waived', $entry->requirements->sole()->status->value);
        $charge = $entry->charges->firstWhere('festival_charge_definition_id', $fee->id);
        $this->assertSame('paid', $charge->status->value);
        $this->assertSame(180000, $charge->amount_cents);
        $this->assertSame($owner->id, $charge->approved_by);
        $this->assertSame(0, $charge->paymentAttempts()->count());
        $this->assertMatchesRegularExpression('/^battle-[0-9a-f-]+@ladna\.app$/', $entry->portalUser->email);
        $this->assertNull($entry->portalUser->email_verified_at);
        $participant = $entry->participants->sole();
        $this->assertSame('New dancer', $participant->displayName());
        $this->assertNull($participant->date_of_birth);
        $this->assertNull($participant->ageOn(now()));
        $this->assertSame('valid', $participant->entrancePasses()->sole()->status->value);
        $this->assertSame($notificationCount, FestivalNotification::count());
    }

    public function test_no_fee_produces_paid_eligibility_and_distinct_service_accounts(): void
    {
        [, $edition, $category, $owner] = $this->festival();
        $first = app(QuickAddFestivalBattleParticipant::class)->execute($edition, $category, $owner, 'Same name');
        $second = app(QuickAddFestivalBattleParticipant::class)->execute($edition, $category, $owner, 'Same name');
        $this->assertNotSame($first->portalUser->email, $second->portalUser->email);
        $this->assertSame(0, $first->charges->sole()->amount_cents);
        $this->assertTrue(FestivalEntry::eligibleForBattle()->whereKey($first)->exists());
        $this->assertTrue(FestivalEntry::eligibleForBattle()->whereKey($second)->exists());
    }

    public function test_unauthorized_creation_is_atomic(): void
    {
        [, $edition, $category] = $this->festival();
        $before = FestivalPortalUser::count();
        try {
            app(QuickAddFestivalBattleParticipant::class)->execute($edition, $category, User::factory()->create(), 'Intruder');
            $this->fail('Unauthorized creation succeeded.');
        } catch (AuthorizationException) {
            $this->assertSame($before, FestivalPortalUser::count());
        }
    }

    public function test_foreign_category_is_rejected(): void
    {
        [, $edition, , $owner] = $this->festival();
        [, , $foreign] = $this->festival();
        $before = FestivalEntry::count();
        try {
            app(QuickAddFestivalBattleParticipant::class)->execute($edition, $foreign, $owner, 'Foreign');
            $this->fail('Cross-edition creation succeeded.');
        } catch (ModelNotFoundException) {
            $this->assertSame($before, FestivalEntry::count());
        }
    }

    public function test_blank_name_and_completed_edition_are_rejected(): void
    {
        [, $edition, $category, $owner] = $this->festival();
        $before = FestivalParticipant::count();
        try {
            app(QuickAddFestivalBattleParticipant::class)->execute($edition, $category, $owner, '  ');
            $this->fail('Blank name accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('name', $exception->errors());
        }
        $edition->update(['status' => 'completed']);
        try {
            app(QuickAddFestivalBattleParticipant::class)->execute($edition, $category, $owner, 'Too late');
            $this->fail('Completed edition accepted registration.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertSame($before, FestivalParticipant::count());
    }

    public function test_unknown_birth_date_requires_completion_for_regular_registration(): void
    {
        [, $edition, $category, $owner] = $this->festival();
        $entry = app(QuickAddFestivalBattleParticipant::class)->execute($edition, $category, $owner, 'Unknown age');
        $this->expectException(ValidationException::class);
        app(FestivalRuleRegistry::class)->validateEntry($edition, $category, $entry->participants, enforceRegistrationWindow: false);
    }

    public function test_organizer_can_restore_a_name_only_entry_and_its_pass_without_inventing_a_birth_date(): void
    {
        [, $edition, $category, $owner] = $this->festival();
        $category->update(['min_age' => 18]);
        $entry = app(QuickAddFestivalBattleParticipant::class)->execute($edition, $category, $owner, 'Restore dancer');
        $entry->update(['status' => 'withdrawn', 'withdrawn_at' => now()]);
        app(FestivalActivityRecorder::class)->record($entry, 'entry.withdrawn', $edition, $owner, ['from_status' => 'accepted']);
        $pass = $entry->participants->sole()->entrancePasses()->sole();
        $pass->update(['status' => 'disabled', 'disabled_reason' => 'eligibility_lost', 'disabled_at' => now()]);
        $notifications = FestivalNotification::count();

        $restored = app(RestoreFestivalEntryByOrganizer::class)->execute($entry, $owner, 'Accidental withdrawal');

        $this->assertSame(FestivalEntryStatus::Accepted, $restored->status);
        $this->assertSame('valid', $pass->refresh()->status->value);
        $this->assertNull($restored->participants->sole()->date_of_birth);
        $this->assertSame($notifications, FestivalNotification::count());
    }

    /** @return array{Account, FestivalEdition, FestivalCategory, User} */
    private function festival(): array
    {
        $account = Account::factory()->create(['enable_festivals' => true, 'default_language' => 'en']);
        $owner = User::factory()->create();
        $account->addOwner($owner);
        $series = FestivalSeries::factory()->for($account)->create();
        $edition = FestivalEdition::factory()->for($series)->create([
            'account_id' => $account->id, 'status' => 'in_progress', 'manual_battle_control' => true,
            'registration_status' => 'closed', 'registration_closes_at' => now()->subDay(),
        ]);
        $category = FestivalCategory::factory()->for($edition)->create([
            'account_id' => $account->id, 'competition_format' => 'knockout', 'registration_closes_at' => now()->subDay(),
        ]);

        return [$account, $edition, $category, $owner];
    }
}
