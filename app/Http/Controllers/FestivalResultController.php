<?php

namespace App\Http\Controllers;

use App\Actions\Festivals\BuildFestivalResults;
use App\Actions\Festivals\PublishFestivalResults;
use App\Enums\FestivalCompetitionFormat;
use App\Enums\FestivalEntryStatus;
use App\Models\Account;
use App\Models\FestivalCategory;
use App\Models\FestivalEdition;
use App\Models\FestivalResult;
use App\Support\Festivals\FestivalProgramOrder;
use App\Support\Festivals\FestivalResultTableAccess;
use App\Support\Festivals\FestivalWorkspaceAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class FestivalResultController extends Controller
{
    public function __construct(
        private readonly FestivalProgramOrder $programOrder,
        private readonly FestivalWorkspaceAccess $workspaceAccess,
        private readonly FestivalResultTableAccess $tableAccess,
    ) {}

    public function index(Request $request, Account $account, FestivalEdition $festivalEdition): View
    {
        $permissions = $this->viewPermissions($request, $account, $festivalEdition);
        $headAssignment = ($account->isOwnedBy($request->user()) ? null : $this->tableAccess->staffAssignment($request->user(), $festivalEdition));
        $filters = [
            'q' => $request->string('q')->trim()->toString(),
        ];

        $categories = $festivalEdition->categories()
            ->with('direction')
            ->withCount([
                'entries as accepted_entries_count' => fn ($query) => $query->where('status', FestivalEntryStatus::Accepted->value),
            ])
            ->where('competition_format', FestivalCompetitionFormat::Scored->value)
            ->when($headAssignment, fn ($query) => $query->whereIn('id', $headAssignment->categories->modelKeys()))
            ->when($filters['q'] !== '', fn ($query) => $query->where('name', 'like', '%'.$filters['q'].'%'))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->paginate(20)
            ->withQueryString();

        return view('festivals.staff.judging.results', [
            'account' => $account,
            'edition' => $festivalEdition,
            'categories' => $categories,
            'filters' => $filters,
            'hasFilters' => $filters['q'] !== '',
            'canPublish' => $this->tableAccess->canStaffEdit($request->user(), $account, $festivalEdition),
            'workspacePermissions' => $permissions,
        ]);
    }

    public function show(Request $request, Account $account, FestivalEdition $festivalEdition, FestivalCategory $festivalCategory, BuildFestivalResults $results): View|Response
    {
        $permissions = $this->viewPermissions($request, $account, $festivalEdition);
        $this->assertCategory($account, $festivalEdition, $festivalCategory);
        abort_unless($this->tableAccess->categoryAllowed(($account->isOwnedBy($request->user()) ? null : $this->tableAccess->staffAssignment($request->user(), $festivalEdition)), $festivalCategory), 403);
        $program = $this->programOrder->judgingEntries($festivalEdition);
        $resultData = $results->execute($festivalEdition, $festivalCategory);

        $data = [
            'account' => $account,
            'edition' => $festivalEdition,
            'category' => $festivalCategory->loadMissing('direction'),
            'results' => $resultData,
            'canPublish' => $this->tableAccess->canStaffEdit($request->user(), $account, $festivalEdition),
            'isPublished' => $resultData['rows']->isNotEmpty() && FestivalResult::query()
                ->whereIn('festival_entry_id', $resultData['rows']->pluck('entry.id'))
                ->whereNotNull('published_at')->count() === $resultData['rows']->count(),
            'program' => $program,
            'fragmentUrl' => route('dashboard.accounts.festivals.judging.results.show', [$account, $festivalEdition, $festivalCategory]).'?fragment=1',
            'workspacePermissions' => $permissions,
        ];

        if ($request->boolean('fragment')) {
            return response()
                ->view('festivals.staff.judging._result-list', $data)
                ->header('Cache-Control', 'private, no-store, max-age=0')
                ->header('Pragma', 'no-cache');
        }

        return view('festivals.staff.judging.result', $data);
    }

    public function publish(Request $request, Account $account, FestivalEdition $festivalEdition, FestivalCategory $festivalCategory, PublishFestivalResults $publish): RedirectResponse
    {
        $this->viewPermissions($request, $account, $festivalEdition);
        $this->assertCategory($account, $festivalEdition, $festivalCategory);
        abort_unless($this->tableAccess->canStaffEdit($request->user(), $account, $festivalEdition), 403);
        abort_unless($this->tableAccess->categoryAllowed(($account->isOwnedBy($request->user()) ? null : $this->tableAccess->staffAssignment($request->user(), $festivalEdition)), $festivalCategory), 403);

        $count = $publish->execute($festivalEdition, $festivalCategory, $request->user());
        if ($count === null) {
            throw ValidationException::withMessages(['results' => __('app.festival_results_publish_incomplete')]);
        }

        return to_route('dashboard.accounts.festivals.judging.results.show', [$account, $festivalEdition, $festivalCategory])
            ->with('status', __('app.festival_results_published'));
    }

    public function publishAll(Request $request, Account $account, FestivalEdition $festivalEdition, PublishFestivalResults $publish): RedirectResponse
    {
        $this->viewPermissions($request, $account, $festivalEdition);
        abort_unless($this->tableAccess->canStaffEdit($request->user(), $account, $festivalEdition), 403);
        $assignment = ($account->isOwnedBy($request->user()) ? null : $this->tableAccess->staffAssignment($request->user(), $festivalEdition));
        $summary = $publish->executeAll($festivalEdition, $request->user(), $assignment?->categories->modelKeys());
        $message = __('app.festival_results_publish_all_summary', ['published' => $summary['published'], 'unchanged' => $summary['unchanged']]);
        if ($summary['skipped'] !== []) {
            $message .= ' '.__('app.festival_results_publish_skipped', ['categories' => implode(', ', $summary['skipped'])]);
        }

        return to_route('dashboard.accounts.festivals.judging.results.index', [$account, $festivalEdition])->with('status', $message);
    }

    private function assertCategory(Account $account, FestivalEdition $edition, FestivalCategory $category): void
    {
        abort_unless(
            $category->account_id === $account->id
                && $category->festival_edition_id === $edition->id
                && $category->competition_format === FestivalCompetitionFormat::Scored,
            404,
        );
    }

    /** @return array{manage: bool, registrations: bool, schedule: bool, finance: bool, judging: bool, ticket_check_in: bool} */
    private function viewPermissions(Request $request, Account $account, FestivalEdition $edition): array
    {
        abort_unless($edition->account_id === $account->id, 404);
        $permissions = $this->workspaceAccess->permissions($request->user(), $account, $edition);
        abort_unless($this->tableAccess->canStaffView($request->user(), $account, $edition), 403);

        return $permissions;
    }
}
