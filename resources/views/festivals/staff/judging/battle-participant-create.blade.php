@extends('layouts.app')

@section('title', __('app.festival_battle_quick_add').' - '.$edition->title)

@section('content')
<x-festivals.staff.workspace :$account :$edition :permissions="$workspacePermissions">
    <x-ui.page-header :title="__('app.festival_battle_quick_add')" :copy="__('app.festival_battle_quick_add_copy')" />
    @if ($categories->isEmpty())
        <x-ui.empty-state :title="__('app.festival_battle_categories_empty')" icon="git-branch">
            {{ __('app.festival_battle_categories_empty_copy') }}
        </x-ui.empty-state>
    @else
        <x-ui.panel>
            <form method="POST" action="{{ route('dashboard.accounts.festivals.judging.battles.participants.store', [$account, $edition]) }}" class="max-w-xl space-y-5">
                @csrf
                <div>
                    <label for="battle-participant-name" class="crm-label">{{ __('app.festival_battle_participant_name') }}</label>
                    <input id="battle-participant-name" name="name" value="{{ old('name') }}" required maxlength="255" class="crm-field" autocomplete="off" autofocus>
                    @error('name')<p role="alert" class="mt-1 text-sm text-rose-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="battle-category" class="crm-label">{{ __('app.festival_category') }}</label>
                    <select id="battle-category" name="category_id" required class="crm-field">
                        @if ($categories->count() > 1)
                            <option value="">{{ __('app.festival_choose_category') }}</option>
                        @endif
                        @foreach ($categories as $category)
                            <option value="{{ $category->id }}" @selected((string) old('category_id', $categories->count() === 1 ? $category->id : '') === (string) $category->id)>{{ $category->name }}</option>
                        @endforeach
                    </select>
                    @error('category_id')<p role="alert" class="mt-1 text-sm text-rose-700">{{ $message }}</p>@enderror
                </div>
                <div class="flex flex-wrap gap-3">
                    <x-ui.button type="submit">{{ __('app.festival_battle_quick_add') }}</x-ui.button>
                    <x-ui.button :href="route('dashboard.accounts.festivals.judging.battles.index', [$account, $edition])" variant="secondary">{{ __('app.cancel') }}</x-ui.button>
                </div>
            </form>
        </x-ui.panel>
    @endif
</x-festivals.staff.workspace>
@endsection
