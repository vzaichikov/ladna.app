@extends('layouts.public', ['hideAppFooter' => true])

@section('title', __('app.festivals').' - '.$account->name)

@section('publicFooter')
    <x-ui.powered-footer :account="$account" :show-locale-switcher="true" class="mx-auto max-w-6xl bg-canvas px-5 pb-8 sm:px-8" />
@endsection

@section('content')
<main class="min-h-[calc(100vh-8rem)] bg-canvas text-slate-950">
    <section class="mx-auto max-w-6xl px-5 py-8 sm:px-8 sm:py-12">
        <x-ui.public-studio-header :account="$account" />

        <header class="mt-8">
            <p class="text-sm font-semibold text-brand-700">{{ $account->name }}</p>
            <h1 class="mt-1 text-4xl font-semibold leading-tight sm:text-5xl">{{ __('app.festivals') }}</h1>
            <p class="mt-3 max-w-2xl text-base leading-7 text-slate-500">{{ __('app.festivals_public_intro') }}</p>
        </header>

        <div class="mt-6 grid gap-5 md:grid-cols-2 lg:grid-cols-3" data-public-festivals-list>
            @forelse ($editions as $edition)
                <x-ui.public-festival-card :account="$account" :edition="$edition" />
            @empty
                <div class="md:col-span-2 lg:col-span-3">
                    <x-ui.empty-state icon="trophy">{{ __('app.festivals_public_empty') }}</x-ui.empty-state>
                </div>
            @endforelse
        </div>

        @if ($editions->hasPages())
            <div class="mt-8">{{ $editions->links() }}</div>
        @endif
    </section>
</main>
@endsection
