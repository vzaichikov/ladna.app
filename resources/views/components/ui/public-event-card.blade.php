@props(['account', 'event'])

@php
    $cover = $event->media->firstWhere('is_cover', true);
    $startsAt = $event->starts_at->timezone($event->timezone);
    $endsAt = $event->ends_at->timezone($event->timezone);
    $timeLabel = $startsAt->isSameDay($endsAt)
        ? $startsAt->format('H:i').'–'.$endsAt->format('H:i')
        : $startsAt->format('H:i').' — '.$endsAt->format('d.m.Y H:i');
@endphp

<a
    href="{{ route('public.events.show', [$account->slug, $event->slug]) }}"
    {{ $attributes->class('group flex h-full flex-col overflow-hidden rounded-2xl border border-stone-200 bg-white shadow-crm transition hover:-translate-y-0.5 hover:border-brand-200') }}
    data-public-event-card
>
    @if ($cover?->imageUrl())
        <img src="{{ $cover->imageUrl() }}" alt="{{ $cover->alt_text ?: $event->title }}" class="aspect-[16/9] w-full object-cover">
    @else
        <span class="flex aspect-[16/9] w-full items-center justify-center bg-brand-50">
            <img src="{{ $account->logoUrl() }}" alt="" class="h-16 w-16 object-contain opacity-70">
        </span>
    @endif

    <span class="flex flex-1 flex-col p-5">
        <span class="mb-3 flex flex-wrap items-center gap-2">
            <span class="text-xs font-semibold uppercase tracking-wide text-brand-700">{{ __('app.event') }}</span>
            @if ($event->ends_at->lessThanOrEqualTo(now()))
                <span class="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-700" data-public-listing-ended>
                    <x-ui.icon name="check" class="h-3.5 w-3.5" />
                    {{ __('app.ended') }}
                </span>
            @endif
        </span>
        <span class="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm font-semibold text-brand-700">
            <time datetime="{{ $startsAt->toIso8601String() }}">{{ $startsAt->format('d.m.Y') }}</time>
            <span aria-hidden="true">·</span>
            <span>{{ $timeLabel }}</span>
        </span>
        <span class="mt-2 block text-xl font-semibold leading-tight text-slate-950">{{ $event->title }}</span>
        @if ($event->summary)
            <span class="mt-2 line-clamp-3 text-sm leading-6 text-slate-500">{{ $event->summary }}</span>
        @endif
    </span>
</a>
