@extends('layouts.app')

@section('title', ($battleRound ? __('app.festival_battle_edit_round') : __('app.festival_battle_start_round')).' - '.$edition->title)

@section('content')
<x-festivals.staff.workspace :$account :$edition :permissions="$workspacePermissions">
    <x-ui.page-header :title="$battleRound ? __('app.festival_battle_edit_round') : __('app.festival_battle_start_round')" :copy="$category->name" />
    <x-ui.panel>
        <form method="POST" action="{{ $battleRound ? route('dashboard.accounts.festivals.judging.battles.manual.rounds.update', [$account, $edition, $battleRound]) : route('dashboard.accounts.festivals.judging.battles.manual.rounds.store', [$account, $edition, $category]) }}" class="space-y-5">
            @csrf
            @if ($battleRound)
                @method('PUT')
                <p class="font-semibold text-slate-950">{{ __('app.festival_battle_round', ['round' => $battleRound->number]) }}</p>
            @endif
            <p class="text-sm text-slate-600">{{ __('app.festival_battle_start_round_copy') }}</p>
            <input type="hidden" name="is_final" value="0">
            <label class="flex items-center gap-3 text-sm font-semibold text-slate-950">
                <input type="checkbox" name="is_final" value="1" @checked(old('is_final', $battleRound?->is_final ?? false)) class="h-5 w-5 rounded border-stone-300 text-brand-600">
                {{ __('app.festival_battle_mark_final') }}
            </label>
            @error('is_final')<p role="alert" class="text-sm text-rose-700">{{ $message }}</p>@enderror
            @error('round')<p role="alert" class="text-sm text-rose-700">{{ $message }}</p>@enderror
            <div class="flex flex-wrap gap-3">
                <x-ui.button type="submit">{{ $battleRound ? __('app.save') : __('app.festival_battle_start_round') }}</x-ui.button>
                <x-ui.button :href="route('dashboard.accounts.festivals.judging.battles.index', [$account, $edition])" variant="secondary">{{ __('app.cancel') }}</x-ui.button>
            </div>
        </form>
    </x-ui.panel>
</x-festivals.staff.workspace>
@endsection
