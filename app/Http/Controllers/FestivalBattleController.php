<?php

namespace App\Http\Controllers;

use App\Actions\Festivals\ControlFestivalBattles;
use App\Actions\Festivals\FinalizeFestivalBattleMatch;
use App\Actions\Festivals\GenerateFestivalBattleBracket;
use App\Actions\Festivals\ManageManualFestivalBattles;
use App\Actions\Festivals\QuickAddFestivalBattleParticipant;
use App\Actions\Festivals\SetFestivalBattleElimination;
use App\Actions\Festivals\UpdateFestivalBattleRound;
use App\Enums\FestivalBattleMatchStatus;
use App\Enums\FestivalCompetitionFormat;
use App\Enums\FestivalEntryStatus;
use App\Http\Requests\ControlFestivalBattlesRequest;
use App\Http\Requests\FinalizeFestivalBattleMatchRequest;
use App\Http\Requests\GenerateFestivalBattleBracketRequest;
use App\Http\Requests\SaveFestivalBattleBracketRequest;
use App\Http\Requests\SaveManualFestivalBattleMatchRequest;
use App\Http\Requests\SaveManualFestivalBattleRoundRequest;
use App\Http\Requests\StoreFestivalBattleParticipantRequest;
use App\Http\Requests\UpdateFestivalBattleEliminationRequest;
use App\Http\Requests\UpdateFestivalBattleRoundRequest;
use App\Models\Account;
use App\Models\FestivalBattleMatch;
use App\Models\FestivalBattleRound;
use App\Models\FestivalCategory;
use App\Models\FestivalEdition;
use App\Models\FestivalEntry;
use App\Models\FestivalJudgeAssignment;
use App\Support\Festivals\FestivalWorkspaceAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class FestivalBattleController extends Controller
{
    public function __construct(private readonly FestivalWorkspaceAccess $workspaceAccess) {}

    public function index(Request $request, Account $account, FestivalEdition $festivalEdition): View
    {
        $permissions = $this->managerPermissions($request, $account, $festivalEdition);
        $categories = $festivalEdition->categories()
            ->where('competition_format', FestivalCompetitionFormat::Knockout->value)
            ->where('is_active', true)
            ->get();
        $matches = FestivalBattleMatch::query()
            ->where('account_id', $account->id)
            ->where('festival_edition_id', $festivalEdition->id)
            ->whereIn('festival_category_id', $categories->modelKeys())
            ->whereNull('festival_battle_round_id')
            ->with(['entryA', 'entryB', 'winner'])
            ->withCount('votes')
            ->orderBy('round')
            ->orderBy('position')
            ->get()
            ->groupBy('festival_category_id');
        $judgeCounts = FestivalJudgeAssignment::query()
            ->where('festival_judge_assignments.account_id', $account->id)
            ->where('festival_judge_assignments.festival_edition_id', $festivalEdition->id)
            ->where('festival_judge_assignments.is_active', true)
            ->join('festival_category_judge_assignment as category_assignment', 'category_assignment.festival_judge_assignment_id', '=', 'festival_judge_assignments.id')
            ->whereIn('category_assignment.festival_category_id', $categories->modelKeys())
            ->selectRaw('category_assignment.festival_category_id, count(*) as aggregate')
            ->groupBy('category_assignment.festival_category_id')
            ->pluck('aggregate', 'festival_category_id');

        return view('festivals.staff.judging.battles', [
            'account' => $account,
            'edition' => $festivalEdition,
            'categories' => $categories,
            'battleEntries' => FestivalEntry::query()->where('account_id', $account->id)
                ->where('festival_edition_id', $festivalEdition->id)->whereIn('festival_category_id', $categories->modelKeys())
                ->where(fn ($query) => $query->where('status', FestivalEntryStatus::Accepted)->orWhere('battle_eliminated', true))
                ->orderBy('entry_name')->orderBy('id')->get(['id', 'festival_category_id', 'entry_name', 'code', 'battle_eliminated'])
                ->groupBy('festival_category_id'),
            'matchesByCategory' => $matches,
            'manualRoundsByCategory' => FestivalBattleRound::query()->where('account_id', $account->id)
                ->where('festival_edition_id', $festivalEdition->id)
                ->whereIn('festival_category_id', $categories->modelKeys())
                ->with(['matches' => fn ($query) => $query->with(['entryA', 'entryB', 'winner'])->withCount('votes')->orderBy('position')])
                ->orderByDesc('number')->get()->groupBy('festival_category_id'),
            'lockedCategories' => $matches->map(fn (Collection $matches): bool => $this->bracketLocked($matches) || $matches->contains('id', $festivalEdition->active_battle_match_id)),
            'currentRounds' => $matches->map(fn (Collection $matches): ?int => $matches->where('status', '!=', FestivalBattleMatchStatus::Completed)->min('round')),
            'judgeCounts' => $judgeCounts,
            'workspacePermissions' => $permissions,
        ]);
    }

    public function edit(Request $request, Account $account, FestivalEdition $festivalEdition, FestivalCategory $festivalCategory): View
    {
        $permissions = $this->managerPermissions($request, $account, $festivalEdition);
        $this->assertCategory($account, $festivalEdition, $festivalCategory);
        abort_if($festivalEdition->manual_battle_control, 404);
        abort_unless($festivalCategory->is_active && $festivalCategory->competition_format === FestivalCompetitionFormat::Knockout, 404);
        $entries = FestivalEntry::query()
            ->where('account_id', $account->id)
            ->where('festival_edition_id', $festivalEdition->id)
            ->where('festival_category_id', $festivalCategory->id)
            ->eligibleForBattle()
            ->orderBy('id')
            ->get(['id', 'entry_name', 'code']);
        $matches = FestivalBattleMatch::query()->where('account_id', $account->id)
            ->where('festival_edition_id', $festivalEdition->id)->where('festival_category_id', $festivalCategory->id)
            ->whereNull('festival_battle_round_id')
            ->withCount('votes')->orderBy('round')->orderBy('position')->get();
        $bracketSize = 2;
        while ($bracketSize < $entries->count()) {
            $bracketSize *= 2;
        }
        $pairCount = intdiv($bracketSize, 2);
        $firstRound = $matches->where('round', 1)->values();
        $reuseFirstRound = $firstRound->count() === $pairCount && $firstRound->every(fn (FestivalBattleMatch $match): bool => ($match->entry_a_id === null || $entries->contains('id', $match->entry_a_id))
            && ($match->entry_b_id === null || $entries->contains('id', $match->entry_b_id)));
        $pairs = collect(range(0, $pairCount - 1))->map(fn (int $index): array => [
            'entry_a_id' => $reuseFirstRound ? $firstRound[$index]->entry_a_id : $entries->get($index)?->id,
            'entry_b_id' => $reuseFirstRound ? $firstRound[$index]->entry_b_id : $entries->get($pairCount + $index)?->id,
        ])->all();

        return view('festivals.staff.judging.battle-pairs', [
            'account' => $account,
            'edition' => $festivalEdition,
            'category' => $festivalCategory,
            'entries' => $entries,
            'pairs' => $pairs,
            'locked' => $this->bracketLocked($matches) || $matches->contains('id', $festivalEdition->active_battle_match_id),
            'hasBracket' => $matches->isNotEmpty(),
            'workspacePermissions' => $permissions,
        ]);
    }

    public function update(SaveFestivalBattleBracketRequest $request, Account $account, FestivalEdition $festivalEdition, FestivalCategory $festivalCategory, GenerateFestivalBattleBracket $generate): RedirectResponse
    {
        $this->managerPermissions($request, $account, $festivalEdition);
        $this->assertCategory($account, $festivalEdition, $festivalCategory);
        $generate->execute($festivalEdition, $festivalCategory, $request->user(), regenerate: true, pairs: $request->validated('pairs'));

        return to_route('dashboard.accounts.festivals.judging.battles.index', [$account, $festivalEdition])
            ->with('status', __('app.festival_battle_bracket_saved'));
    }

    public function control(ControlFestivalBattlesRequest $request, Account $account, FestivalEdition $festivalEdition, ControlFestivalBattles $control): RedirectResponse
    {
        $this->managerPermissions($request, $account, $festivalEdition);
        $control->execute($festivalEdition, $request->user(), $request->boolean('manual'), $request->filled('match_id') ? $request->integer('match_id') : null);

        return to_route('dashboard.accounts.festivals.judging.battles.index', [$account, $festivalEdition])->with('status', __('app.festival_battle_control_saved'));
    }

    public function createManualRound(Request $request, Account $account, FestivalEdition $festivalEdition, FestivalCategory $festivalCategory): View
    {
        $permissions = $this->managerPermissions($request, $account, $festivalEdition);
        $this->assertCategory($account, $festivalEdition, $festivalCategory);
        abort_unless($festivalEdition->manual_battle_control && $festivalCategory->is_active && $festivalCategory->competition_format === FestivalCompetitionFormat::Knockout, 404);

        return view('festivals.staff.judging.manual-battle-round', [
            'account' => $account, 'edition' => $festivalEdition, 'category' => $festivalCategory,
            'battleRound' => null, 'workspacePermissions' => $permissions,
        ]);
    }

    public function storeManualRound(SaveManualFestivalBattleRoundRequest $request, Account $account, FestivalEdition $festivalEdition, FestivalCategory $festivalCategory, ManageManualFestivalBattles $manual): RedirectResponse
    {
        $this->managerPermissions($request, $account, $festivalEdition);
        $this->assertCategory($account, $festivalEdition, $festivalCategory);
        $round = $manual->startRound($festivalEdition, $festivalCategory, $request->user(), $request->boolean('is_final'));

        return to_route('dashboard.accounts.festivals.judging.battles.manual.matches.create', [$account, $festivalEdition, $round])
            ->with('status', __('app.festival_battle_round_started'));
    }

    public function editManualRound(Request $request, Account $account, FestivalEdition $festivalEdition, FestivalBattleRound $festivalBattleRound): View
    {
        $permissions = $this->managerPermissions($request, $account, $festivalEdition);
        $this->assertManualRound($account, $festivalEdition, $festivalBattleRound);

        return view('festivals.staff.judging.manual-battle-round', [
            'account' => $account, 'edition' => $festivalEdition, 'category' => $festivalBattleRound->category,
            'battleRound' => $festivalBattleRound, 'workspacePermissions' => $permissions,
        ]);
    }

    public function updateManualRound(SaveManualFestivalBattleRoundRequest $request, Account $account, FestivalEdition $festivalEdition, FestivalBattleRound $festivalBattleRound, ManageManualFestivalBattles $manual): RedirectResponse
    {
        $this->managerPermissions($request, $account, $festivalEdition);
        $this->assertManualRound($account, $festivalEdition, $festivalBattleRound);
        $manual->updateRound($festivalEdition, $festivalBattleRound, $request->user(), $request->boolean('is_final'));

        return to_route('dashboard.accounts.festivals.judging.battles.index', [$account, $festivalEdition])->with('status', __('app.festival_battle_control_saved'));
    }

    public function closeManualRound(Request $request, Account $account, FestivalEdition $festivalEdition, FestivalBattleRound $festivalBattleRound, ManageManualFestivalBattles $manual): RedirectResponse
    {
        $this->managerPermissions($request, $account, $festivalEdition);
        $this->assertManualRound($account, $festivalEdition, $festivalBattleRound);
        $manual->closeRound($festivalEdition, $festivalBattleRound, $request->user());

        return to_route('dashboard.accounts.festivals.judging.battles.index', [$account, $festivalEdition])->with('status', __('app.festival_battle_round_closed'));
    }

    public function reopenManualRound(Request $request, Account $account, FestivalEdition $festivalEdition, FestivalBattleRound $festivalBattleRound, ManageManualFestivalBattles $manual): RedirectResponse
    {
        $this->managerPermissions($request, $account, $festivalEdition);
        $this->assertManualRound($account, $festivalEdition, $festivalBattleRound);
        $manual->reopenRound($festivalEdition, $festivalBattleRound, $request->user());

        return to_route('dashboard.accounts.festivals.judging.battles.index', [$account, $festivalEdition])->with('status', __('app.festival_battle_round_reopened'));
    }

    public function createManualMatch(Request $request, Account $account, FestivalEdition $festivalEdition, FestivalBattleRound $festivalBattleRound): View
    {
        $permissions = $this->managerPermissions($request, $account, $festivalEdition);
        $this->assertManualRound($account, $festivalEdition, $festivalBattleRound);
        abort_if($festivalBattleRound->closed_at !== null, 409, __('app.festival_battle_manual_round_closed'));

        return $this->manualMatchForm($account, $festivalEdition, $festivalBattleRound, $permissions);
    }

    public function storeManualMatch(SaveManualFestivalBattleMatchRequest $request, Account $account, FestivalEdition $festivalEdition, FestivalBattleRound $festivalBattleRound, ManageManualFestivalBattles $manual): RedirectResponse
    {
        $this->managerPermissions($request, $account, $festivalEdition);
        $this->assertManualRound($account, $festivalEdition, $festivalBattleRound);
        $manual->saveMatch($festivalEdition, $festivalBattleRound, $request->user(), $request->integer('entry_a_id'), $request->integer('entry_b_id'));

        return to_route('dashboard.accounts.festivals.judging.battles.index', [$account, $festivalEdition])->with('status', __('app.festival_battle_pair_called'));
    }

    public function editManualMatch(Request $request, Account $account, FestivalEdition $festivalEdition, FestivalBattleMatch $festivalBattleMatch): View
    {
        $permissions = $this->managerPermissions($request, $account, $festivalEdition);
        $this->assertMatch($account, $festivalEdition, $festivalBattleMatch);
        abort_unless($festivalBattleMatch->festival_battle_round_id, 404);
        $this->assertManualRound($account, $festivalEdition, $festivalBattleMatch->manualRound);
        abort_if($festivalBattleMatch->status === FestivalBattleMatchStatus::Completed, 409, __('app.festival_battle_completed_immutable'));

        return $this->manualMatchForm($account, $festivalEdition, $festivalBattleMatch->manualRound, $permissions, $festivalBattleMatch);
    }

    public function updateManualMatch(SaveManualFestivalBattleMatchRequest $request, Account $account, FestivalEdition $festivalEdition, FestivalBattleMatch $festivalBattleMatch, ManageManualFestivalBattles $manual): RedirectResponse
    {
        $this->managerPermissions($request, $account, $festivalEdition);
        $this->assertMatch($account, $festivalEdition, $festivalBattleMatch);
        abort_unless($festivalBattleMatch->festival_battle_round_id, 404);
        $this->assertManualRound($account, $festivalEdition, $festivalBattleMatch->manualRound);
        $manual->saveMatch($festivalEdition, $festivalBattleMatch->manualRound, $request->user(), $request->integer('entry_a_id'), $request->integer('entry_b_id'), $festivalBattleMatch);

        return to_route('dashboard.accounts.festivals.judging.battles.index', [$account, $festivalEdition])->with('status', __('app.festival_battle_pair_called'));
    }

    public function removeManualMatch(Request $request, Account $account, FestivalEdition $festivalEdition, FestivalBattleMatch $festivalBattleMatch, ManageManualFestivalBattles $manual): RedirectResponse
    {
        $this->managerPermissions($request, $account, $festivalEdition);
        $this->assertMatch($account, $festivalEdition, $festivalBattleMatch);
        $manual->removeMatch($festivalEdition, $festivalBattleMatch, $request->user());

        return to_route('dashboard.accounts.festivals.judging.battles.index', [$account, $festivalEdition])->with('status', __('app.festival_battle_pair_deleted'));
    }

    public function updateElimination(UpdateFestivalBattleEliminationRequest $request, Account $account, FestivalEdition $festivalEdition, FestivalEntry $festivalEntry, SetFestivalBattleElimination $elimination): JsonResponse|RedirectResponse
    {
        $this->managerPermissions($request, $account, $festivalEdition);
        $entry = $elimination->execute($festivalEdition, $festivalEntry, $request->user(), (bool) $request->validated('eliminated'));
        $message = __('app.festival_battle_elimination_saved');

        return $request->expectsJson()
            ? response()->json(['message' => $message, 'eliminated' => $entry->battle_eliminated])
            : to_route('dashboard.accounts.festivals.judging.battles.index', [$account, $festivalEdition])->with('status', $message);
    }

    public function createParticipant(Request $request, Account $account, FestivalEdition $festivalEdition): View
    {
        $permissions = $this->managerPermissions($request, $account, $festivalEdition);

        return view('festivals.staff.judging.battle-participant-create', [
            'account' => $account,
            'edition' => $festivalEdition,
            'categories' => $festivalEdition->categories()->where('account_id', $account->id)
                ->where('competition_format', FestivalCompetitionFormat::Knockout->value)
                ->where('is_active', true)->orderBy('name')->orderBy('id')->get(),
            'workspacePermissions' => $permissions,
        ]);
    }

    public function storeParticipant(StoreFestivalBattleParticipantRequest $request, Account $account, FestivalEdition $festivalEdition, QuickAddFestivalBattleParticipant $add): RedirectResponse
    {
        $this->managerPermissions($request, $account, $festivalEdition);
        $category = $festivalEdition->categories()->where('account_id', $account->id)
            ->where('competition_format', FestivalCompetitionFormat::Knockout->value)
            ->where('is_active', true)->findOrFail($request->validated('category_id'));
        $add->execute($festivalEdition, $category, $request->user(), $request->validated('name'));

        return to_route('dashboard.accounts.festivals.judging.battles.index', [$account, $festivalEdition])
            ->with('status', __('app.festival_battle_quick_added'));
    }

    public function quickAddEntry(StoreFestivalBattleParticipantRequest $request, Account $account, FestivalEdition $festivalEdition, FestivalCategory $festivalCategory, QuickAddFestivalBattleParticipant $add): RedirectResponse
    {
        $this->managerPermissions($request, $account, $festivalEdition);
        $this->assertCategory($account, $festivalEdition, $festivalCategory);
        $round = DB::transaction(function () use ($request, $account, $festivalEdition, $festivalCategory, $add): ?FestivalBattleRound {
            $edition = FestivalEdition::query()->whereKey($festivalEdition->id)->lockForUpdate()->firstOrFail();
            $round = $request->filled('round_id') ? FestivalBattleRound::query()
                ->where('account_id', $account->id)->where('festival_edition_id', $edition->id)
                ->where('festival_category_id', $festivalCategory->id)->lockForUpdate()->findOrFail($request->integer('round_id')) : null;
            if ($round) {
                $this->assertManualRound($account, $edition, $round);
                abort_if($round->closed_at !== null, 409, __('app.festival_battle_manual_round_closed'));
            }
            $add->execute($edition, $festivalCategory, $request->user(), $request->validated('name'));

            return $round;
        });

        return ($round
            ? to_route('dashboard.accounts.festivals.judging.battles.manual.matches.create', [$account, $festivalEdition, $round])
            : to_route('dashboard.accounts.festivals.judging.battles.index', [$account, $festivalEdition]))
            ->with('status', __('app.festival_battle_quick_added'));
    }

    /** @param array<string, bool> $permissions */
    private function manualMatchForm(Account $account, FestivalEdition $edition, FestivalBattleRound $round, array $permissions, ?FestivalBattleMatch $match = null): View
    {
        return view('festivals.staff.judging.manual-battle-match', [
            'account' => $account, 'edition' => $edition, 'battleRound' => $round, 'category' => $round->category, 'match' => $match,
            'entries' => FestivalEntry::query()->where('account_id', $account->id)->where('festival_edition_id', $edition->id)
                ->where('festival_category_id', $round->festival_category_id)->where('status', FestivalEntryStatus::Accepted)
                ->where('battle_eliminated', false)
                ->orderBy('entry_name')->orderBy('id')->get(['id', 'entry_name', 'code']),
            'participatedEntryIds' => $round->matches()
                ->where('account_id', $account->id)->where('festival_edition_id', $edition->id)
                ->where('status', FestivalBattleMatchStatus::Completed)
                ->get(['entry_a_id', 'entry_b_id'])
                ->flatMap(fn (FestivalBattleMatch $battle): array => [$battle->entry_a_id, $battle->entry_b_id])
                ->filter()->unique()->values(),
            'workspacePermissions' => $permissions,
        ]);
    }

    private function assertManualRound(Account $account, FestivalEdition $edition, FestivalBattleRound $round): void
    {
        abort_unless($edition->manual_battle_control && $round->account_id === $account->id && $round->festival_edition_id === $edition->id, 404);
    }

    public function editRound(Request $request, Account $account, FestivalEdition $festivalEdition, FestivalCategory $festivalCategory, int $round): View
    {
        $permissions = $this->managerPermissions($request, $account, $festivalEdition);
        $this->assertCategory($account, $festivalEdition, $festivalCategory);
        abort_if($festivalEdition->manual_battle_control, 404);
        abort_unless($festivalCategory->is_active && $festivalCategory->competition_format === FestivalCompetitionFormat::Knockout, 404);
        $matches = FestivalBattleMatch::query()->where('account_id', $account->id)->where('festival_edition_id', $festivalEdition->id)
            ->where('festival_category_id', $festivalCategory->id)->whereNull('festival_battle_round_id')->with(['entryA', 'entryB'])->withCount('votes')->orderBy('position')->get();
        $protectedByResults = fn (FestivalBattleMatch $match): bool => $this->bracketLocked(collect([$match])) || $match->id === $festivalEdition->active_battle_match_id;
        $protected = fn (FestivalBattleMatch $match): bool => $protectedByResults($match)
            || $match->entryA?->battle_eliminated || $match->entryB?->battle_eliminated;
        $currentRound = $matches->where('status', '!=', FestivalBattleMatchStatus::Completed)->min('round');
        $locked = $round !== $currentRound || $matches->where('round', '>', $round)->contains($protected);
        $editable = $matches->where('round', $round)->reject($protected)->values();
        $entryIds = $editable->flatMap(fn (FestivalBattleMatch $match): array => [$match->entry_a_id, $match->entry_b_id])->filter()->unique();

        return view('festivals.staff.judging.battle-pairs', [
            'account' => $account, 'edition' => $festivalEdition, 'category' => $festivalCategory,
            'entries' => FestivalEntry::query()->where('account_id', $account->id)->where('festival_edition_id', $festivalEdition->id)->where('festival_category_id', $festivalCategory->id)->whereKey($entryIds)->orderBy('id')->get(['id', 'entry_name', 'code']),
            'pairs' => $editable->map(fn (FestivalBattleMatch $match): array => ['match_id' => $match->id, 'position' => $match->position, 'entry_a_id' => $match->entry_a_id, 'entry_b_id' => $match->entry_b_id])->all(),
            'locked' => $locked || $editable->isEmpty(), 'hasBracket' => true, 'round' => $round,
            'frozenMatches' => $matches->where('round', $round)->filter($protected),
            'eliminationLockedMatchIds' => $matches->where('round', $round)
                ->filter(fn (FestivalBattleMatch $match): bool => $protected($match) && ! $protectedByResults($match))->pluck('id'),
            'workspacePermissions' => $permissions,
        ]);
    }

    public function updateRound(UpdateFestivalBattleRoundRequest $request, Account $account, FestivalEdition $festivalEdition, FestivalCategory $festivalCategory, int $round, UpdateFestivalBattleRound $update): RedirectResponse
    {
        $this->managerPermissions($request, $account, $festivalEdition);
        $this->assertCategory($account, $festivalEdition, $festivalCategory);
        $update->execute($festivalEdition, $festivalCategory, $request->user(), $round, $request->validated('pairs'));

        return to_route('dashboard.accounts.festivals.judging.battles.index', [$account, $festivalEdition])->with('status', __('app.festival_battle_bracket_saved'));
    }

    /** @param Collection<int, FestivalBattleMatch> $matches */
    private function bracketLocked(Collection $matches): bool
    {
        return $matches->contains(fn (FestivalBattleMatch $match): bool => $match->votes_count > 0
            || $match->audience_votes_a !== null || $match->audience_votes_b !== null
            || ($match->status === FestivalBattleMatchStatus::Completed && $match->entry_a_id !== null && $match->entry_b_id !== null));
    }

    public function generate(
        GenerateFestivalBattleBracketRequest $request,
        Account $account,
        FestivalEdition $festivalEdition,
        FestivalCategory $festivalCategory,
        GenerateFestivalBattleBracket $generate,
    ): RedirectResponse {
        $this->managerPermissions($request, $account, $festivalEdition);
        $this->assertCategory($account, $festivalEdition, $festivalCategory);
        $generate->execute($festivalEdition, $festivalCategory, $request->user(), $request->boolean('regenerate'));

        return back()->with('status', __('app.festival_battle_bracket_saved'));
    }

    public function finalize(
        FinalizeFestivalBattleMatchRequest $request,
        Account $account,
        FestivalEdition $festivalEdition,
        FestivalBattleMatch $festivalBattleMatch,
        FinalizeFestivalBattleMatch $finalize,
    ): RedirectResponse {
        $this->managerPermissions($request, $account, $festivalEdition);
        $this->assertMatch($account, $festivalEdition, $festivalBattleMatch);
        $data = $request->validated();
        $finalize->execute(
            $festivalBattleMatch,
            (int) $data['audience_votes_a'],
            (int) $data['audience_votes_b'],
            $request->user(),
            isset($data['tie_winner_entry_id']) ? (int) $data['tie_winner_entry_id'] : null,
            $data['tie_break_reason'] ?? null,
        );

        return back()->with('status', __('app.festival_battle_match_finalized'));
    }

    /** @return array{manage: bool, registrations: bool, schedule: bool, finance: bool, judging: bool, ticket_check_in: bool} */
    private function managerPermissions(Request $request, Account $account, FestivalEdition $edition): array
    {
        abort_unless($edition->account_id === $account->id, 404);
        $permissions = $this->workspaceAccess->permissions($request->user(), $account, $edition);
        abort_unless($permissions['manage'], 403);

        return $permissions;
    }

    private function assertCategory(Account $account, FestivalEdition $edition, FestivalCategory $category): void
    {
        abort_unless($category->account_id === $account->id && $category->festival_edition_id === $edition->id, 404);
    }

    private function assertMatch(Account $account, FestivalEdition $edition, FestivalBattleMatch $match): void
    {
        abort_unless($match->account_id === $account->id && $match->festival_edition_id === $edition->id, 404);
    }
}
