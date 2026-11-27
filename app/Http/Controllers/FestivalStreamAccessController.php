<?php

namespace App\Http\Controllers;

use App\Enums\FestivalAdmissionDeliveryMode;
use App\Enums\FestivalStreamProvider;
use App\Enums\FestivalTicketOrderStatus;
use App\Enums\FestivalTicketStatus;
use App\Models\Account;
use App\Models\FestivalOnlineStream;
use App\Models\FestivalPortalUser;
use App\Models\FestivalStreamEntitlement;
use App\Models\FestivalTicketOrder;
use App\Support\Festivals\FestivalStreamAccessService;
use App\Support\Festivals\FestivalStreamViewer;
use App\Support\Festivals\FestivalYouTubeVideo;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class FestivalStreamAccessController extends Controller
{
    public function __construct(private readonly FestivalStreamAccessService $access) {}

    public function watch(Request $request, string $accountSlug, string $accessToken, FestivalStreamEntitlement $festivalStreamEntitlement): RedirectResponse
    {
        [, $portalUser] = $this->orderGuest($request, $accountSlug, $accessToken, $festivalStreamEntitlement);
        $entitlement = $this->access->acquireLease($festivalStreamEntitlement, $portalUser, (string) $request->ip(), requireOpen: false);
        $token = $this->access->bootstrapToken($entitlement, (string) $request->ip());
        $gateway = rtrim((string) config('services.festival_stream.public_url'), '/');
        abort_if($gateway === '', 503, __('app.festival_stream_unavailable'));

        return redirect()->away($gateway.'/festival-stream/bootstrap?token='.rawurlencode($token));
    }

    public function bootstrap(Request $request): RedirectResponse
    {
        try {
            $viewer = $this->access->consumeBootstrapCredential((string) $request->query('token'), (string) $request->ip(), requireOpen: false);
        } catch (ModelNotFoundException|ValidationException) {
            abort(403, __('app.festival_stream_unavailable'));
        }
        $sessionSeconds = $viewer->isStaffPreview
            ? (int) config('services.festival_stream.staff_preview_session_seconds', 7200)
            : (int) config('services.festival_stream.session_seconds', 28800);
        $cookie = cookie(
            $this->access->viewerCookieName($viewer->stream->path),
            $this->access->viewerCredentialCookie($viewer, (string) $request->ip()),
            (int) ceil($sessionSeconds / 60),
            '/',
            null,
            true,
            true,
            false,
            'lax',
        );

        return redirect('/festival-stream/watch/'.rawurlencode($viewer->stream->path))->withCookie($cookie);
    }

    public function player(Request $request, string $path): Response
    {
        $viewer = $this->authorizeCookie($request, $path);
        $viewer->stream->loadMissing(['edition.coverMedia', 'edition.mobileCoverMedia']);
        $playbackOpen = $viewer->isStaffPreview || $viewer->stream->isOpen();
        $edition = $viewer->stream->edition;
        $startsAt = $edition->starts_at->copy()->timezone($edition->timezone);
        $publicUrl = rtrim((string) config('services.festival_stream.public_url'), '/');
        $youtubeEmbedUrl = $playbackOpen && $viewer->stream->provider === FestivalStreamProvider::YouTube
            ? FestivalYouTubeVideo::embedUrl($viewer->stream->youtube_video_id)
            : '';
        abort_if($playbackOpen && $viewer->stream->provider === FestivalStreamProvider::YouTube && $youtubeEmbedUrl === '', 503, __('app.festival_stream_unavailable'));
        $contentSecurityPolicy = "frame-ancestors 'self' ".rtrim((string) config('app.url'), '/');
        if ($viewer->stream->provider === FestivalStreamProvider::YouTube) {
            $contentSecurityPolicy = 'frame-src https://www.youtube-nocookie.com; '.$contentSecurityPolicy;
        }

        return response()->view('festivals.portal.stream-player', [
            'account' => $viewer->account,
            'disablePublicPwa' => true,
            'isEmbed' => $viewer->isStaffPreview,
            'isStaffPreview' => $viewer->isStaffPreview,
            'stream' => $viewer->stream,
            'playbackOpen' => $playbackOpen,
            'heroUrl' => ($edition->coverMedia ?? $edition->mobileCoverMedia)?->url(),
            'mobileHeroUrl' => $edition->mobileCoverMedia?->url(),
            'startsAt' => $startsAt,
            'countdownSeconds' => max(0, (int) now()->diffInSeconds($startsAt, false)),
            'refreshUrl' => $viewer->entitlement
                ? rtrim((string) config('app.url'), '/').route('public.festival-orders.stream.watch', [
                    $viewer->account->slug,
                    $viewer->entitlement->ticket->order->access_token_encrypted,
                    $viewer->entitlement,
                ], absolute: false)
                : $request->url(),
            'playlistUrl' => $playbackOpen && $viewer->stream->provider === FestivalStreamProvider::MediaMtx
                ? $publicUrl.'/hls/'.rawurlencode($path).'/index.m3u8'
                : '',
            'youtubeEmbedUrl' => $youtubeEmbedUrl,
            'heartbeatUrl' => $publicUrl.'/festival-stream/heartbeat/'.rawurlencode($path),
        ])->withHeaders([
            'Content-Security-Policy' => $contentSecurityPolicy,
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    public function heartbeat(Request $request, string $path): Response
    {
        $viewer = $this->authorizeCookie($request, $path);

        return response()->noContent()->withHeaders([
            'X-Festival-Stream-Open' => $viewer->isStaffPreview || $viewer->stream->isOpen() ? '1' : '0',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    public function release(Request $request, string $accountSlug, string $accessToken, FestivalStreamEntitlement $festivalStreamEntitlement): RedirectResponse
    {
        [$account, $portalUser] = $this->orderGuest($request, $accountSlug, $accessToken, $festivalStreamEntitlement);
        $this->access->releaseLeases($festivalStreamEntitlement, $portalUser);

        return redirect()
            ->route('public.festival-orders.show', [$account->slug, $accessToken])
            ->with('status', __('app.festival_stream_devices_released'));
    }

    public function gatewayAuthorize(Request $request): Response
    {
        if (! $this->validInternalSecret((string) $request->header('X-Festival-Stream-Secret'))) {
            return response('', 401);
        }
        $path = (string) $request->header('X-Festival-Stream-Path');
        $ip = (string) $request->header('X-Original-Client-IP');
        $cookie = (string) $request->cookie($this->access->viewerCookieName($path));
        if ($path === '' || $ip === '' || $cookie === '') {
            return response('', 401);
        }
        try {
            $viewer = $this->access->authorizeViewerCredential($cookie, $path, $ip);
        } catch (ModelNotFoundException|ValidationException) {
            return response('', 403);
        }
        if ($viewer->stream->provider !== FestivalStreamProvider::MediaMtx) {
            return response('', 403);
        }

        return response()->noContent();
    }

    public function publisherAuthorize(Request $request): Response
    {
        $secret = (string) $request->header('X-Festival-Stream-Secret');
        if (! $this->validInternalSecret($secret)
            || $request->input('action') !== 'publish'
            || $request->input('protocol') !== 'rtmp') {
            return response('', 401);
        }
        $stream = FestivalOnlineStream::query()
            ->where('path', (string) $request->input('path'))
            ->where('is_enabled', true)
            ->where('provider', FestivalStreamProvider::MediaMtx->value)
            ->first();
        if (! $stream) {
            return response('', 401);
        }
        try {
            $this->access->assertCapabilityAvailable($stream);
        } catch (ValidationException) {
            return response('', 401);
        }
        $query = [];
        parse_str(ltrim((string) $request->input('query'), '?'), $query);
        $publisherToken = (string) ($query['token'] ?? $request->input('password', ''));
        if ($publisherToken === '' || ! hash_equals($stream->publisher_token_hash, hash('sha256', $publisherToken))) {
            return response('', 401);
        }

        return response()->noContent();
    }

    private function authorizeCookie(Request $request, string $path): FestivalStreamViewer
    {
        $cookie = (string) $request->cookie($this->access->viewerCookieName($path));
        abort_if($cookie === '', 403, __('app.festival_stream_unavailable'));

        try {
            return $this->access->authorizeViewerCredential($cookie, $path, (string) $request->ip(), requireOpen: false);
        } catch (ModelNotFoundException|ValidationException) {
            abort(403, __('app.festival_stream_unavailable'));
        }
    }

    private function validInternalSecret(string $secret): bool
    {
        $configured = (string) config('services.festival_stream.internal_secret');

        return $configured !== '' && $secret !== '' && hash_equals($configured, $secret);
    }

    /** @return array{Account, FestivalPortalUser} */
    private function orderGuest(
        Request $request,
        string $accountSlug,
        string $accessToken,
        FestivalStreamEntitlement $entitlement,
    ): array {
        $account = $request->attributes->get('festivalAccount');
        abort_unless($account instanceof Account && $account->slug === $accountSlug, 404);
        $order = FestivalTicketOrder::query()
            ->whereBelongsTo($account)
            ->where('access_token_hash', hash('sha256', $accessToken))
            ->where('status', FestivalTicketOrderStatus::Paid->value)
            ->with('portalUser')
            ->whereHas('tickets', fn ($query) => $query
                ->where('status', FestivalTicketStatus::Valid->value)
                ->whereHas('admissionType', fn ($query) => $query
                    ->where('delivery_mode', FestivalAdmissionDeliveryMode::OnlineStream->value))
                ->whereHas('streamEntitlement', fn ($query) => $query
                    ->whereKey($entitlement->id)
                    ->where('account_id', $account->id)))
            ->firstOrFail();
        $portalUser = $order->portalUser;
        abort_unless($portalUser instanceof FestivalPortalUser
            && $portalUser->account_id === $account->id
            && $portalUser->id === $entitlement->festival_portal_user_id
            && $portalUser->is_active, 404);

        return [$account, $portalUser];
    }
}
