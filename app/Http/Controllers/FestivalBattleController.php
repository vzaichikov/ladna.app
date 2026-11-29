<?php

namespace App\Http\Controllers;

use App\Actions\Festivals\ControlFestivalBattles;
use App\Actions\Festivals\FinalizeFestivalBattleMatch;
use App\Actions\Festivals\GenerateFestivalBattleBracket;
use App\Actions\Festivals\UpdateFestivalBattleRound;
use App\Enums\FestivalBattleMatchStatus;
use App\Enums\FestivalCompetitionFormat;
use App\Http\Requests\ControlFestivalBattlesRequest;
use App\Http\Requests\FinalizeFestivalBattleMatchRequest;
use App\Http\Requests\GenerateFestivalBattleBracketRequest;
use App\Http\Requests\SaveFestivalBattleBracketRequest;
use App\Http\Requests\UpdateFestivalBattleRoundRequest;
use App\Models\Account;
use App\Models\FestivalBattleMatch;
use App\Models\FestivalCategory;
use App\Models\FestivalEdition;
use App\Models\FestivalEntry;
use App\Models\FestivalJudgeAssignment;
use App\Support\Festivals\FestivalWorkspaceAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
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
            'matchesByCategory' => $matches,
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
            ->withCount('votes')->orderBy('round')->orderBy('position')->get();
        $bracketSize = 2;
        while ($bracketSize < $entries->count()) {
            $bracketSize *= 2;
        }
        $pairCount = intdiv($bracketSize, 2);
        $firstRound = $matches->where('round', 1)->values();
        $pairs = collect(range(0, $pairCount - 1))->map(fn (int $index): array => [
            'entry_a_id' => $firstRound->count() === $pairCount ? $firstRound[$index]->entry_a_id : $entries->get($index)?->id,
            'entry_b_id' => $firstRound->count() === $pairCount ? $firstRound[$index]->entry_b_id : $entries->get($pairCount + $index)?->id,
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

    public function editRound(Request $request, Account $account, FestivalEdition $festivalEdition, FestivalCategory $festivalCategory, int $round): View
    {
        $permissions = $this->managerPermissions($request, $account, $festivalEdition);
        $this->assertCategory($account, $festivalEdition, $festivalCategory);
        abort_unless($festivalCategory->is_active && $festivalCategory->competition_format === FestivalCompetitionFormat::Knockout, 404);
        $matches = FestivalBattleMatch::query()->where('account_id', $account->id)->where('festival_edition_id', $festivalEdition->id)
            ->where('festival_category_id', $festivalCategory->id)->with(['entryA', 'entryB'])->withCount('votes')->orderBy('position')->get();
        $protected = fn (FestivalBattleMatch $match): bool => $this->bracketLocked(collect([$match])) || $match->id === $festivalEdition->active_battle_match_id;
        $currentRound = $matches->where('status', '!=', FestivalBattleMatchStatus::Completed)->min('round');
        $locked = ! $festivalEdition->manual_battle_control || $round !== $currentRound || $matches->where('round', '>', $round)->contains($protected);
        $editable = $matches->where('round', $round)->reject($protected)->values();
        $entryIds = $editable->flatMap(fn (FestivalBattleMatch $match): array => [$match->entry_a_id, $match->entry_b_id])->filter()->unique();

        return view('festivals.staff.judging.battle-pairs', [
            'account' => $account, 'edition' => $festivalEdition, 'category' => $festivalCategory,
            'entries' => FestivalEntry::query()->where('account_id', $account->id)->where('festival_edition_id', $festivalEdition->id)->where('festival_category_id', $festivalCategory->id)->whereKey($entryIds)->orderBy('id')->get(['id', 'entry_name', 'code']),
            'pairs' => $editable->map(fn (FestivalBattleMatch $match): array => ['match_id' => $match->id, 'position' => $match->position, 'entry_a_id' => $match->entry_a_id, 'entry_b_id' => $match->entry_b_id])->all(),
            'locked' => $locked || $editable->isEmpty(), 'hasBracket' => true, 'round' => $round,
            'frozenMatches' => $matches->where('round', $round)->filter($protected),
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
