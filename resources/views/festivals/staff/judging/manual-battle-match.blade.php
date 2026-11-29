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
            <form method="POST" action="{{ $match ? route('dashboard.accounts.festivals.judging.battles.manual.matches.update', [$account, $edition, $match]) : route('dashboard.accounts.festivals.judging.battles.manual.matches.store', [$account, $edition, $battleRound]) }}" class="mt-5 space-y-5">
                @csrf
                @if ($match) @method('PUT') @endif
                <div class="grid gap-4 sm:grid-cols-2">
                    @foreach (['a', 'b'] as $side)
                        @php($field = 'entry_'.$side.'_id')
                        <div class="min-w-0">
                            <label for="manual-entry-{{ $side }}" class="crm-label">{{ __('app.festival_battle_participant_'.$side) }}</label>
                            <select id="manual-entry-{{ $side }}" name="{{ $field }}" required class="crm-field">
                                <option value="">{{ __('app.festival_battle_choose_entry') }}</option>
                                @foreach ($entries as $entry)
                                    <option value="{{ $entry->id }}" @selected((string) old($field, $match?->{$field}) === (string) $entry->id)>{{ $entry->entry_name }}</option>
                                @endforeach
                            </select>
                            @error($field)<p role="alert" class="mt-1 text-sm text-rose-700">{{ $message }}</p>@enderror
                        </div>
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
