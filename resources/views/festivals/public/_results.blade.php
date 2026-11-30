@if ($publicWinnerCategories->isNotEmpty() || $publicNominations->isNotEmpty())
    @php
        $publicStageName = static function ($participant) use ($useVelvetPublicLabels): ?string {
            if (! $useVelvetPublicLabels || ! $participant->is_profile_owner) {
                return null;
            }

            $stageName = trim((string) $participant->portalUser?->stage_name);

            return match ($stageName) {
                'Marsianka' => 'Марсіанка',
                '', '-', '–', '—' => null,
                default => $stageName,
            };
        };
        $publicParticipantLabel = static fn ($participant): string => $useVelvetPublicLabels
            ? ($publicStageName($participant) ?? trim($participant->last_name.' '.$participant->first_name))
            : $participant->displayName();
    @endphp
    <section id="festival-results" class="{{ $landingTemplateKey === 'velvet_night' ? 'velvet-shell' : 'w-full' }} py-6 sm:py-10" data-festival-public-results>
        <header class="mb-6">
            <p class="text-sm festival-muted">{{ $edition->title }}</p>
            <h2 class="mt-1 text-3xl font-semibold festival-text sm:text-4xl">{{ __('app.festival_results') }}</h2>
        </header>
        <div class="grid gap-5 md:grid-cols-2 xl:grid-cols-3">
            @foreach ($publicWinnerCategories as $winners)
                <article class="min-w-0 rounded-2xl border festival-border festival-surface p-5 sm:p-6">
                    <h3 class="text-xl font-semibold festival-text">{{ $winners->first()->entry->category->name }}</h3>
                    <ol class="mt-4 space-y-4">
                        @foreach ($winners as $winner)
                            @php
                                $participants = $winner->entry->participants;
                                $velvetSolo = $useVelvetPublicLabels && $participants->count() === 1;
                                $soloStageName = $velvetSolo ? $publicStageName($participants->first()) : null;
                            @endphp
                            <li class="flex items-start gap-3">
                                <span class="flex size-10 shrink-0 items-center justify-center rounded-full border festival-border font-semibold festival-text" aria-label="{{ __('app.festival_result_rank') }} {{ $winner->rank }}">{{ $winner->rank }}</span>
                                <div class="min-w-0 break-words">
                                    <p class="font-semibold festival-text">{{ $soloStageName ?? $winner->entry->entry_name }}</p>
                                    @if (! $velvetSolo && $participants->isNotEmpty())
                                        <p class="mt-1 text-sm festival-muted">{{ $participants->map($publicParticipantLabel)->join(', ') }}</p>
                                    @endif
                                </div>
                            </li>
                        @endforeach
                    </ol>
                </article>
            @endforeach
        </div>
        @if ($publicNominations->isNotEmpty())
            <h3 class="mb-4 mt-8 text-2xl font-semibold festival-text">{{ __('app.festival_nominations') }}</h3>
            <div class="grid gap-5 md:grid-cols-2 xl:grid-cols-3">
                @foreach ($publicNominations as $nomination)
                    <article class="min-w-0 rounded-2xl border festival-border festival-surface p-5 sm:p-6">
                        <h4 class="text-lg font-semibold festival-text">{{ $nomination->name }}</h4>
                        @if ($useVelvetPublicLabels && filled($nomination->presented_by))
                            <p class="mt-1 text-xs festival-muted" data-festival-nomination-presenter>
                                від {{ $nomination->presented_by }}
                            </p>
                        @endif
                        <ul class="mt-3 space-y-2 festival-muted">
                            @foreach ($nomination->participants as $participant)
                                <li class="break-words">{{ $publicParticipantLabel($participant) }}</li>
                            @endforeach
                        </ul>
                    </article>
                @endforeach
            </div>
        @endif
    </section>
@endif
