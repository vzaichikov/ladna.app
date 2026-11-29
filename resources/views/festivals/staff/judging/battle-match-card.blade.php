@php
    $isBye = $match->status->value === 'completed' && $match->winner && ($match->entry_a_id === null || $match->entry_b_id === null);
    $hasPlayedResult = $match->status->value === 'completed' && $match->winner && ! $isBye;
@endphp
<article class="min-w-0 rounded-2xl border p-4 shadow-sm {{ $hasPlayedResult ? 'border-emerald-200 bg-emerald-50/40' : 'border-stone-200 bg-white' }}" data-battle-match="{{ $match->id }}">
    @if ($isBye)
        <div class="mb-4 rounded-xl bg-stone-100 p-3 text-slate-800" data-battle-bye>
            <p class="font-semibold">{{ __('app.festival_battle_bye_label') }}</p>
            <p class="mt-1 text-sm">{{ __('app.festival_battle_bye_copy') }}</p>
        </div>
    @elseif ($hasPlayedResult)
        <div class="mb-4 flex items-start gap-2 rounded-xl bg-emerald-100 p-3 text-emerald-950" data-battle-winner="{{ $match->winner_entry_id }}">
            <x-ui.icon name="trophy" class="mt-0.5 h-5 w-5 shrink-0" />
            <div class="min-w-0">
                <p class="text-xs font-semibold uppercase tracking-wide">{{ __('app.festival_battle_completed_label') }}</p>
                <p class="mt-1 break-words text-base font-bold">{{ __('app.festival_battle_winner', ['entry' => $match->winner->entry_name]) }}</p>
            </div>
        </div>
    @elseif ($manualMatch && $edition->active_battle_match_id === $match->id)
        <p class="mb-3 font-semibold text-brand-700">{{ __('app.festival_battle_current') }}</p>
    @endif
    <div class="grid gap-2 text-sm">
        @foreach (['a', 'b'] as $side)
            @php
                $entry = $side === 'a' ? $match->entryA : $match->entryB;
                $winner = $hasPlayedResult && $entry && $match->winner_entry_id === $entry->id;
            @endphp
            @continue($isBye && ! $entry)
            <div class="flex items-center justify-between gap-3 rounded-xl px-3 py-2 {{ $winner ? 'bg-emerald-100 font-semibold text-emerald-950' : 'bg-stone-50 text-slate-800' }}">
                <span class="min-w-0 break-words">{{ $entry?->entry_name ?? __('app.festival_battle_waiting') }}</span>
                @if ($winner)<span class="shrink-0 text-xs font-bold">{{ __('app.festival_battle_winner_badge') }}</span>@endif
            </div>
        @endforeach
    </div>
    @unless ($isBye)
        <p class="mt-3 text-xs text-slate-500">{{ __('app.festival_battle_vote_progress', ['submitted' => $match->votes_count, 'total' => $judgeCount]) }}</p>
    @endunless
    @if ($hasPlayedResult)
        @if ($match->combined_percentage_a !== null)
            <p class="mt-2 text-sm font-medium text-slate-700">{{ $match->combined_percentage_a }}% · {{ $match->combined_percentage_b }}%</p>
        @endif
    @elseif ($match->status->value === 'ready' && (! $edition->manual_battle_control || $edition->active_battle_match_id === $match->id))
        @if ($manualMatch)
            <div class="mt-4 flex flex-wrap gap-2">
                <x-ui.button :href="route('dashboard.accounts.festivals.judging.battles.manual.matches.edit', [$account, $edition, $match])" variant="secondary" size="sm">{{ __('app.festival_battle_edit_pair') }}</x-ui.button>
            </div>
        @endif
        <form method="POST" action="{{ route('dashboard.accounts.festivals.judging.battles.finalize', [$account, $edition, $match]) }}" class="mt-4 space-y-3">
            @csrf
            <div class="grid grid-cols-2 gap-3">
                <label class="min-w-0">
                    <span class="crm-label">{{ __('app.festival_battle_audience_a') }}</span>
                    <input type="number" min="0" name="audience_votes_a" value="{{ old('audience_votes_a', $match->audience_votes_a ?? 0) }}" required class="crm-field">
                </label>
                <label class="min-w-0">
                    <span class="crm-label">{{ __('app.festival_battle_audience_b') }}</span>
                    <input type="number" min="0" name="audience_votes_b" value="{{ old('audience_votes_b', $match->audience_votes_b ?? 0) }}" required class="crm-field">
                </label>
            </div>
            <label class="block">
                <span class="crm-label">{{ __('app.festival_battle_tie_winner') }}</span>
                <select name="tie_winner_entry_id" class="crm-field">
                    <option value="">{{ __('app.festival_battle_tie_not_expected') }}</option>
                    <option value="{{ $match->entry_a_id }}">{{ $match->entryA->entry_name }}</option>
                    <option value="{{ $match->entry_b_id }}">{{ $match->entryB->entry_name }}</option>
                </select>
            </label>
            <label class="block">
                <span class="crm-label">{{ __('app.festival_battle_tie_reason') }}</span>
                <textarea name="tie_break_reason" rows="2" class="crm-field">{{ old('tie_break_reason') }}</textarea>
            </label>
            <x-ui.button type="submit" class="w-full">{{ __('app.festival_battle_finalize') }}</x-ui.button>
        </form>
    @endif
    @if ($edition->manual_battle_control && $match->festival_battle_round_id !== null)
        <form method="POST" action="{{ route('dashboard.accounts.festivals.judging.battles.manual.matches.destroy', [$account, $edition, $match]) }}"
            class="mt-4" data-confirm-action data-confirm-title="{{ __('app.festival_battle_delete_pair') }}"
            data-confirm-body="{{ __('app.festival_battle_delete_pair_confirm', ['a' => $match->entryA?->entry_name ?? __('app.festival_battle_waiting'), 'b' => $match->entryB?->entry_name ?? __('app.festival_battle_waiting')]) }}"
            data-confirm-accept="{{ __('app.festival_battle_delete_pair') }}" data-confirm-variant="danger" data-confirm-icon="trash-2">
            @csrf
            @method('DELETE')
            <x-ui.button type="submit" variant="danger" size="sm">{{ __('app.festival_battle_delete_pair') }}</x-ui.button>
        </form>
    @endif
</article>
