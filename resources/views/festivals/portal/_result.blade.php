<section id="festival-results" class="mt-6 w-full rounded-2xl border border-stone-200 bg-white p-5 shadow-crm sm:p-8" data-festival-personal-results>
    <h2 class="text-2xl font-semibold">{{ __('app.festival_results') }}</h2>
    <p class="mt-2 flex items-start gap-2 text-sm text-slate-500"><x-ui.icon name="lock-keyhole" class="mt-0.5 size-4 shrink-0" />{{ __('app.festival_personal_results_private') }}</p>

    <dl class="mt-6 grid grid-cols-1 gap-3 min-[360px]:grid-cols-2 lg:grid-cols-5">
        <div class="rounded-xl border border-brand-100 bg-brand-50 p-4 sm:p-5">
            <dt class="flex items-center gap-2 text-sm font-semibold text-brand-700"><x-ui.icon name="trophy" class="size-4" />{{ __('app.festival_result_rank') }}</dt>
            <dd class="mt-3 text-3xl font-semibold sm:text-4xl tabular-nums text-brand-700">#{{ $entry->result->rank }}</dd>
        </div>
        <div class="rounded-xl border border-brand-100 bg-brand-50 p-4 sm:p-5">
            <dt class="text-sm font-semibold text-brand-700">{{ __('app.festival_final_score') }}</dt>
            <dd class="mt-3 text-3xl font-semibold sm:text-4xl tabular-nums text-brand-700">{{ number_format((float) $entry->result->total_score, 1, '.', '') }}<span class="ml-1 text-sm font-normal text-brand-700">{{ __('app.festival_points_unit') }}</span></dd>
        </div>
        @foreach (['award_total' => 'festival_awards_total', 'rubric_deductions' => 'festival_rubric_deductions_total', 'ad_hoc_penalties' => 'festival_other_penalties_total'] as $key => $label)
            @if (isset($entry->result->publication_details[$key]))
                @php
                    $isPenalty = $key !== 'award_total';
                @endphp
                <div @class(['col-span-full flex flex-wrap items-center justify-between gap-2 rounded-xl border p-4 sm:p-5 lg:col-span-1 lg:block', 'border-rose-200 bg-rose-50' => $isPenalty, 'border-stone-200 bg-slate-50' => ! $isPenalty])>
                    <dt @class(['text-sm leading-5', 'text-rose-700' => $isPenalty, 'text-slate-600' => ! $isPenalty])>{{ __('app.'.$label) }}</dt>
                    <dd @class(['text-2xl font-semibold tabular-nums lg:mt-3', 'text-rose-700' => $isPenalty, 'text-slate-950' => ! $isPenalty])>{{ $isPenalty && (float) $entry->result->publication_details[$key] > 0 ? '−' : '' }}{{ number_format((float) $entry->result->publication_details[$key], 1, '.', '') }}<span class="ml-1 text-sm font-normal text-slate-500">{{ __('app.festival_points_unit') }}</span></dd>
                </div>
            @endif
        @endforeach
    </dl>
    <p class="mt-3 text-sm leading-6 text-slate-600">{{ __('app.festival_result_calculation_help') }}</p>
    <p class="mt-1 text-xs leading-5 text-slate-500">{{ __('app.festival_result_precision_note') }}</p>

    <h3 class="mt-8 text-xl font-semibold">{{ __('app.festival_judge_scorecards') }}</h3>
    <div class="mt-4 grid items-start gap-5 xl:grid-cols-2">
        @foreach ($resultJudges as $judge)
            @php
                $sheet = $judge['sheet'];
            @endphp
            <article class="min-w-0 overflow-hidden rounded-2xl border border-stone-200">
                <header class="flex flex-wrap items-start justify-between gap-3 border-b border-stone-200 bg-slate-50 px-4 py-4 sm:px-5">
                    <div class="min-w-0">
                        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ __('app.festival_judge') }}</p>
                        <h4 class="mt-1 break-words text-lg font-semibold">{{ $sheet->assignment->display_name }}</h4>
                    </div>
                    <div class="rounded-lg border border-stone-200 bg-white px-3 py-2 text-right">
                        <p class="text-xs text-slate-500">{{ __('app.festival_judge_total') }}</p>
                        <p class="mt-1 text-xl font-semibold tabular-nums">{{ number_format((float) $sheet->total_score, 1, '.', '') }} <span class="text-xs font-normal text-slate-500">{{ __('app.festival_points_unit') }}</span></p>
                    </div>
                </header>
                <div class="space-y-6 p-4 sm:p-5">
                    @if ($sheet->comments)
                        <div class="rounded-xl border border-brand-100 bg-brand-50 p-4" data-festival-judge-comment>
                            <h5 class="flex items-center gap-2 text-sm font-semibold text-brand-700"><x-ui.icon name="message-square" class="size-4 shrink-0" />{{ __('app.festival_score_sheet_comment') }}</h5>
                            <p class="mt-2 whitespace-pre-line break-words text-sm leading-6 text-slate-700">{{ $sheet->comments }}</p>
                        </div>
                    @endif
                    @foreach ($judge['sections'] as $section)
                        @php
                            $isDeduction = $section->contribution === \App\Enums\FestivalRubricSectionContribution::Deduction;
                        @endphp
                        <section>
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <h5 class="font-semibold">{{ $section->name }}</h5>
                                <span class="rounded-full px-2.5 py-1 text-xs font-medium {{ $isDeduction ? 'bg-rose-50 text-rose-700' : 'bg-slate-100 text-slate-600' }}">{{ __('app.festival_rubric_'.$section->contribution->value) }}</span>
                            </div>
                            <p class="mt-1 text-xs text-slate-500">{{ __('app.weight') }}: {{ number_format((float) $section->weight, 1, '.', '') }}</p>
                            <div class="mt-4 flex items-center justify-between gap-4 border-b border-stone-200 pb-2 text-xs font-medium text-slate-500" aria-hidden="true">
                                <span>{{ __('app.festival_criteria') }}</span><span>{{ __('app.festival_score_maximum') }}</span>
                            </div>
                            <dl class="divide-y divide-stone-100">
                                @foreach ($section->criteria as $criterion)
                                    @php
                                        $score = $sheet->scores->firstWhere('festival_rubric_criterion_id', $criterion->id);
                                        $scoreValue = $score?->score ?? ($isDeduction ? 0 : null);
                                    @endphp
                                    <div class="py-4">
                                        <div class="flex items-start justify-between gap-4">
                                            <dt class="min-w-0 break-words text-sm font-medium">{{ $criterion->name }}<span class="mt-1 block text-xs font-normal text-slate-500">{{ __('app.weight') }}: {{ number_format((float) $criterion->weight, 1, '.', '') }}</span></dt>
                                            <dd @class(['shrink-0 rounded-lg px-2.5 py-1.5 text-sm font-semibold tabular-nums', 'bg-rose-50 text-rose-700' => $isDeduction, 'bg-slate-50' => ! $isDeduction])><span class="sr-only">{{ __('app.festival_score_maximum') }}: </span>{{ $isDeduction && (float) $scoreValue > 0 ? '−' : '' }}{{ $scoreValue !== null ? number_format((float) $scoreValue, 1, '.', '') : '—' }} <span class="font-normal text-slate-500">/ {{ number_format((float) $criterion->max_score, 1, '.', '') }}</span></dd>
                                        </div>
                                        @if ($score?->comment)
                                            <dd class="mt-3 rounded-r-lg border-l-2 border-brand-500 bg-brand-50 px-3 py-3" data-festival-criterion-comment>
                                                <span class="block text-xs font-semibold text-brand-700">{{ __('app.festival_criterion_feedback') }}</span>
                                                <p class="mt-1 whitespace-pre-line break-words text-sm leading-6 text-slate-700">{{ $score->comment }}</p>
                                            </dd>
                                        @endif
                                    </div>
                                @endforeach
                            </dl>
                        </section>
                    @endforeach
                </div>
            </article>
        @endforeach
    </div>
    @if ($entry->penalties->isNotEmpty())
        <section class="mt-6 rounded-xl border border-rose-200 bg-rose-50 p-5 text-rose-700">
            <h3 class="text-lg font-semibold">{{ __('app.festival_result_table_penalties') }}</h3>
            <ul class="mt-3 divide-y divide-rose-200">
                @foreach ($entry->penalties as $penalty)
                    <li class="flex items-start justify-between gap-4 py-3"><span class="min-w-0 whitespace-pre-line break-words">{{ $penalty->reason }}</span><strong class="shrink-0 tabular-nums">−{{ number_format((float) $penalty->points, 1, '.', '') }} {{ __('app.festival_points_unit') }}</strong></li>
                @endforeach
            </ul>
        </section>
    @endif
    @if ($entry->participants->contains(fn ($participant) => $participant->nominations->isNotEmpty()))
        <section class="mt-6 rounded-xl border border-stone-200 p-5">
            <h3 class="flex items-center gap-2 text-lg font-semibold"><x-ui.icon name="award" class="size-5 text-brand-700" />{{ __('app.festival_nominations') }}</h3>
            <ul class="mt-3 space-y-2">
                @foreach ($entry->participants as $participant)
                    @foreach ($participant->nominations as $nomination)
                        <li><strong>{{ $nomination->name }}</strong><span class="ml-2 text-sm text-slate-600">{{ $participant->displayName() }}</span></li>
                    @endforeach
                @endforeach
            </ul>
        </section>
    @endif
</section>
