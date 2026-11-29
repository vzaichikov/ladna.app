<div class="space-y-6">
    <div class="rounded-2xl border border-brand-100 bg-brand-50 p-4 text-sm text-slate-800" role="status">
        <p class="font-semibold">{{ $edition->active_battle_match_id ? __('app.festival_battle_live_pair_visible') : __('app.festival_battle_waiting_for_pair') }}</p>
        <p class="mt-1">{{ __('app.festival_battle_meter_refresh_copy') }}</p>
    </div>
    @forelse ($categories as $category)
        @php
            $rounds = $manualRoundsByCategory->get($category->id, collect());
            $openRound = $rounds->firstWhere('closed_at', null);
            $judgeCount = (int) $judgeCounts->get($category->id, 0);
            $previousMatches = $matchesByCategory->get($category->id, collect())->filter(fn ($item) => $item->status->value === 'completed' && $item->entry_a_id && $item->entry_b_id);
        @endphp
        <x-ui.panel>
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <h2 class="text-xl font-semibold text-slate-950">{{ $category->name }}</h2>
                    <p class="mt-1 text-sm text-slate-600">{{ __('app.festival_battle_manual_judges', ['judges' => $judgeCount]) }}</p>
                </div>
                @unless ($openRound)
                    <x-ui.button :href="route('dashboard.accounts.festivals.judging.battles.manual.rounds.create', [$account, $edition, $category])">
                        <x-ui.icon name="plus" class="h-4 w-4" />{{ __('app.festival_battle_start_round') }}
                    </x-ui.button>
                @endunless
            </div>
            @if ($rounds->isEmpty())
                <x-ui.empty-state :title="__('app.festival_battle_manual_empty')" icon="swords" class="mt-5">
                    {{ __('app.festival_battle_manual_empty_copy') }}
                </x-ui.empty-state>
            @endif
            <div class="mt-5 space-y-6">
                @foreach ($rounds as $battleRound)
                    <section class="rounded-2xl border border-stone-200 p-4 sm:p-5" aria-labelledby="manual-round-{{ $battleRound->id }}">
                        <div class="flex flex-wrap items-start justify-between gap-4">
                            <div>
                                <div class="flex flex-wrap items-center gap-2">
                                    <h3 id="manual-round-{{ $battleRound->id }}" class="text-lg font-semibold text-slate-950">{{ __('app.festival_battle_round', ['round' => $battleRound->number]) }}</h3>
                                    @if ($battleRound->is_final)<span class="rounded-full bg-amber-100 px-3 py-1 text-xs font-bold text-amber-900">{{ __('app.festival_battle_final') }}</span>@endif
                                    <span class="rounded-full bg-stone-100 px-3 py-1 text-xs font-medium text-slate-700">{{ $battleRound->closed_at ? __('app.festival_battle_round_closed_label') : __('app.festival_battle_round_open_label') }}</span>
                                </div>
                                <p class="mt-1 text-sm text-slate-500">{{ __('app.festival_battle_completed_count', ['count' => $battleRound->matches->where('status', \App\Enums\FestivalBattleMatchStatus::Completed)->count()]) }}</p>
                            </div>
                            <div class="flex flex-wrap items-center gap-2">
                                <x-ui.button :href="route('dashboard.accounts.festivals.judging.battles.manual.rounds.edit', [$account, $edition, $battleRound])" variant="ghost" size="sm">{{ __('app.festival_battle_edit_round') }}</x-ui.button>
                                @unless ($battleRound->closed_at)
                                    <x-ui.button :href="route('dashboard.accounts.festivals.judging.battles.manual.matches.create', [$account, $edition, $battleRound])">{{ __('app.festival_battle_choose_pair') }}</x-ui.button>
                                    <form method="POST" action="{{ route('dashboard.accounts.festivals.judging.battles.manual.rounds.close', [$account, $edition, $battleRound]) }}"
                                        data-confirm-action data-confirm-title="{{ __('app.festival_battle_close_round') }}"
                                        data-confirm-body="{{ __('app.festival_battle_close_round_confirm', ['round' => $battleRound->number]) }}"
                                        data-confirm-accept="{{ __('app.festival_battle_close_round') }}" data-confirm-variant="warning" data-confirm-icon="pause">
                                        @csrf
                                        <x-ui.button type="submit" variant="secondary">{{ __('app.festival_battle_close_round') }}</x-ui.button>
                                    </form>
                                @endunless
                                @if ($battleRound->closed_at && ! $openRound)
                                    <form method="POST" action="{{ route('dashboard.accounts.festivals.judging.battles.manual.rounds.reopen', [$account, $edition, $battleRound]) }}">
                                        @csrf
                                        <x-ui.button type="submit" variant="secondary">{{ __('app.festival_battle_reopen_round') }}</x-ui.button>
                                    </form>
                                @endif
                            </div>
                        </div>
                        @if (! $battleRound->closed_at && $battleRound->matches->contains(fn ($item) => $item->status->value !== 'completed'))
                            <p class="mt-3 text-sm text-slate-600">{{ __('app.festival_battle_close_round_copy') }}</p>
                        @endif
                        @if ($battleRound->matches->isNotEmpty())
                            <div class="mt-4 grid gap-4 lg:grid-cols-2">
                                @foreach ($battleRound->matches as $match)
                                    @include('festivals.staff.judging.battle-match-card', ['manualMatch' => true])
                                @endforeach
                            </div>
                        @else
                            <p class="mt-4 text-sm text-slate-500">{{ __('app.festival_battle_round_empty') }}</p>
                        @endif
                    </section>
                @endforeach
                @if ($previousMatches->isNotEmpty())
                    <section>
                        <h3 class="text-lg font-semibold text-slate-950">{{ __('app.festival_battle_previous_results') }}</h3>
                        <div class="mt-4 grid gap-4 lg:grid-cols-2">
                            @foreach ($previousMatches as $match)
                                @include('festivals.staff.judging.battle-match-card', ['manualMatch' => false])
                            @endforeach
                        </div>
                    </section>
                @endif
            </div>
        </x-ui.panel>
    @empty
        <x-ui.empty-state :title="__('app.festival_battle_categories_empty')" icon="git-branch">{{ __('app.festival_battle_categories_empty_copy') }}</x-ui.empty-state>
    @endforelse
</div>
