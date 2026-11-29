<?php

namespace Tests\Unit;

use App\Models\Account;
use App\Models\FestivalEdition;
use App\Models\FestivalEntry;
use App\Models\FestivalScheduleSlot;
use App\Models\FestivalStage;
use App\Support\Festivals\FestivalProgramOrder;
use Illuminate\Database\Eloquent\Collection;
use PHPUnit\Framework\TestCase;

class FestivalJudgingProgramOrderTest extends TestCase
{
    public function test_judging_uses_published_performances_and_category_numbers(): void
    {
        $edition = new FestivalEdition(['slug' => 'charm-exotic-fest-velvet-night-autumn-2026']);
        $edition->setRelation('account', new Account(['slug' => 'charmpole']));
        $stage = $this->model(FestivalStage::class, ['id' => 1, 'sort_order' => 10]);
        $first = $this->model(FestivalEntry::class, ['id' => 95, 'festival_category_id' => 4, 'entry_name' => 'First performer']);
        $second = $this->model(FestivalEntry::class, ['id' => 73, 'festival_category_id' => 4, 'entry_name' => 'Second performer']);
        $edition->setRelation('publicProgramSlots', new Collection([
            $this->slot($stage, 3, 30, $second),
            $this->slot($stage, 1, 10, $first),
            $this->slot($stage, 2, 20),
        ]));

        $order = new FestivalProgramOrder;
        $program = $order->judgingEntries($edition);

        $this->assertSame([95, 73], array_keys($program));
        $this->assertSame([1, 2], array_column($program, 'number'));
        $this->assertSame(['First performer', 'Second performer'], array_column($program, 'name'));
        $this->assertSame([0, 1], array_column($program, 'position'));

        $ranked = collect([
            ['entry' => $second, 'rank' => 1],
            ['entry' => $first, 'rank' => 2],
        ]);
        $this->assertSame([2, 1], $order->sortJudgingRows($ranked, $program)->pluck('rank')->all());

        $edition->setRelation('account', new Account(['slug' => 'another-studio']));
        $this->assertSame([], $order->judgingEntries($edition));
    }

    private function slot(FestivalStage $stage, int $id, int $sortOrder, ?FestivalEntry $entry = null): FestivalScheduleSlot
    {
        $slot = $this->model(FestivalScheduleSlot::class, [
            'id' => $id,
            'festival_stage_id' => $stage->id,
            'festival_entry_id' => $entry?->id,
            'type' => $entry ? 'performance' : 'custom',
            'name' => 'Interlude',
            'sort_order' => $sortOrder,
        ]);
        $slot->setRelation('stage', $stage);
        $slot->setRelation('entry', $entry);

        return $slot;
    }

    /** @template T of \Illuminate\Database\Eloquent\Model
     * @param  class-string<T>  $class
     * @return T
     */
    private function model(string $class, array $attributes): object
    {
        return (new $class)->setRawAttributes($attributes);
    }
}
