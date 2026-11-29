<?php

namespace App\Support\Festivals;

use App\Models\FestivalEntry;
use App\Models\FestivalJudgeAssignment;
use App\Models\FestivalScoreSheet;
use Illuminate\Support\Collection;

class FestivalParticipantResult
{
    public function __construct(private readonly FestivalJudgingCriteria $criteria) {}

    /** @return Collection<int, array{sheet: FestivalScoreSheet, sections: Collection}> */
    public function judges(FestivalEntry $entry): Collection
    {
        if (! $entry->result?->published_at) {
            return collect();
        }

        $rubric = $this->criteria->rubricForCategory($entry->edition, $entry->category);
        if (! $rubric) {
            return collect();
        }

        $rubric->load('sections.criteria');
        $assignments = $this->criteria->activeAssignments($entry->category)
            ->filter(fn (FestivalJudgeAssignment $assignment): bool => $this->criteria->sectionsFor($assignment, $rubric)->isNotEmpty());
        $sheets = $entry->scoreSheets()
            ->where('account_id', $entry->account_id)
            ->where('festival_rubric_id', $rubric->id)
            ->whereIn('festival_judge_assignment_id', $assignments->modelKeys())
            ->with('scores')->get()->keyBy('festival_judge_assignment_id');

        return $assignments->filter(fn ($assignment): bool => $sheets->has($assignment->id))
            ->map(function ($assignment) use ($sheets, $rubric): array {
                $sheet = $sheets->get($assignment->id);
                $sheet->setRelation('assignment', $assignment);

                return ['sheet' => $sheet, 'sections' => $this->criteria->sectionsFor($assignment, $rubric)];
            })->values();
    }
}
