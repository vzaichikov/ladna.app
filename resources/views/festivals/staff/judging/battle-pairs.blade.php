@extends('layouts.app')

@section('title', __('app.festival_battle_manual').' - '.$category->name)

@section('content')
<x-festivals.staff.workspace :$account :$edition :permissions="$workspacePermissions">
    <x-ui.page-header :title="__('app.festival_battle_manual')" :copy="$category->name" />

    <x-ui.panel>
        <p class="text-sm text-slate-600">{{ isset($round) ? __('app.festival_battle_round_edit_copy', ['round' => $round]) : __('app.festival_battle_manual_copy') }}</p>
        <p class="mt-2 text-sm text-slate-600">{{ isset($round) ? __('app.festival_battle_remaining_count', ['count' => $entries->count()]) : __('app.festival_battle_manual_count', ['count' => $entries->count()]) }}</p>

        @foreach (($frozenMatches ?? collect()) as $frozen)
            <p class="mt-3 rounded-xl bg-stone-100 p-3 text-sm text-slate-600">{{ __('app.festival_battle_pair', ['number' => $frozen->position]) }}: {{ $frozen->entryA?->entry_name }} · {{ $frozen->entryB?->entry_name }} — {{ ($eliminationLockedMatchIds ?? collect())->contains($frozen->id) ? __('app.festival_battle_pair_eliminated') : __('app.festival_battle_pair_locked') }}</p>
        @endforeach
        @if ($locked)
            <p role="status" class="mt-4 rounded-xl bg-amber-50 p-4 text-sm text-amber-900">{{ isset($round) ? __('app.festival_battle_round_edit_locked') : __('app.festival_battle_regeneration_locked') }}</p>
        @elseif (! isset($round) && $entries->count() < max(2, $category->minimum_entries_to_run))
            <p role="status" class="mt-4 rounded-xl bg-amber-50 p-4 text-sm text-amber-900">{{ __('app.festival_battle_minimum_entries', ['minimum' => max(2, $category->minimum_entries_to_run)]) }}</p>
        @else
            <form method="POST" action="{{ isset($round) ? route('dashboard.accounts.festivals.judging.battles.rounds.update', [$account, $edition, $category, $round]) : route('dashboard.accounts.festivals.judging.battles.update', [$account, $edition, $category]) }}" class="mt-6 space-y-5">
                @csrf
                @method('PUT')
                @if ($hasBracket && ! isset($round))
                    <p class="rounded-xl bg-amber-50 p-4 text-sm text-amber-900">{{ __('app.festival_battle_manual_replace') }}</p>
                @endif
                @error('pairs')
                    <p role="alert" class="text-sm text-rose-700">{{ $message }}</p>
                @enderror
                @foreach ($pairs as $index => $pair)
                    @if (isset($pair['match_id']))
                        <input type="hidden" name="pairs[{{ $index }}][match_id]" value="{{ $pair['match_id'] }}">
                    @endif
                    <fieldset class="rounded-xl border border-stone-200 p-4">
                        <legend class="px-2 text-sm font-semibold text-slate-950">{{ __('app.festival_battle_pair', ['number' => $pair['position'] ?? $index + 1]) }}</legend>
                        <div class="grid gap-4 sm:grid-cols-2">
                            @foreach (['a', 'b'] as $side)
                                @php($field = 'entry_'.$side.'_id')
                                <div class="min-w-0">
                                    <label for="pair-{{ $index }}-{{ $side }}" class="crm-label">{{ __('app.festival_battle_participant_'.$side) }}</label>
                                    <select id="pair-{{ $index }}-{{ $side }}" name="pairs[{{ $index }}][{{ $field }}]" class="crm-field" @required($side === 'a')>
                                        <option value="">{{ $side === 'a' ? __('app.festival_battle_choose_entry') : __('app.festival_battle_bye') }}</option>
                                        @foreach ($entries as $entry)
                                            <option value="{{ $entry->id }}" @selected((string) old('pairs.'.$index.'.'.$field, $pair[$field]) === (string) $entry->id)>{{ $entry->entry_name }} · {{ $entry->code }}</option>
                                        @endforeach
                                    </select>
                                    @error('pairs.'.$index.'.'.$field)
                                        <p role="alert" class="mt-1 text-sm text-rose-700">{{ $message }}</p>
                                    @enderror
                                </div>
                            @endforeach
                        </div>
                    </fieldset>
                @endforeach
                <div class="flex flex-wrap gap-3">
                    <x-ui.button type="submit">{{ __('app.festival_battle_save_pairs') }}</x-ui.button>
                    <x-ui.button :href="route('dashboard.accounts.festivals.judging.battles.index', [$account, $edition])" variant="secondary">{{ __('app.cancel') }}</x-ui.button>
                </div>
            </form>
        @endif
    </x-ui.panel>
</x-festivals.staff.workspace>
@endsection
