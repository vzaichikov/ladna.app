<?php

namespace App\Http\Controllers;

use App\Actions\Festivals\FestivalActivityRecorder;
use App\Actions\Festivals\InitializeFestivalEntryWorkflow;
use App\Actions\Festivals\ReassignFestivalEntryCategory;
use App\Actions\Festivals\RepriceFestivalEntryCharges;
use App\Actions\Festivals\RestoreFestivalEntry;
use App\Actions\Festivals\SubmitFestivalEntryStep;
use App\Enums\FestivalEntryStatus;
use App\Enums\FestivalWorkflowStepType;
use App\Http\Requests\FestivalEntryRequest;
use App\Models\Account;
use App\Models\FestivalCategory;
use App\Models\FestivalCharge;
use App\Models\FestivalEdition;
use App\Models\FestivalEntry;
use App\Models\FestivalParticipant;
use App\Models\FestivalPortalUser;
use App\Support\Festivals\FestivalChargePaymentGroups;
use App\Support\Festivals\FestivalEntryStepCompletion;
use App\Support\Festivals\FestivalEntryWorkflowState;
use App\Support\Festivals\FestivalParticipantResult;
use App\Support\Festivals\FestivalPaymentService;
use App\Support\Festivals\FestivalRuleRegistry;
use App\Support\Payments\PaymentGatewayRegistry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class FestivalEntryController extends Controller
{
    public function create(Request $request, string $accountSlug, string $editionSlug): View
    {
        [$account, $portalUser] = $this->context($request, $accountSlug);
        $edition = FestivalEdition::query()->whereBelongsTo($account)->published()->publiclyVisible()->where('slug', $editionSlug)->firstOrFail();
        abort_unless($edition->registrationIsOpen(), 403);

        return view('festivals.portal.entry-form', [
            'account' => $account, 'portalUser' => $portalUser, 'edition' => $edition, 'entry' => new FestivalEntry,
            'canChangeCategory' => false,
            'categories' => $edition->categories()->where('is_active', true)->with('direction')->withCount('capacityOccupyingEntries')->get()->sortBy([['direction.sort_order', 'asc'], ['sort_order', 'asc'], ['id', 'asc']])->values(),
            'participants' => $portalUser->participants()->active()->performers()->with('portalUser')->orderBy('last_name')->orderBy('first_name')->get(),
        ]);
    }

    public function store(FestivalEntryRequest $request, string $accountSlug, string $editionSlug, FestivalRuleRegistry $rules, InitializeFestivalEntryWorkflow $initialize, FestivalActivityRecorder $activity): RedirectResponse
    {
        [$account, $portalUser] = $this->context($request, $accountSlug);
        $edition = FestivalEdition::query()->whereBelongsTo($account)->published()->publiclyVisible()->where('slug', $editionSlug)->firstOrFail();
        abort_unless($edition->registrationIsOpen(), 403);
        $entry = $this->saveDraft($request, $edition, $portalUser, $rules, activity: $activity);
        $initialize->execute($entry);

        return redirect()->route('festival.portal.entries.show', [$accountSlug, $entry])->with('status', __('app.festival_entry_draft_saved'));
    }

    public function show(Request $request, string $accountSlug, FestivalEntry $festivalEntry, FestivalEntryWorkflowState $workflowState, FestivalChargePaymentGroups $chargePaymentGroups): View
    {
        [$account, $portalUser] = $this->context($request, $accountSlug);
        $this->assertEntry($festivalEntry, $portalUser);
        $festivalEntry->load([
            'edition',
            'category.direction',
            'participants',
            'steps.workflowStep',
            'steps.requirements.definition',
            'steps.requirements.participant',
            'steps.requirements.selectedHelpers',
            'steps.requirements.submissions',
            'steps.charges.paymentAllocations.attempt',
            'chargeAdjustments',
            'scheduleSlots' => fn ($query) => $query
                ->whereNotNull('published_at')
                ->whereNotNull('starts_at')
                ->whereNotNull('ends_at')
                ->with('stage')
                ->orderBy('starts_at'),
            'result',
            'penalties',
            'participants.nominations' => fn ($query) => $query->where('festival_edition_id', $festivalEntry->festival_edition_id)->where('is_active', true),
        ]);
        $providers = app(PaymentGatewayRegistry::class)->availableSettingsFor($account);
        $workflowStates = $workflowState->forEntry($festivalEntry);
        $summary = $festivalEntry->steps->first(fn ($step): bool => $step->workflowStep->type === FestivalWorkflowStepType::Summary);
        $selectedStep = in_array($festivalEntry->status, [FestivalEntryStatus::Accepted, FestivalEntryStatus::ChangesPending, FestivalEntryStatus::Rejected], true)
            ? ($summary ?? $festivalEntry->steps->last())
            : ($workflowState->current($festivalEntry) ?? $festivalEntry->steps->last());
        $postConfirmationRequirements = $workflowState->postConfirmationRequirements($workflowStates);
        $paymentGroups = $selectedStep ? $chargePaymentGroups->forStep($selectedStep) : collect();
        $teamHelpers = $portalUser->helpers()->active()->orderBy('last_name')->orderBy('first_name')->orderBy('id')->get();

        return view('festivals.portal.entry', compact('account', 'portalUser', 'festivalEntry', 'providers', 'workflowStates', 'selectedStep', 'postConfirmationRequirements', 'paymentGroups', 'teamHelpers') + [
            'entry' => $festivalEntry,
            'resultJudges' => app(FestivalParticipantResult::class)->judges($festivalEntry),
            'canRestoreEntry' => app(RestoreFestivalEntry::class)->eligible($festivalEntry),
        ]);
    }

    public function edit(Request $request, string $accountSlug, FestivalEntry $festivalEntry, FestivalEntryWorkflowState $workflowState, ReassignFestivalEntryCategory $reassignCategory): View
    {
        [$account, $portalUser] = $this->context($request, $accountSlug);
        $this->assertEntry($festivalEntry, $portalUser);
        $this->assertBaseDetailsMutable($festivalEntry, $workflowState);
        $edition = $festivalEntry->edition;

        $festivalEntry->load(['participants', 'category.direction', 'charges.paymentAllocations']);
        $canChangeCategory = $reassignCategory->applicantMayChange($festivalEntry);
        $categories = $edition->categories()
            ->where(fn ($query) => $query->where('is_active', true)->orWhere('id', $festivalEntry->festival_category_id))
            ->when(
                $festivalEntry->category->festival_workflow_id === null,
                fn ($query) => $query->whereNull('festival_workflow_id'),
                fn ($query) => $query->where('festival_workflow_id', $festivalEntry->category->festival_workflow_id),
            )
            ->with('direction')
            ->withCount('capacityOccupyingEntries')
            ->get()
            ->sortBy([['direction.sort_order', 'asc'], ['sort_order', 'asc'], ['id', 'asc']])
            ->values();

        return view('festivals.portal.entry-form', [
            'account' => $account, 'portalUser' => $portalUser, 'edition' => $edition, 'entry' => $festivalEntry,
            'canChangeCategory' => $canChangeCategory,
            'categories' => $categories,
            'participants' => $portalUser->participants()->active()->performers()->with('portalUser')->orderBy('last_name')->orderBy('first_name')->get(),
        ]);
    }

    public function update(FestivalEntryRequest $request, string $accountSlug, FestivalEntry $festivalEntry, FestivalRuleRegistry $rules, FestivalEntryWorkflowState $workflowState, RepriceFestivalEntryCharges $repriceCharges, ReassignFestivalEntryCategory $reassignCategory, FestivalActivityRecorder $activity): RedirectResponse
    {
        [, $portalUser] = $this->context($request, $accountSlug);
        $this->assertEntry($festivalEntry, $portalUser);
        $this->assertBaseDetailsMutable($festivalEntry, $workflowState);
        $this->saveDraft($request, $festivalEntry->edition, $portalUser, $rules, $festivalEntry, $repriceCharges, $reassignCategory, $activity);

        return redirect()->route('festival.portal.entries.show', [$accountSlug, $festivalEntry])->with('status', __('app.festival_entry_draft_saved'));
    }

    public function submit(Request $request, string $accountSlug, FestivalEntry $festivalEntry, FestivalEntryWorkflowState $workflowState, SubmitFestivalEntryStep $submit): RedirectResponse
    {
        [, $portalUser] = $this->context($request, $accountSlug);
        $this->assertEntry($festivalEntry, $portalUser);
        $step = $workflowState->current($festivalEntry->load('steps'));
        abort_unless($step, 409);
        $submit->execute($festivalEntry, $step);

        return back()->with('status', __('app.festival_entry_submitted'));
    }

    public function withdraw(Request $request, string $accountSlug, FestivalEntry $festivalEntry, FestivalActivityRecorder $activity): RedirectResponse
    {
        [, $portalUser] = $this->context($request, $accountSlug);
        $this->assertEntry($festivalEntry, $portalUser);
        DB::transaction(function () use ($festivalEntry, $portalUser, $activity): void {
            $entry = FestivalEntry::query()
                ->with('edition')
                ->whereKey($festivalEntry->id)
                ->where('account_id', $portalUser->account_id)
                ->where('festival_portal_user_id', $portalUser->id)
                ->lockForUpdate()
                ->firstOrFail();
            abort_unless(! in_array($entry->status, [FestivalEntryStatus::Withdrawn, FestivalEntryStatus::Rejected], true), 409);
            $previousStatus = $entry->status;
            $entry->forceFill([
                'status' => FestivalEntryStatus::Withdrawn,
                'withdrawn_at' => now(),
                'track_artist' => null,
                'track_title' => null,
                'normalized_track_key' => null,
                'track_reserved_at' => null,
            ])->save();
            $activity->record($entry, 'entry.withdrawn', $entry->edition, $portalUser, ['from_status' => $previousStatus->value]);
        }, 3);

        return back()->with('status', __('app.festival_entry_withdrawn'));
    }

    public function restore(Request $request, string $accountSlug, FestivalEntry $festivalEntry, RestoreFestivalEntry $restore): RedirectResponse
    {
        [, $portalUser] = $this->context($request, $accountSlug);
        $this->assertEntry($festivalEntry, $portalUser);
        $restore->execute($festivalEntry, $portalUser);

        return redirect()->route('festival.portal.entries.show', [$accountSlug, $festivalEntry])
            ->with('status', __('app.festival_entry_restored'));
    }

    public function payCharge(Request $request, string $accountSlug, FestivalEntry $festivalEntry, FestivalCharge $festivalCharge, FestivalPaymentService $payments, FestivalEntryWorkflowState $workflowState, FestivalEntryStepCompletion $completion): RedirectResponse|View
    {
        [$account, $portalUser] = $this->context($request, $accountSlug);
        $this->assertEntry($festivalEntry, $portalUser);
        abort_unless($festivalCharge->festival_entry_id === $festivalEntry->id && $festivalCharge->account_id === $account->id, 404);
        $festivalCharge->loadMissing('entryStep');
        if ($festivalCharge->entryStep) {
            $workflowState->assertPaymentAvailable($festivalEntry->load(['steps', 'edition']), $festivalCharge->entryStep);
        } else {
            abort_unless($festivalEntry->steps()->doesntExist(), 409);
        }
        $validator = Validator::make($request->only(['provider', 'festival_rules_accepted']), [
            'provider' => ['required', 'string', 'max:50'],
            'festival_rules_accepted' => ['required', 'accepted'],
        ], [
            'festival_rules_accepted.required' => __('app.festival_rules_accepted'),
            'festival_rules_accepted.accepted' => __('app.festival_rules_accepted'),
        ]);

        if ($validator->fails()) {
            return $this->paymentErrorRedirect($accountSlug, $festivalEntry, $festivalCharge, $validator->errors()->toArray());
        }

        $data = $validator->validated();

        try {
            if ($festivalCharge->entryStep) {
                $completion->assertRequirementsComplete($festivalCharge->entryStep, 'provider');
            }
            $checkout = $payments->startCharge($festivalCharge, $data['provider']);
        } catch (ValidationException $exception) {
            return $this->paymentErrorRedirect($accountSlug, $festivalEntry, $festivalCharge, $exception->errors());
        } catch (Throwable $exception) {
            report($exception);

            return $this->paymentErrorRedirect($accountSlug, $festivalEntry, $festivalCharge, ['provider' => [__('app.payment_start_failed')]]);
        }

        return $checkout->isRedirect() ? redirect()->away($checkout->url) : view('payments.redirect-form', compact('account', 'checkout'));
    }

    /** @param array<string, array<int, string>> $errors */
    private function paymentErrorRedirect(string $accountSlug, FestivalEntry $entry, FestivalCharge $charge, array $errors): RedirectResponse
    {
        $route = $charge->entryStep
            ? route('festival.portal.entry-steps.show', [$accountSlug, $entry, $charge->entryStep])
            : route('festival.portal.entries.show', [$accountSlug, $entry]);

        return redirect($route.'#festival-charge-'.$charge->id)
            ->withErrors($errors, 'festival_payment_'.$charge->id)
            ->withInput();
    }

    private function saveDraft(FestivalEntryRequest $request, FestivalEdition $edition, FestivalPortalUser $portalUser, FestivalRuleRegistry $rules, ?FestivalEntry $entry = null, ?RepriceFestivalEntryCharges $repriceCharges = null, ?ReassignFestivalEntryCategory $reassignCategory = null, ?FestivalActivityRecorder $activity = null): FestivalEntry
    {
        $data = $request->validated();

        return DB::transaction(function () use ($entry, $edition, $portalUser, $rules, $data, $repriceCharges, $reassignCategory, $activity): FestivalEntry {
            $lockedPortalUser = FestivalPortalUser::query()
                ->whereKey($portalUser->id)
                ->where('account_id', $portalUser->account_id)
                ->lockForUpdate()
                ->firstOrFail();
            $entry = $entry?->exists
                ? FestivalEntry::query()
                    ->whereKey($entry->id)
                    ->where('festival_edition_id', $edition->id)
                    ->where('festival_portal_user_id', $portalUser->id)
                    ->where('account_id', $portalUser->account_id)
                    ->lockForUpdate()
                    ->firstOrFail()
                : null;
            $workflowInitialized = $entry?->steps()->exists() ?? false;
            $categoryChanged = $entry && $entry->festival_category_id !== (int) $data['festival_category_id'];
            $wasExisting = $entry !== null;
            $originalValues = $entry?->only(['entry_name', 'act_title', 'act_description', 'comments']) ?? [];

            $category = FestivalCategory::query()
                ->whereKey($data['festival_category_id'])
                ->where('festival_edition_id', $edition->id)
                ->where('account_id', $portalUser->account_id)
                ->when(! $workflowInitialized || $categoryChanged, fn ($query) => $query->where('is_active', true))
                ->lockForUpdate()
                ->firstOrFail();

            if ((! $entry || $categoryChanged) && $category->applicationCapacityReached()) {
                throw ValidationException::withMessages(['festival_category_id' => __('app.festival_category_full')]);
            }
            $participants = FestivalParticipant::query()
                ->where('festival_portal_user_id', $lockedPortalUser->id)
                ->where('account_id', $lockedPortalUser->account_id)
                ->active()
                ->performers()
                ->whereKey($data['participant_ids'])
                ->lockForUpdate()
                ->get();

            if ($participants->count() !== count($data['participant_ids'])) {
                throw ValidationException::withMessages(['participant_ids' => __('app.festival_participant_invalid')]);
            }

            $participantIdsChanged = $entry && collect($entry->participants()->pluck('festival_participants.id')->all())->sort()->values()->all()
                !== collect($data['participant_ids'])->map(fn (mixed $id): int => (int) $id)->sort()->values()->all();
            if ($participantIdsChanged) {
                $rosterCharges = $entry->charges()
                    ->with('paymentAllocations')
                    ->whereHas('definition', fn ($query) => $query->where('pricing_mode', 'roster'))
                    ->lockForUpdate()
                    ->get();
                if ($rosterCharges->contains(fn (FestivalCharge $charge): bool => $charge->hasPaymentHistory())) {
                    throw ValidationException::withMessages(['participant_ids' => __('app.festival_roster_locked_after_checkout')]);
                }
            }

            $rules->validateEntry($edition, $category, $participants, ! $entry?->submitted_at, $entry?->submitted_at ?? now(), (bool) $entry?->submitted_at);

            $entry ??= new FestivalEntry;
            $entry->fill([
                'account_id' => $edition->account_id, 'festival_edition_id' => $edition->id, 'festival_portal_user_id' => $portalUser->id,
                'festival_category_id' => $categoryChanged ? $entry->festival_category_id : $category->id, 'code' => $entry->code ?? 'FEN-'.str()->upper(str()->random(12)),
                'entry_name' => $data['entry_name'], 'act_title' => $data['act_title'] ?? null,
                'act_description' => $data['act_description'] ?? null, 'comments' => $data['comments'] ?? null,
            ])->save();
            $sync = $participants->values()->mapWithKeys(fn (FestivalParticipant $participant, int $index): array => [$participant->id => [
                'account_id' => $edition->account_id, 'sort_order' => $index,
            ]])->all();
            $entry->participants()->sync($sync);
            $entry->refresh()->load('participants');

            if (! $wasExisting && $lockedPortalUser->registrant_type_locked_at === null) {
                $lockedPortalUser->forceFill(['registrant_type_locked_at' => $entry->created_at ?? now()])->save();
            }

            if ($categoryChanged) {
                $entry = $reassignCategory?->executeForApplicant($entry, $category, $portalUser)
                    ?? throw ValidationException::withMessages(['festival_category_id' => __('app.festival_category_unavailable')]);
            }
            $repriceCharges?->execute($entry);

            if (! $wasExisting) {
                $activity?->record($entry, 'entry.created', $edition, $portalUser);
            } else {
                $changedFields = collect(['entry_name', 'act_title', 'act_description', 'comments'])
                    ->filter(fn (string $field): bool => ($originalValues[$field] ?? null) !== $entry->getAttribute($field))
                    ->values();

                if ($participantIdsChanged) {
                    $changedFields->push('participants');
                }

                if ($changedFields->isNotEmpty()) {
                    $activity?->record($entry, 'entry.updated', $edition, $portalUser, [
                        'fields' => $changedFields->all(),
                    ]);
                }
            }

            return $entry;
        }, 3);
    }

    private function assertEntry(FestivalEntry $entry, FestivalPortalUser $portalUser): void
    {
        abort_unless($entry->festival_portal_user_id === $portalUser->id && $entry->account_id === $portalUser->account_id
            && $entry->edition()->publiclyVisible()->exists(), 404);
    }

    private function assertBaseDetailsMutable(FestivalEntry $entry, FestivalEntryWorkflowState $workflowState): void
    {
        $entry->loadMissing(['steps.workflowStep', 'edition']);
        if ($entry->steps->isEmpty()) {
            abort_unless($entry->status === FestivalEntryStatus::Draft, 409);

            return;
        }

        $firstState = $workflowState->forEntry($entry)->first();
        abort_unless($firstState && $firstState['mutable'], 409, $firstState['locked_reason'] ?? __('app.festival_step_locked_previous'));
    }

    /** @return array{Account, FestivalPortalUser} */
    private function context(Request $request, string $slug): array
    {
        $account = $request->attributes->get('festivalAccount');
        $portalUser = $request->user('festival');
        abort_unless($account instanceof Account && $account->slug === $slug && $portalUser instanceof FestivalPortalUser && $portalUser->account_id === $account->id, 404);

        return [$account, $portalUser];
    }
}
