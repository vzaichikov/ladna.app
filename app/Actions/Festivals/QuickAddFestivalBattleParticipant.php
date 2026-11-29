<?php

namespace App\Actions\Festivals;

use App\Enums\AccountStatus;
use App\Enums\FestivalCompetitionFormat;
use App\Enums\FestivalEditionStatus;
use App\Enums\FestivalEntryStatus;
use App\Enums\FestivalPortalRole;
use App\Enums\FestivalRegistrantType;
use App\Models\FestivalCategory;
use App\Models\FestivalEdition;
use App\Models\FestivalEditionPurchase;
use App\Models\FestivalEntry;
use App\Models\FestivalParticipant;
use App\Models\FestivalPortalUser;
use App\Models\User;
use App\Support\Festivals\FestivalParticipantLimits;
use App\Support\Festivals\FestivalSaasAccess;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class QuickAddFestivalBattleParticipant
{
    public function __construct(
        private readonly InitializeFestivalEntryWorkflow $initialize,
        private readonly ActivateFestivalParticipationCharges $activateCharges,
        private readonly FestivalParticipantLimits $limits,
        private readonly FestivalSaasAccess $access,
        private readonly ReconcileFestivalEntrancePasses $passes,
        private readonly FestivalActivityRecorder $activity,
    ) {}

    public function execute(FestivalEdition $edition, FestivalCategory $category, User $actor, string $name): FestivalEntry
    {
        $name = trim($name);
        Validator::make(['name' => $name], ['name' => ['required', 'string', 'max:255']])->validate();

        return DB::transaction(function () use ($edition, $category, $actor, $name): FestivalEntry {
            $edition = FestivalEdition::query()->with('account')->whereKey($edition->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('manageFestivals', $edition->account);
            abort_unless($edition->account->enable_festivals && $edition->account->status === AccountStatus::Active && ! $edition->account->isReadOnlyDemo(), 403);
            abort_unless(in_array($edition->status, [FestivalEditionStatus::Published, FestivalEditionStatus::InProgress], true), 409);
            $purchase = FestivalEditionPurchase::query()->with('package')->where('festival_edition_id', $edition->id)->lockForUpdate()->first();
            $this->access->assertEditionWritable($edition->setRelation('purchase', $purchase));
            $category = FestivalCategory::query()->whereKey($category->id)->where('account_id', $edition->account_id)
                ->where('festival_edition_id', $edition->id)->lockForUpdate()->firstOrFail();
            abort_unless($category->is_active && $category->competition_format === FestivalCompetitionFormat::Knockout, 404);

            $email = 'battle-'.Str::uuid().'@ladna.app';
            $portalUser = FestivalPortalUser::query()->create([
                'account_id' => $edition->account_id,
                'role' => FestivalPortalRole::Registrant,
                'registrant_type' => FestivalRegistrantType::AdultAthlete,
                'registrant_type_locked_at' => now(),
                'first_name' => $name,
                'last_name' => '',
                'stage_name' => $name,
                'email' => $email,
                'email_normalized' => $email,
                'password' => Str::random(64),
                'locale' => $edition->account->default_language,
                'is_active' => true,
            ]);
            $note = __('app.festival_battle_quick_add_note');
            $participant = FestivalParticipant::query()->create([
                'account_id' => $edition->account_id,
                'festival_portal_user_id' => $portalUser->id,
                'is_profile_owner' => true,
                'member_type' => 'performer',
                'first_name' => $name,
                'last_name' => '',
                'date_of_birth' => null,
                'notes' => $note,
            ]);
            $entry = FestivalEntry::query()->create([
                'account_id' => $edition->account_id,
                'festival_edition_id' => $edition->id,
                'festival_category_id' => $category->id,
                'festival_portal_user_id' => $portalUser->id,
                'code' => 'FEN-'.Str::upper(Str::random(12)),
                'entry_name' => $name,
                'status' => FestivalEntryStatus::Accepted,
                'qualification_status' => 'passed',
                'submitted_at' => now(),
                'reviewed_at' => now(),
                'reviewed_by' => $actor->id,
                'review_notes' => $note,
                'accepted_at' => now(),
                'registration_completed_at' => now(),
            ]);
            $entry->participants()->attach($participant, ['account_id' => $edition->account_id, 'sort_order' => 0]);
            $entry->setRelation('edition', $edition)->setRelation('participants', new Collection([$participant]));
            $this->limits->assertAvailable($entry, $purchase);
            $entry = $this->initialize->execute($entry);
            $this->activateCharges->execute($entry, now());
            $entry->steps()->update(['status' => 'approved', 'submitted_at' => now(), 'reviewed_at' => now(), 'reviewed_by' => $actor->id, 'review_notes' => $note]);
            $entry->requirements()->update(['status' => 'waived', 'reviewed_at' => now(), 'reviewed_by' => $actor->id, 'review_notes' => $note]);
            if (! $entry->charges()->where('kind', 'participation')->exists()) {
                $entry->charges()->create([
                    'account_id' => $edition->account_id,
                    'code' => 'FCH-'.Str::upper(Str::random(12)),
                    'kind' => 'participation',
                    'name' => __('app.festival_battle_quick_add_fee'),
                    'amount_cents' => 0,
                    'currency' => strtoupper($edition->account->default_currency),
                ]);
            }
            $entry->charges()->update(['status' => 'paid', 'paid_at' => now(), 'approved_by' => $actor->id, 'notes' => $note, 'cancelled_at' => null]);
            $this->passes->reconcileEdition($edition, $portalUser, notify: false);
            $this->activity->record($entry, 'entry.created', $edition, $actor, ['source' => 'battle_quick_add']);
            $this->activity->record($entry, 'entry.reviewed', $edition, $actor, ['status' => 'accepted', 'decision' => 'battle_quick_add']);

            return $entry->refresh();
        }, 3);
    }
}
