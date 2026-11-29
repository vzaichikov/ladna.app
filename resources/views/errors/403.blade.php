@php
    $isStreamError = request()->is('festival-stream/*');
    $mainSite = rtrim((string) config('app.url'), '/');
@endphp

<x-ui.error-page
    status="403"
    :image="($isStreamError ? $mainSite.'/' : '').'assets/brand/errors/403-forbidden-cutout.png'"
    :copy-key="$isStreamError ? '403_stream' : null"
    :show-login="! $isStreamError"
    :default-locale="$isStreamError ? request()->getPreferredLanguage(['uk', 'en']) : 'en'"
    :home-origin="$isStreamError ? $mainSite : null"
/>
