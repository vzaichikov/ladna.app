@props(['account', 'edition', 'assignment', 'matches', 'votes', 'refreshUrl', 'guest' => false])

<div class="space-y-5" data-festival-battle-voting data-refresh-url="{{ $refreshUrl }}" data-manual-control="{{ $edition->manual_battle_control ? '1' : '0' }}">
    <div class="flex flex-wrap items-center justify-between gap-2 text-sm text-slate-600">
        <p>{{ $edition->manual_battle_control ? __('app.festival_battle_live_current') : __('app.festival_battle_voting_copy') }}</p>
        <p>{{ __('app.festival_battle_live_refresh') }}</p>
    </div>
    <p data-battle-refresh-error hidden role="status" class="rounded-xl bg-amber-50 p-3 text-sm text-amber-900">{{ __('app.festival_battle_live_refresh_error') }}</p>
    @forelse ($matches as $match)
        @php($selectedEntryId = (int) $votes->get($match->id))
        <form method="POST" action="{{ $guest ? route('festival.portal.battle-votes.update', [$account->slug, $edition->slug, $match]) : route('dashboard.accounts.festivals.judging.battle-votes.update', [$account, $edition, $match]) }}" class="rounded-2xl border border-stone-200 bg-white p-5 shadow-crm" data-battle-vote-form data-match-id="{{ $match->id }}" data-entry-a-id="{{ $match->entry_a_id }}" data-entry-b-id="{{ $match->entry_b_id }}" data-server-vote="{{ $selectedEntryId }}" data-round-number="{{ $match->manualRound?->number ?? $match->round }}" data-round-final="{{ $match->manualRound?->is_final ? '1' : '0' }}">
            @csrf
            @method('PUT')

            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-lg font-semibold text-slate-950">{{ $match->category->name }}</h2>
                <span class="rounded-full bg-stone-100 px-2.5 py-1 text-xs font-semibold text-slate-600">
                    {{ $match->manualRound?->is_final ? __('app.festival_battle_final') : __('app.festival_battle_round', ['round' => $match->manualRound?->number ?? $match->round]) }}
                </span>
            </div>

            <fieldset class="mt-4 grid gap-3 sm:grid-cols-2">
                <legend class="sr-only">{{ __('app.festival_battle_choose_winner') }}</legend>
                @foreach ([['id' => $match->entry_a_id, 'name' => $match->entryA->entry_name], ['id' => $match->entry_b_id, 'name' => $match->entryB->entry_name]] as $entry)
                    <label class="flex cursor-pointer items-center gap-3 rounded-xl border border-stone-200 p-4 has-checked:border-brand-500 has-checked:bg-brand-50">
                        <input type="radio" name="selected_entry_id" value="{{ $entry['id'] }}" @checked($selectedEntryId === $entry['id']) required class="h-4 w-4 border-stone-300 text-brand-600 focus:ring-brand-500">
                        <span class="font-semibold text-slate-900">{{ $entry['name'] }}</span>
                    </label>
                @endforeach
            </fieldset>

            <div class="mt-4 flex justify-end">
                <x-ui.button type="submit">{{ $selectedEntryId ? __('app.festival_battle_change_vote') : __('app.festival_battle_submit_vote') }}</x-ui.button>
            </div>
        </form>
    @empty
        <x-ui.empty-state :title="$edition->manual_battle_control ? __('app.festival_battle_live_waiting') : __('app.festival_battle_votes_empty')" icon="check-circle">
            {{ $edition->manual_battle_control ? __('app.festival_battle_live_waiting_copy') : __('app.festival_battle_votes_empty_copy') }}
        </x-ui.empty-state>
    @endforelse
</div>
