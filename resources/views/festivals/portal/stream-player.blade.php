@extends('layouts.festival-portal')

@section('title', __('app.festival_online_stream'))

@section('content')
@php($isYouTube = $stream->provider === \App\Enums\FestivalStreamProvider::YouTube)
@if ($isStaffPreview)
<main data-festival-stream-staff-preview class="relative h-dvh overflow-hidden bg-black">
    @if($isYouTube)
        <iframe data-festival-stream-player data-stream-provider="youtube" data-heartbeat-url="{{ $heartbeatUrl }}" src="{{ $youtubeEmbedUrl }}" title="{{ __('app.festival_stream_youtube_player_title') }}" allow="autoplay; encrypted-media; picture-in-picture; fullscreen" allowfullscreen sandbox="allow-scripts allow-same-origin allow-presentation" referrerpolicy="strict-origin-when-cross-origin" scrolling="no" class="block h-full w-full border-0 bg-black"></iframe>
    @else
        <video data-festival-stream-player data-stream-provider="mediamtx" data-playlist-url="{{ $playlistUrl }}" data-heartbeat-url="{{ $heartbeatUrl }}" controls autoplay playsinline class="h-full w-full bg-black object-contain"></video>
    @endif
    <div data-festival-stream-error class="absolute inset-x-4 bottom-4 hidden rounded-xl border border-rose-400/30 bg-slate-950/90 p-4 text-sm text-rose-100 shadow-2xl">{{ __('app.festival_stream_unavailable') }}</div>
</main>
@else
<main class="min-h-screen bg-slate-950 px-4 py-6 text-white sm:px-6">
    <div class="mx-auto max-w-6xl">
        <div class="mb-5 flex items-center justify-between gap-4">
            <div>
                <p class="text-sm font-semibold text-brand-300">{{ __('app.festival_online_stream') }}</p>
                <h1 class="mt-1 text-2xl font-semibold">{{ $stream->edition->title }}</h1>
            </div>
        </div>
        <div class="overflow-hidden rounded-2xl border border-white/10 bg-black shadow-2xl">
            @if (! $playbackOpen)
                <div data-festival-stream-waiting data-heartbeat-url="{{ $heartbeatUrl }}" data-refresh-url="{{ $refreshUrl }}" class="relative isolate flex min-h-96 flex-col justify-end overflow-hidden bg-slate-900 sm:aspect-video">
                    @if ($heroUrl)
                        <picture class="absolute inset-0 -z-20">
                            @if ($mobileHeroUrl)
                                <source media="(max-width: 767px)" srcset="{{ $mobileHeroUrl }}">
                            @endif
                            <img src="{{ $heroUrl }}" alt="" class="h-full w-full object-cover">
                        </picture>
                    @endif
                    <div class="absolute inset-0 -z-10 bg-linear-to-t from-slate-950 via-slate-950/65 to-slate-950/15" aria-hidden="true"></div>
                    <div class="flex flex-col items-center gap-4 px-5 py-8 text-center sm:p-12">
                        <p class="text-sm font-semibold text-white/80">{{ __('app.festival_stream_waiting_title') }}</p>
                        <div @if ($countdownSeconds === 0) hidden @endif data-festival-stream-countdown-panel>
                            <p class="mb-2 text-sm text-white/80">{{ __('app.festival_stream_festival_starts_in') }}</p>
                            @if ($countdownSeconds > 0)
                                <p data-festival-stream-countdown data-starts-at="{{ $startsAt->toIso8601String() }}" class="font-mono text-4xl font-semibold tabular-nums tracking-tight sm:text-6xl" aria-label="{{ __('app.festival_stream_festival_starts_in') }}">{{ sprintf('%02d:%02d:%02d', intdiv($countdownSeconds, 3600), intdiv($countdownSeconds % 3600, 60), $countdownSeconds % 60) }}</p>
                                <p class="mt-2 text-xs text-white/60">{{ __('app.festival_stream_countdown_units') }}</p>
                            @endif
                        </div>
                        <p data-festival-stream-waiting-message @if ($countdownSeconds > 0) hidden @endif class="text-xl font-semibold sm:text-3xl">{{ __('app.festival_stream_waiting_for_host') }}</p>
                        <p class="text-sm text-white/80">{{ __('app.festival_stream_scheduled_start') }} <time datetime="{{ $startsAt->toIso8601String() }}">{{ $startsAt->translatedFormat('j F Y, H:i') }}</time> · {{ $startsAt->timezoneName }}</p>
                        <x-ui.button :href="$refreshUrl" variant="sidebar" size="lg">{{ __('app.festival_stream_refresh_page') }}</x-ui.button>
                        <p class="max-w-md text-sm leading-6 text-white/70">{{ __('app.festival_stream_waiting_help') }}</p>
                    </div>
                </div>
            @elseif($isYouTube)
                <iframe data-festival-stream-player data-stream-provider="youtube" data-heartbeat-url="{{ $heartbeatUrl }}" data-refresh-url="{{ $refreshUrl }}" src="{{ $youtubeEmbedUrl }}" title="{{ __('app.festival_stream_youtube_player_title') }}" allow="autoplay; encrypted-media; picture-in-picture; fullscreen" allowfullscreen sandbox="allow-scripts allow-same-origin allow-presentation" referrerpolicy="strict-origin-when-cross-origin" scrolling="no" class="block aspect-video w-full border-0 bg-black"></iframe>
            @else
                <video data-festival-stream-player data-stream-provider="mediamtx" data-playlist-url="{{ $playlistUrl }}" data-heartbeat-url="{{ $heartbeatUrl }}" data-refresh-url="{{ $refreshUrl }}" controls autoplay playsinline class="aspect-video w-full bg-black"></video>
            @endif
        </div>
        <div data-festival-stream-error class="mt-4 hidden rounded-xl border border-rose-400/30 bg-rose-500/10 p-4 text-sm text-rose-100">
            <p>{{ __('app.festival_stream_unavailable') }}</p>
            <a data-festival-stream-reconnect href="{{ $refreshUrl }}" class="mt-3 inline-flex min-h-11 items-center font-semibold underline underline-offset-4">{{ __('app.festival_stream_reconnect') }}</a>
        </div>
    </div>
</main>
@endif
@endsection
