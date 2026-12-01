@extends('layouts.festival-public')

@section('title', __('app.festival_results').' - '.$edition->title.' - '.$account->name)

@section('festivalContent')
    <main class="festival-page festival-results-page min-h-screen">
        <div class="mx-auto max-w-6xl px-5 pb-12 sm:px-8 sm:pb-16">
            <header class="flex flex-wrap items-center justify-between gap-4 border-b festival-border py-5 sm:py-7">
                <a href="{{ route('public.studio', $account->slug) }}" class="crm-focus flex min-w-0 items-center gap-3 rounded-lg festival-text">
                    <img src="{{ $account->logoUrl() }}" alt="" class="size-10 shrink-0 object-contain">
                    <span class="break-words text-lg font-semibold">{{ $account->name }}</span>
                </a>
                <a href="{{ route('public.festivals.show', [$account->slug, $edition->slug]) }}" class="crm-focus inline-flex min-h-11 items-center gap-2 rounded-lg text-sm font-semibold festival-text hover:underline">
                    <x-ui.icon name="arrow-left" class="size-4 shrink-0" />
                    {{ __('app.festival_program_back') }}
                </a>
            </header>

            <div class="py-8 sm:py-10">
                <p class="text-sm festival-muted">{{ $edition->title }} · {{ $edition->starts_at->timezone($edition->timezone)->format('d.m.Y') }}</p>
                <h1 class="festival-results-title mt-3 text-4xl font-semibold festival-text sm:text-5xl">{{ __('app.festival_results') }}</h1>
                <p class="mt-4 festival-muted">{{ __('app.festival_public_results_copy') }}</p>
            </div>

            @if ($resultCategories->isNotEmpty())
                <nav class="mb-6 flex flex-wrap gap-2" aria-label="{{ __('app.festival_categories') }}">
                    @foreach ($resultCategories as $categoryId => $results)
                        <a
                            href="{{ route('public.festivals.results', [$account->slug, $edition->slug, 'category' => $categoryId]) }}"
                            @class(['festival-results-category crm-focus inline-flex min-h-11 max-w-full items-center wrap-anywhere rounded-lg border px-4 py-2 text-sm font-semibold', 'festival-primary-button' => $categoryId === $activeCategoryId, 'festival-secondary-button' => $categoryId !== $activeCategoryId])
                            @if ($categoryId === $activeCategoryId) aria-current="page" @endif
                        >{{ $results->first()->entry->category->name }}</a>
                    @endforeach
                </nav>

                <section class="overflow-hidden rounded-2xl border festival-border festival-surface" aria-labelledby="festival-result-category">
                    <h2 id="festival-result-category" class="border-b festival-border px-4 py-5 text-2xl font-semibold festival-text sm:px-6">{{ $activeResults->first()->entry->category->name }}</h2>
                    <table class="festival-results-table w-full table-fixed festival-text">
                        <caption class="sr-only">{{ __('app.festival_results') }}: {{ $activeResults->first()->entry->category->name }}</caption>
                        <thead class="text-xs uppercase festival-muted">
                            <tr>
                                <th scope="col" class="w-16 px-3 py-4 text-center font-medium sm:w-24">{{ __('app.festival_result_rank') }}</th>
                                <th scope="col" class="px-2 py-4 text-left font-medium sm:px-4">{{ __('app.festival_stage_name') }}</th>
                                <th scope="col" class="w-24 px-3 py-4 text-right font-medium sm:w-36 sm:px-6">{{ __('app.festival_result_points') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($activeResults as $result)
                                <tr @class(['border-t festival-border', 'festival-results-podium' => $result->rank <= 3])>
                                    <td class="px-3 py-5 text-center text-lg font-semibold tabular-nums">{{ $result->rank }}</td>
                                    <th scope="row" class="break-words px-2 py-5 text-left font-medium sm:px-4 sm:text-lg">{{ $publicEntryNames[$result->festival_entry_id] }}</th>
                                    <td class="px-3 py-5 text-right text-lg font-semibold tabular-nums sm:px-6 sm:text-xl">{{ number_format((float) $result->total_score, 2, '.', '') }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </section>
            @else
                <p class="rounded-2xl border festival-border festival-surface p-6 festival-muted">{{ __('app.festival_results_pending') }}</p>
            @endif
        </div>
    </main>
@endsection
