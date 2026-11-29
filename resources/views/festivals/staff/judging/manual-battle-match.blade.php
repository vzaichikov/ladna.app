@extends('layouts.app')

@section('title', ($match ? __('app.festival_battle_edit_pair') : __('app.festival_battle_choose_pair')).' - '.$edition->title)

@section('content')
<x-festivals.staff.workspace :$account :$edition :permissions="$workspacePermissions">
    <x-ui.page-header :title="$match ? __('app.festival_battle_edit_pair') : __('app.festival_battle_choose_pair')" :copy="$category->name.' · '.($battleRound->is_final ? __('app.festival_battle_final') : __('app.festival_battle_round', ['round' => $battleRound->number]))" />
    <div class="space-y-6">
        <x-ui.panel>
            <p class="text-sm text-slate-600">{{ __('app.festival_battle_choose_pair_copy') }}</p>
            @if ($edition->active_battle_match_id)
                <p class="mt-3 rounded-xl bg-amber-50 p-3 text-sm text-amber-900">{{ __('app.festival_battle_replace_active_copy') }}</p>
            @endif
            <form method="POST" action="{{ $match ? route('dashboard.accounts.festivals.judging.battles.manual.matches.update', [$account, $edition, $match]) : route('dashboard.accounts.festivals.judging.battles.manual.matches.store', [$account, $edition, $battleRound]) }}" class="mt-5 space-y-5" data-battle-pair-form>
                @csrf
                @if ($match) @method('PUT') @endif
                <div class="flex flex-wrap items-center gap-3">
                    <x-ui.button type="button" variant="secondary" data-battle-random-pair :disabled="$entries->whereNotIn('id', $participatedEntryIds)->count() < 2" aria-describedby="battle-random-pair-help">
                        {{ __('app.festival_battle_random_pair') }}
                    </x-ui.button>
                    <p id="battle-random-pair-help" class="text-sm text-slate-600">{{ $entries->whereNotIn('id', $participatedEntryIds)->count() < 2 ? __('app.festival_battle_random_pair_unavailable') : __('app.festival_battle_random_pair_copy') }}</p>
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    @foreach (['a', 'b'] as $side)
                        @php($field = 'entry_'.$side.'_id')
                        <fieldset class="min-w-0">
                            <legend class="crm-label">{{ __('app.festival_battle_participant_'.$side) }}</legend>
                            <div class="space-y-2">
                                @foreach ($entries as $entry)
                                    @php($participated = $participatedEntryIds->contains($entry->id))
                                    <label class="flex min-h-16 cursor-pointer items-center gap-3 rounded-xl border border-stone-200 bg-white p-3 transition has-checked:border-brand-500 has-checked:bg-brand-50 has-focus-visible:ring-2 has-focus-visible:ring-brand-500">
                                        <input type="radio" name="{{ $field }}" value="{{ $entry->id }}" required data-participated="{{ $participated ? 'true' : 'false' }}" @checked((string) old($field, $match?->{$field}) === (string) $entry->id) class="size-4 shrink-0 accent-brand-600">
                                        <span class="min-w-0 space-y-1">
                                            <span class="block wrap-break-word text-sm font-semibold text-slate-950">{{ $entry->entry_name }}</span>
                                            <span @class(['block text-xs', 'text-slate-500' => $participated, 'text-emerald-700' => ! $participated])>{{ $participated ? __('app.festival_battle_participated_in_round') : __('app.festival_battle_not_participated_in_round') }}</span>
                                        </span>
                                    </label>
                                @endforeach
                            </div>
                            @error($field)<p role="alert" class="mt-1 text-sm text-rose-700">{{ $message }}</p>@enderror
                        </fieldset>
                    @endforeach
                </div>
                @error('match')<p role="alert" class="text-sm text-rose-700">{{ $message }}</p>@enderror
                <div class="flex flex-wrap gap-3">
                    <x-ui.button type="submit">{{ __('app.festival_battle_call_pair') }}</x-ui.button>
                    <x-ui.button :href="route('dashboard.accounts.festivals.judging.battles.index', [$account, $edition])" variant="secondary">{{ __('app.cancel') }}</x-ui.button>
                </div>
            </form>
        </x-ui.panel>
        <x-ui.panel>
            <h2 class="font-semibold text-slate-950">{{ __('app.festival_battle_quick_add') }}</h2>
            <p class="mt-1 text-sm text-slate-600">{{ __('app.festival_battle_quick_add_copy') }}</p>
            <form method="POST" action="{{ route('dashboard.accounts.festivals.judging.battles.manual.entries.store', [$account, $edition, $category]) }}" class="mt-4 flex flex-col items-start gap-3 sm:flex-row sm:items-end">
                @csrf
                <input type="hidden" name="round_id" value="{{ $battleRound->id }}">
                <div class="w-full min-w-0 sm:max-w-md">
                    <label for="battle-participant-name" class="crm-label">{{ __('app.festival_battle_participant_name') }}</label>
                    <input id="battle-participant-name" name="name" value="{{ old('name') }}" required maxlength="255" class="crm-field" autocomplete="off">
                    @error('name')<p role="alert" class="mt-1 text-sm text-rose-700">{{ $message }}</p>@enderror
                </div>
                <x-ui.button type="submit" variant="secondary">{{ __('app.festival_battle_quick_add') }}</x-ui.button>
            </form>
        </x-ui.panel>
    </div>
</x-festivals.staff.workspace>
@endsection
