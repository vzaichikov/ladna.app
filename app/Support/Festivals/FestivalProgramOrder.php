<?php

namespace App\Support\Festivals;

use App\Models\FestivalEdition;
use App\Models\FestivalScheduleSlot;
use Illuminate\Support\Collection;

class FestivalProgramOrder
{
    /** @return array<int, array{position: int, number: int, name: string}> */
    public function judgingEntries(FestivalEdition $edition): array
    {
        if ($edition->slug !== 'charm-exotic-fest-velvet-night-autumn-2026' || $edition->account->slug !== 'charmpole') {
            return [];
        }

        $edition->loadMissing(['publicProgramSlots.stage', 'publicProgramSlots.entry']);
        $stages = $edition->publicProgramSlots
            ->groupBy('festival_stage_id')
            ->sortBy(fn (Collection $slots): string => sprintf('%010d:%020d', $slots->first()->stage->sort_order, $slots->first()->festival_stage_id));
        $entries = [];

        foreach ($stages as $slots) {
            $tree = $this->tree($slots, includeOrphans: true);
            $numbers = $this->performanceNumbers($tree);

            foreach (collect($tree)->flatMap($this->flattenNode(...)) as $slot) {
                $entryId = $slot->festival_entry_id;
                if ($entryId !== null && isset($numbers[$slot->id]) && ! isset($entries[$entryId])) {
                    $entries[$entryId] = [
                        'position' => count($entries),
                        'number' => $numbers[$slot->id],
                        'name' => $slot->displayName(),
                    ];
                }
            }
        }

        return $entries;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  array<int, array{position: int, number: int, name: string}>  $program
     * @return Collection<int, array<string, mixed>>
     */
    public function sortJudgingRows(Collection $rows, array $program): Collection
    {
        return $program === []
            ? $rows
            : $rows->sortBy(fn (array $row): int => $program[$row['entry']->id]['position'] ?? PHP_INT_MAX)->values();
    }

    /** @param Collection<int, FestivalScheduleSlot> $items */
    public function ordered(Collection $items): Collection
    {
        return collect($this->tree($items))
            ->flatMap(fn (array $node): array => $this->flattenNode($node))
            ->values();
    }

    /**
     * @param  Collection<int, FestivalScheduleSlot>  $items
     * @return list<array{item: FestivalScheduleSlot, children: array}>
     */
    public function tree(Collection $items, bool $includeOrphans = false): array
    {
        $visibleItems = $items->keyBy('id');
        $byParent = $items
            ->sortBy(fn (FestivalScheduleSlot $item): string => sprintf('%010d:%020d', $item->sort_order, $item->id))
            ->groupBy(fn (FestivalScheduleSlot $item): int => $item->parent_id === null || ($includeOrphans && ! $visibleItems->has($item->parent_id))
                ? 0
                : $item->parent_id);

        return $this->children($byParent, 0);
    }

    /**
     * @param  list<array{item: FestivalScheduleSlot, children: array}>  $tree
     * @return array<int, int>
     */
    public function performanceNumbers(array $tree): array
    {
        return FestivalPerformanceNumbers::forItems(collect($tree)->flatMap($this->flattenNode(...)));
    }

    /** @return list<array{item: FestivalScheduleSlot, children: array}> */
    private function children(Collection $byParent, int $parentId): array
    {
        return $byParent->get($parentId, collect())
            ->map(fn (FestivalScheduleSlot $item): array => [
                'item' => $item,
                'children' => $this->children($byParent, $item->id),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array{item: FestivalScheduleSlot, children: array}  $node
     * @return list<FestivalScheduleSlot>
     */
    private function flattenNode(array $node): array
    {
        $items = [$node['item']];

        foreach ($node['children'] as $child) {
            array_push($items, ...$this->flattenNode($child));
        }

        return $items;
    }
}
