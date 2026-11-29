@extends('layouts.app')

@section('title', __('app.festival_battles').' - '.$edition->title)

@section('content')
<x-festivals.staff.workspace :$account :$edition :permissions="$workspacePermissions">
    <x-ui.page-header :title="__('app.festival_battles')" :copy="__('app.festival_battles_page_copy')">
        <x-slot:actions>
            <x-ui.button type="button" variant="secondary" data-battle-eliminations-open aria-haspopup="dialog" aria-controls="battle-eliminations">
                <x-ui.icon name="list-checks" class="h-4 w-4" />
                {{ __('app.festival_battle_eliminations') }}
            </x-ui.button>
            <x-ui.button :href="route('dashboard.accounts.festivals.judging.battles.participants.create', [$account, $edition])">
                <x-ui.icon name="plus" class="h-4 w-4" />
                {{ __('app.festival_battle_quick_add') }}
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>
    @include('festivals.staff.judging.battle-eliminations')

    <x-ui.panel class="mb-6">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <h2 class="font-semibold text-slate-950">{{ __('app.festival_battle_control') }}</h2>
                <p class="mt-1 text-sm text-slate-600">{{ $edition->manual_battle_control ? __('app.festival_battle_control_manual_copy') : __('app.festival_battle_control_auto_copy') }}</p>
                @if ($edition->manual_battle_control && $edition->active_battle_match_id)
                    <p class="mt-2 text-sm text-slate-600">{{ __('app.festival_battle_mode_switch_copy') }}</p>
                @endif
            </div>
            <div class="flex flex-wrap gap-3">
                <x-ui.button :href="route('dashboard.accounts.festivals.judging.battles.index', [$account, $edition])" variant="secondary">{{ __('app.festival_battle_refresh') }}</x-ui.button>
                <form method="POST" action="{{ route('dashboard.accounts.festivals.judging.battles.control', [$account, $edition]) }}" class="flex flex-wrap gap-2" aria-label="{{ __('app.festival_battle_control') }}">
                    @csrf
                    @method('PUT')
                    <x-ui.button type="submit" name="manual" value="0" :variant="$edition->manual_battle_control ? 'secondary' : 'primary'" :aria-pressed="$edition->manual_battle_control ? 'false' : 'true'">{{ __('app.festival_battle_mode_auto') }}</x-ui.button>
                    <x-ui.button type="submit" name="manual" value="1" :variant="$edition->manual_battle_control ? 'primary' : 'secondary'" :aria-pressed="$edition->manual_battle_control ? 'true' : 'false'">{{ __('app.festival_battle_mode_manual') }}</x-ui.button>
                </form>
            </div>
        </div>
    </x-ui.panel>
    @if ($edition->manual_battle_control)
        @include('festivals.staff.judging.manual-battles')
    @else
    <div class="space-y-6">
        @forelse ($categories as $category)
            @php
                $categoryMatches = $matchesByCategory->get($category->id, collect());
                $judgeCount = (int) $judgeCounts->get($category->id, 0);
            @endphp

            <x-ui.panel>
                <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                    <div>
                        <h2 class="text-xl font-semibold text-slate-950">{{ $category->name }}</h2>
                        <p class="mt-1 text-sm text-slate-600">
                            {{ __('app.festival_battle_category_summary', ['minimum' => $category->minimum_entries_to_run, 'judges' => $judgeCount]) }}
                        </p>
                    </div>

                    @if (! $lockedCategories->get($category->id, false))
                        <div class="flex flex-wrap gap-3">
                            <x-ui.button :href="route('dashboard.accounts.festivals.judging.battles.edit', [$account, $edition, $category])" variant="secondary">
                                {{ __('app.festival_battle_manual') }}
                            </x-ui.button>
                            <form method="POST" action="{{ route('dashboard.accounts.festivals.judging.battles.generate', [$account, $edition, $category]) }}">
                                @csrf
                                @if ($categoryMatches->isNotEmpty())
                                    <input type="hidden" name="regenerate" value="1">
                                @endif
                                <x-ui.button type="submit" variant="secondary">
                                    <x-ui.icon name="shuffle" class="h-4 w-4" />
                                    {{ $categoryMatches->isEmpty() ? __('app.festival_battle_generate') : __('app.festival_battle_regenerate') }}
                                </x-ui.button>
                            </form>
                        </div>
                    @else
                        <p class="max-w-sm text-sm text-amber-800">{{ __('app.festival_battle_regeneration_locked') }}</p>
                    @endif
                </div>

                @if ($categoryMatches->isEmpty())
                    <x-ui.empty-state :title="__('app.festival_battle_bracket_empty')" icon="git-branch" class="mt-5">
                        {{ __('app.festival_battle_bracket_empty_copy') }}
                    </x-ui.empty-state>
                @else
                    <div class="mt-6 overflow-x-auto pb-2">
                        <div class="flex min-w-max items-start gap-5">
                            @foreach ($categoryMatches->groupBy('round') as $round => $roundMatches)
                                <section class="w-80 shrink-0 space-y-4" aria-labelledby="battle-round-{{ $category->id }}-{{ $round }}">
                                    <h3 id="battle-round-{{ $category->id }}-{{ $round }}" class="text-sm font-semibold uppercase tracking-wide text-slate-500">
                                        {{ __('app.festival_battle_round', ['round' => $round]) }}
                                    </h3>

                                    @foreach ($roundMatches as $match)
                                        @include('festivals.staff.judging.battle-match-card', ['manualMatch' => false])
                                    @endforeach
                                </section>
                            @endforeach
                        </div>
                    </div>
                @endif
                @foreach ($manualRoundsByCategory->get($category->id, collect()) as $battleRound)
                    @php($completedManualMatches = $battleRound->matches->where('status', \App\Enums\FestivalBattleMatchStatus::Completed))
                    @if ($completedManualMatches->isNotEmpty())
                        <section class="mt-6 border-t border-stone-200 pt-5">
                            <div class="flex flex-wrap items-center gap-2">
                                <h3 class="font-semibold text-slate-950">{{ __('app.festival_battle_manual_history_round', ['round' => $battleRound->number]) }}</h3>
                                @if ($battleRound->is_final)<span class="rounded-full bg-amber-100 px-3 py-1 text-xs font-bold text-amber-900">{{ __('app.festival_battle_final') }}</span>@endif
                            </div>
                            <div class="mt-4 grid gap-4 lg:grid-cols-2">
                                @foreach ($completedManualMatches as $match)
                                    @include('festivals.staff.judging.battle-match-card', ['manualMatch' => false])
                                @endforeach
                            </div>
                        </section>
                    @endif
                @endforeach
            </x-ui.panel>
        @empty
            <x-ui.empty-state :title="__('app.festival_battle_categories_empty')" icon="git-branch">
                {{ __('app.festival_battle_categories_empty_copy') }}
            </x-ui.empty-state>
        @endforelse
    </div>
    @endif
</x-festivals.staff.workspace>
@endsection
