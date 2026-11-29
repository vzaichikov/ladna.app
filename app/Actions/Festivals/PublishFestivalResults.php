<?php

namespace App\Actions\Festivals;

use App\Enums\FestivalCompetitionFormat;
use App\Enums\FestivalEntryStatus;
use App\Models\FestivalCategory;
use App\Models\FestivalEdition;
use App\Models\FestivalEntry;
use App\Models\FestivalJudgeAssignment;
use App\Models\FestivalPenalty;
use App\Models\FestivalResult;
use App\Models\FestivalRubric;
use App\Models\FestivalScoreSheet;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class PublishFestivalResults
{
    public function __construct(
        private readonly BuildFestivalResults $results,
        private readonly FestivalActivityRecorder $activity,
    ) {}

    /** Returns null for an incomplete category, zero when unchanged, or the published entry count. */
    public function execute(FestivalEdition $edition, FestivalCategory $category, User $actor): ?int
    {
        return DB::transaction(function () use ($edition, $category, $actor): ?int {
            FestivalEdition::query()->whereKey($edition->id)->lockForUpdate()->firstOrFail();
            $category = FestivalCategory::query()
                ->where('account_id', $edition->account_id)
                ->where('festival_edition_id', $edition->id)
                ->where('competition_format', FestivalCompetitionFormat::Scored)
                ->lockForUpdate()->findOrFail($category->id);
            $entryIds = FestivalEntry::query()
                ->where('festival_edition_id', $edition->id)
                ->where('festival_category_id', $category->id)
                ->orderBy('id')->lockForUpdate()->pluck('id');
            FestivalRubric::query()->where('festival_edition_id', $edition->id)->orderBy('id')->lockForUpdate()->get();
            FestivalJudgeAssignment::query()->where('festival_edition_id', $edition->id)->orderBy('id')->lockForUpdate()->get();
            FestivalScoreSheet::query()->whereIn('festival_entry_id', $entryIds)->orderBy('id')->lockForUpdate()->get();
            FestivalPenalty::query()->whereIn('festival_entry_id', $entryIds)->orderBy('id')->lockForUpdate()->get();

            $results = $this->results->execute($edition, $category);
            if (! $results['ready']) {
                return null;
            }

            $existing = FestivalResult::query()->whereIn('festival_entry_id', $entryIds)->lockForUpdate()->get()->keyBy('festival_entry_id');
            $unchanged = $existing->count() === $results['rows']->count()
                && $results['rows']->every(function (array $row) use ($existing): bool {
                    $result = $existing->get($row['entry']->id);

                    return $result?->published_at !== null
                        && $result->total_score === $row['total']
                        && $result->rank === $row['rank'];
                });
            if ($unchanged) {
                return 0;
            }

            $publishedAt = now();
            FestivalResult::query()->whereIn('festival_entry_id', $entryIds)
                ->whereNotIn('festival_entry_id', $results['rows']->pluck('entry.id'))->delete();
            foreach ($results['rows'] as $row) {
                FestivalResult::query()->updateOrCreate(['festival_entry_id' => $row['entry']->id], [
                    'account_id' => $edition->account_id,
                    'festival_edition_id' => $edition->id,
                    'total_score' => $row['total'],
                    'rank' => $row['rank'],
                    'medal' => match ($row['rank']) {
                        1 => 'gold', 2 => 'silver', 3 => 'bronze', default => null,
                    },
                    'publication_details' => [
                        'award_total' => $row['award_total'],
                        'rubric_deductions' => $row['deduction_total'],
                        'ad_hoc_penalties' => $row['ad_hoc_penalties'],
                    ],
                    'published_at' => $publishedAt,
                ]);
            }
            $this->activity->record($category, 'results.published', $edition, $actor, ['entries' => $results['rows']->count()]);

            return $results['rows']->count();
        }, 3);
    }

    /**
     * @param  list<int>|null  $categoryIds
     * @return array{published: int, unchanged: int, skipped: list<string>}
     */
    public function executeAll(FestivalEdition $edition, User $actor, ?array $categoryIds = null): array
    {
        $categories = $edition->categories()
            ->where('account_id', $edition->account_id)
            ->where('competition_format', FestivalCompetitionFormat::Scored)
            ->whereHas('entries', fn ($query) => $query->where('status', FestivalEntryStatus::Accepted))
            ->when($categoryIds !== null, fn ($query) => $query->whereIn('id', $categoryIds))
            ->orderBy('sort_order')->orderBy('id')->get();
        $summary = ['published' => 0, 'unchanged' => 0, 'skipped' => []];
        foreach ($categories as $category) {
            $count = $this->execute($edition, $category, $actor);
            if ($count === null) {
                $summary['skipped'][] = $category->name;
            } elseif ($count === 0) {
                $summary['unchanged']++;
            } else {
                $summary['published']++;
            }
        }

        return $summary;
    }
}
