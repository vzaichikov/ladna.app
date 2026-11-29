<section id="festival-results" class="mt-6 w-full rounded-2xl border border-stone-200 bg-white p-5 shadow-crm sm:p-8" data-festival-personal-results>
    <h2 class="text-2xl font-semibold">{{ __('app.festival_results') }}</h2>
    <p class="mt-2 text-sm text-slate-500">{{ __('app.festival_personal_results_private') }}</p>
    <dl class="mt-5 flex flex-wrap gap-6 rounded-xl bg-brand-50 p-5">
        <div><dt class="text-sm text-slate-600">{{ __('app.festival_result_rank') }}</dt><dd class="mt-1 text-3xl font-semibold">#{{ $entry->result->rank }}</dd></div>
        <div><dt class="text-sm text-slate-600">{{ __('app.festival_result_total') }}</dt><dd class="mt-1 text-3xl font-semibold">{{ $entry->result->total_score }}</dd></div>
        @foreach (['award_total' => 'festival_awards_total', 'rubric_deductions' => 'festival_rubric_deductions_total', 'ad_hoc_penalties' => 'festival_other_penalties_total'] as $key => $label)
            @if (isset($entry->result->publication_details[$key]))
                <div><dt class="text-sm text-slate-600">{{ __('app.'.$label) }}</dt><dd class="mt-1 text-xl font-semibold">{{ $entry->result->publication_details[$key] }}</dd></div>
            @endif
        @endforeach
    </dl>
    <div class="mt-6 grid items-start gap-6 xl:grid-cols-2">
        @foreach ($resultJudges as $judge)
            @php($sheet = $judge['sheet'])
            <article class="min-w-0 rounded-xl border border-stone-200 p-4 sm:p-5">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h3 class="text-xl font-semibold">{{ $sheet->assignment->display_name }}</h3>
                    <p class="text-sm text-slate-600">{{ __('app.festival_result_total') }}: <strong class="text-slate-950">{{ $sheet->total_score }}</strong></p>
                </div>
                @if ($sheet->comments)
                    <div class="mt-4 rounded-lg bg-slate-50 p-4">
                        <h4 class="text-sm font-semibold">{{ __('app.festival_score_sheet_comment') }}</h4>
                        <p class="mt-1 whitespace-pre-line break-words text-sm leading-6 text-slate-700">{{ $sheet->comments }}</p>
                    </div>
                @endif
                @foreach ($judge['sections'] as $section)
                    <section class="mt-5">
                        <h4 class="font-semibold">{{ $section->name }}</h4>
                        <p class="mt-1 text-xs text-slate-500">{{ __('app.festival_rubric_'.$section->contribution->value) }} · {{ __('app.weight') }}: {{ $section->weight }}</p>
                        <dl class="mt-3 divide-y divide-stone-200">
                            @foreach ($section->criteria as $criterion)
                                @php($score = $sheet->scores->firstWhere('festival_rubric_criterion_id', $criterion->id))
                                <div class="py-3">
                                    <div class="flex items-start justify-between gap-4">
                                        <dt class="min-w-0 break-words text-sm font-medium">{{ $criterion->name }}<span class="mt-1 block text-xs font-normal text-slate-500">{{ __('app.weight') }}: {{ $criterion->weight }}</span></dt>
                                        <dd class="shrink-0 text-sm font-semibold tabular-nums">{{ $score?->score ?? ($section->contribution === \App\Enums\FestivalRubricSectionContribution::Deduction ? '0.00' : '—') }} <span class="font-normal text-slate-500">/ {{ $criterion->max_score }}</span></dd>
                                    </div>
                                    @if ($score?->comment)
                                        <dd class="mt-2 whitespace-pre-line break-words text-sm leading-6 text-slate-600">{{ $score->comment }}</dd>
                                    @endif
                                </div>
                            @endforeach
                        </dl>
                    </section>
                @endforeach
            </article>
        @endforeach
    </div>
    @if ($entry->penalties->isNotEmpty())
        <section class="mt-6 rounded-xl border border-amber-200 bg-amber-50 p-5 text-amber-950">
            <h3 class="text-lg font-semibold">{{ __('app.festival_result_table_penalties') }}</h3>
            <ul class="mt-3 space-y-2">
                @foreach ($entry->penalties as $penalty)
                    <li class="flex items-start justify-between gap-4"><span class="whitespace-pre-line break-words">{{ $penalty->reason }}</span><strong class="shrink-0">−{{ $penalty->points }}</strong></li>
                @endforeach
            </ul>
        </section>
    @endif
    @if ($entry->participants->contains(fn ($participant) => $participant->nominations->isNotEmpty()))
        <section class="mt-6">
            <h3 class="text-lg font-semibold">{{ __('app.festival_nominations') }}</h3>
            <ul class="mt-3 space-y-2">
                @foreach ($entry->participants as $participant)
                    @foreach ($participant->nominations as $nomination)
                        <li><strong>{{ $nomination->name }}</strong> · {{ $participant->displayName() }}</li>
                    @endforeach
                @endforeach
            </ul>
        </section>
    @endif
</section>
