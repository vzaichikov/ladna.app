<dialog id="battle-eliminations" aria-labelledby="battle-eliminations-title" aria-describedby="battle-eliminations-copy" class="m-auto max-h-[90dvh] w-[calc(100%-2rem)] max-w-xl overflow-y-auto rounded-2xl bg-white p-0 text-slate-950 shadow-xl backdrop:bg-slate-950/50" data-battle-eliminations>
    <div class="sticky top-0 z-10 flex items-center justify-between gap-3 border-b border-stone-200 bg-white px-5 py-4">
        <h2 id="battle-eliminations-title" class="text-xl font-semibold">{{ __('app.festival_battle_eliminations') }}</h2>
        <x-ui.action-button type="button" icon="x" :label="__('app.close')" data-battle-eliminations-close />
    </div>
    <div class="space-y-5 p-5">
        <p id="battle-eliminations-copy" class="text-sm text-slate-600">{{ __('app.festival_battle_eliminations_copy') }}</p>
        @forelse ($battleEntries as $categoryId => $entries)
            <section class="space-y-2" aria-labelledby="battle-eliminations-category-{{ $categoryId }}">
                <h3 id="battle-eliminations-category-{{ $categoryId }}" class="font-semibold">{{ $categories->firstWhere('id', $categoryId)->name }}</h3>
                @foreach ($entries as $entry)
                    <form method="POST" action="{{ route('dashboard.accounts.festivals.judging.battles.entries.elimination', [$account, $edition, $entry]) }}" class="rounded-xl border border-stone-200 p-3" data-battle-elimination-form>
                        @csrf
                        @method('PATCH')
                        <input type="hidden" name="eliminated" value="0">
                        <label class="flex min-h-11 cursor-pointer items-center gap-3">
                            <input type="checkbox" name="eliminated" value="1" @checked($entry->battle_eliminated) class="size-5 shrink-0 accent-brand-600" aria-label="{{ __('app.festival_battle_eliminated').' — '.$entry->entry_name.' · '.$entry->code }}">
                            <span class="min-w-0">
                                <span class="block wrap-break-word font-semibold">{{ $entry->entry_name }}</span>
                                <span class="block text-xs text-slate-500">{{ $entry->code }}</span>
                            </span>
                        </label>
                        <p class="mt-1 text-sm" role="status" aria-live="polite" data-battle-elimination-status data-error-message="{{ __('app.async_request_failed') }}"></p>
                    </form>
                @endforeach
            </section>
        @empty
            <p class="py-4 text-sm text-slate-500">{{ __('app.no_data') }}</p>
        @endforelse
    </div>
</dialog>
