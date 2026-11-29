@props(['account', 'events', 'festivals', 'listings'])

@if ($listings->isNotEmpty())
    <section class="mt-10" data-public-studio-listings>
        <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <h2 class="text-2xl font-semibold text-slate-950">{{ __('app.customer_events_and_festivals') }}</h2>
                <p class="mt-2 text-sm leading-6 text-slate-500">{{ __('app.studio_public_listings_copy') }}</p>
            </div>
            <div class="flex flex-wrap gap-2">
                @if ($events->isNotEmpty())
                    <x-ui.button :href="route('public.events.index', $account->slug)" variant="secondary" size="sm">
                        {{ __('app.events_view_all_public') }}
                        <x-ui.icon name="arrow-right" class="h-4 w-4" />
                    </x-ui.button>
                @endif
                @if ($festivals->isNotEmpty())
                    <x-ui.button :href="route('public.festivals.index', $account->slug)" variant="secondary" size="sm">
                        {{ __('app.festivals_view_all_public') }}
                        <x-ui.icon name="arrow-right" class="h-4 w-4" />
                    </x-ui.button>
                @endif
            </div>
        </div>

        <div
            class="mt-5 grid snap-x snap-mandatory auto-cols-[86%] grid-flow-col gap-4 overflow-x-auto pb-3 scrollbar-thin sm:auto-cols-[22rem] lg:auto-cols-[24rem]"
            aria-label="{{ __('app.customer_events_and_festivals') }}"
            tabindex="0"
            @if ($events->isNotEmpty()) data-public-events-rail @endif
            @if ($festivals->isNotEmpty()) data-public-festivals-rail @endif
        >
            @foreach ($listings as $listing)
                @if ($listing instanceof \App\Models\FestivalEdition)
                    <x-ui.public-festival-card :account="$account" :edition="$listing" class="snap-start" />
                @else
                    <x-ui.public-event-card :account="$account" :event="$listing" class="snap-start" />
                @endif
            @endforeach
        </div>
    </section>
@endif
