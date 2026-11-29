@if ($resultEntries->isNotEmpty())
    <section class="mt-6" data-festival-my-results>
        <h2 class="text-2xl font-semibold">{{ __('app.festival_my_results') }}</h2>
        <div class="mt-4 grid gap-4 lg:grid-cols-2">
            @foreach ($resultEntries as $resultEntry)
                <a href="{{ route('festival.portal.entries.show', [$account->slug, $resultEntry]).'#festival-results' }}" class="flex min-w-0 items-start gap-4 rounded-2xl border border-brand-200 bg-white p-5 shadow-crm transition hover:border-brand-500 crm-focus">
                    <span class="text-2xl font-semibold text-brand-700">#{{ $resultEntry->result->rank }}</span>
                    <span class="min-w-0">
                        <strong class="block break-words text-lg">{{ $resultEntry->entry_name }}</strong>
                        <span class="mt-1 block text-sm text-slate-500">{{ $resultEntry->edition->title }} · {{ $resultEntry->category->name }}</span>
                        <span class="mt-2 block text-sm font-semibold">{{ __('app.festival_result_total') }}: {{ number_format((float) $resultEntry->result->total_score, 1, '.', '') }}</span>
                        <span class="mt-3 block text-sm font-semibold text-brand-700">{{ __('app.festival_view_full_results') }} →</span>
                    </span>
                </a>
            @endforeach
        </div>
    </section>
@endif
