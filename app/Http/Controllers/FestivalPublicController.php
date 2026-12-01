<?php

namespace App\Http\Controllers;

use App\Enums\FestivalAdmissionDeliveryMode;
use App\Enums\FestivalEditionStatus;
use App\Enums\FestivalPortalRole;
use App\Enums\FestivalTicketOrderStatus;
use App\Enums\FestivalTicketStatus;
use App\Enums\IntegrationProvider;
use App\Models\Account;
use App\Models\FestivalEdition;
use App\Models\FestivalPortalUser;
use App\Models\FestivalTicketOrder;
use App\Support\CustomerAuth\CustomerAuthAvailability;
use App\Support\Festivals\FestivalHallOccupancy;
use App\Support\Festivals\FestivalLandingRegistry;
use App\Support\Festivals\FestivalPublicProgram;
use App\Support\Festivals\FestivalQrToken;
use App\Support\Festivals\FestivalTicketPdf;
use App\Support\Festivals\FestivalTimelinePresenter;
use App\Support\Payments\MonopayGateway;
use App\Support\Payments\MonopayIframeCompatibility;
use App\Support\Payments\PaymentCheckout;
use App\Support\Payments\PaymentGatewayRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class FestivalPublicController extends Controller
{
    public function index(Request $request, string $accountSlug): View
    {
        $account = $this->account($request, $accountSlug);
        $editions = FestivalEdition::query()->whereBelongsTo($account)->published()->publiclyVisible()->with(['series', 'coverMedia'])->orderBy('starts_at')->paginate(24);

        return view('festivals.public.index', compact('account', 'editions'));
    }

    public function show(
        Request $request,
        string $accountSlug,
        string $editionSlug,
        FestivalLandingRegistry $landingRegistry,
        FestivalTimelinePresenter $timelinePresenter,
        PaymentGatewayRegistry $gateways,
        CustomerAuthAvailability $authAvailability,
    ): View {
        $account = $this->account($request, $accountSlug);
        $useVelvetPublicLabels = $account->slug === 'charmpole'
            && $editionSlug === 'charm-exotic-fest-velvet-night-autumn-2026';
        $loadPublicParticipant = function ($query) use ($account) {
            return $query->where('festival_participants.account_id', $account->id)
                ->select(['festival_participants.id', 'first_name', 'last_name', 'patronymic', 'festival_portal_user_id', 'is_profile_owner'])
                ->with(['portalUser' => fn ($users) => $users->where('account_id', $account->id)->select(['id', 'stage_name'])]);
        };

        $edition = FestivalEdition::query()->whereBelongsTo($account)->published()->publiclyVisible()->where('slug', $editionSlug)
            ->with([
                'series.telegramBotInstallation',
                'sections' => fn ($query) => $query->where('visibility', 'public')->where('is_active', true),
                'media' => fn ($query) => $query->where('is_active', true),
                'admissionTypes' => fn ($query) => $query->availableForSale()->where('is_assigned_seating', false)->with('onlineStream'),
                'results' => fn ($query) => $query->whereNotNull('published_at')->whereBetween('rank', [1, 3])->select(['id', 'festival_edition_id', 'festival_entry_id', 'rank']),
                'results.entry:id,festival_category_id,entry_name',
                'results.entry.category:id,name,sort_order',
                'results.entry.participants' => $loadPublicParticipant,
            ])
            ->withExists(['publicProgramSlots as has_public_program', 'results as has_published_results' => fn ($query) => $query->whereNotNull('published_at')])
            ->firstOrFail();
        $publicWinnerCategories = $edition->results->sortBy('rank')->groupBy('entry.festival_category_id')
            ->sortBy(fn ($results) => $results->first()->entry->category->sort_order);
        $publishedParticipant = fn ($query) => $query->where('festival_participants.account_id', $account->id)
            ->whereHas('entries', fn ($query) => $query->where('festival_edition_id', $edition->id)
                ->whereHas('result', fn ($query) => $query->whereNotNull('published_at')));
        $publicNominations = $edition->nominations()->where('account_id', $account->id)->where('is_active', true)
            ->whereHas('participants', $publishedParticipant)
            ->with(['participants' => fn ($query) => $loadPublicParticipant($publishedParticipant($query))
                ->with([
                    'entries' => fn ($query) => $query->where('festival_entries.account_id', $account->id)
                        ->where('festival_edition_id', $edition->id)
                        ->whereHas('result', fn ($query) => $query->whereNotNull('published_at'))
                        ->has('participants', '=', 1)
                        ->orderBy('festival_entries.id')
                        ->select(['festival_entries.id', 'entry_name']),
                ])
                ->orderBy('last_name')->orderBy('first_name')])
            ->orderBy('sort_order')->orderBy('id')->get(['id', 'name', 'presented_by']);
        $landingTemplateKey = $landingRegistry->effectiveTemplateKey($edition, $account);
        $landingPaletteKey = $landingRegistry->effectivePaletteKey($edition);
        $landingTemplate = $landingRegistry->template($landingTemplateKey);
        $timelineWithinDates = $edition->status !== FestivalEditionStatus::Completed && $timelinePresenter->isWithinLocalDates($edition);
        $publicTimelineViews = $timelinePresenter->publicScenes($edition);
        $timelinePollingUrl = route('public.festivals.timeline', [$account->slug, $edition->slug]);
        $festivalTicketSalesOpen = $edition->ticketSalesAreOpen();
        $festivalAdmissionOptions = $edition->admissionTypes->map(function ($type): array {
            $price = $type->currentPrice();
            $remainingQuantity = $type->remainingQuantity();
            $maxQuantity = min($type->max_per_order, $remainingQuantity);
            $earlyBirdAvailable = $price['tier'] === 'early_bird';
            $earlyBirdMaxQuantity = $maxQuantity;

            if ($earlyBirdAvailable && $type->early_bird_quota !== null) {
                $earlyBirdSoldOrHeld = (int) $type->orderItems()
                    ->where('price_tier', 'early_bird')
                    ->whereHas('order', fn ($query) => $query
                        ->whereIn('status', [FestivalTicketOrderStatus::Pending->value, FestivalTicketOrderStatus::Paid->value])
                        ->where(fn ($query) => $query
                            ->where('status', '!=', FestivalTicketOrderStatus::Pending->value)
                            ->orWhere('expires_at', '>', now())))
                    ->sum('quantity');
                $earlyBirdMaxQuantity = min($maxQuantity, max(0, $type->early_bird_quota - $earlyBirdSoldOrHeld));
            }

            return [
                'id' => $type->id,
                'name' => $type->name,
                'description' => $type->description,
                'price_cents' => $price['price_cents'],
                'regular_price_cents' => $type->price_cents,
                'early_bird_price_cents' => $earlyBirdAvailable ? $type->early_bird_price_cents : null,
                'early_bird_max_quantity' => $earlyBirdAvailable ? $earlyBirdMaxQuantity : 0,
                'early_bird_available' => $earlyBirdAvailable,
                'remaining_quantity' => $remainingQuantity,
                'max_quantity' => $maxQuantity,
                'sales_open' => $type->saleIsOpen(),
                'exclusive' => $type->delivery_mode === FestivalAdmissionDeliveryMode::OnlineStream,
            ];
        });
        $festivalSeatPickerAvailable = $edition->assigned_seating_enabled
            && filled($edition->seating_floors)
            && $festivalTicketSalesOpen;
        $festivalPaymentSettings = $gateways->availableSettingsFor($account);
        $festivalGoogleEmailPrefillAvailable = $authAvailability->googleSetting() !== null;
        $telegramInstallation = $edition->series->telegramBotInstallation;
        $festivalTelegramBotUrl = $telegramInstallation?->is_enabled && filled($telegramInstallation->bot_username)
            ? 'https://t.me/'.ltrim((string) $telegramInstallation->bot_username, '@')
            : null;
        $authenticatedPortalUser = $request->user('festival');
        $festivalFriendPurchase = $request->boolean('friends')
            && $authenticatedPortalUser instanceof FestivalPortalUser
            && $authenticatedPortalUser->account_id === $account->id
            && $authenticatedPortalUser->role === FestivalPortalRole::Registrant
            && $authenticatedPortalUser->is_active;
        $festivalCheckoutPrefill = $festivalFriendPurchase ? [
            'buyer_name' => $authenticatedPortalUser->displayName(),
            'buyer_email' => $authenticatedPortalUser->email,
            'buyer_email_confirmation' => $authenticatedPortalUser->email,
            'buyer_phone' => $authenticatedPortalUser->phone,
        ] : [];

        return view($landingTemplate['view'], compact(
            'account',
            'edition',
            'landingTemplateKey',
            'landingPaletteKey',
            'publicTimelineViews',
            'timelineWithinDates',
            'timelinePollingUrl',
            'festivalAdmissionOptions',
            'festivalTicketSalesOpen',
            'festivalSeatPickerAvailable',
            'festivalPaymentSettings',
            'festivalGoogleEmailPrefillAvailable',
            'festivalTelegramBotUrl',
            'festivalFriendPurchase',
            'festivalCheckoutPrefill',
            'publicWinnerCategories',
            'publicNominations',
            'useVelvetPublicLabels',
        ));
    }

    public function results(Request $request, string $accountSlug, string $editionSlug, FestivalLandingRegistry $landingRegistry): View
    {
        $account = $this->account($request, $accountSlug);
        $useVelvetPublicLabels = $account->slug === 'charmpole'
            && $editionSlug === 'charm-exotic-fest-velvet-night-autumn-2026';
        $edition = FestivalEdition::query()->whereBelongsTo($account)->published()->publiclyVisible()
            ->where('slug', $editionSlug)
            ->with([
                'results' => fn ($query) => $query->whereNotNull('published_at')->orderBy('rank')->orderBy('id')
                    ->select(['id', 'festival_edition_id', 'festival_entry_id', 'rank', 'total_score']),
                'results.entry:id,festival_category_id,entry_name',
                'results.entry.category:id,name,sort_order',
            ])->when($useVelvetPublicLabels, fn ($query) => $query->with([
                'results.entry.participants' => fn ($query) => $query->where('festival_participants.account_id', $account->id)
                    ->select(['festival_participants.id', 'festival_portal_user_id', 'is_profile_owner'])
                    ->with(['portalUser' => fn ($query) => $query->where('account_id', $account->id)->select(['id', 'stage_name'])]),
            ]))->firstOrFail();
        $publicEntryNames = $edition->results->mapWithKeys(function ($result) use ($useVelvetPublicLabels): array {
            $entry = $result->entry;
            $participant = $useVelvetPublicLabels && $entry->participants->count() === 1 ? $entry->participants->first() : null;
            $stageName = $participant?->is_profile_owner ? trim((string) $participant->portalUser?->stage_name) : '';

            return [$entry->id => match ($stageName) {
                'Marsianka' => 'Марсіанка',
                '', '-', '–', '—' => $entry->entry_name,
                default => $stageName,
            }];
        });
        $resultCategories = $edition->results->groupBy('entry.festival_category_id')
            ->sortBy(fn ($results): string => sprintf('%010d:%020d', $results->first()->entry->category->sort_order, $results->first()->entry->festival_category_id));
        $activeCategoryId = $resultCategories->has($request->integer('category'))
            ? $request->integer('category')
            : $resultCategories->keys()->first();
        $activeResults = $resultCategories->get($activeCategoryId, collect());

        return view('festivals.public.results', [
            ...compact('account', 'edition', 'resultCategories', 'activeCategoryId', 'activeResults', 'publicEntryNames'),
            'landingTemplateKey' => $landingRegistry->effectiveTemplateKey($edition, $account),
            'landingPaletteKey' => $landingRegistry->effectivePaletteKey($edition),
        ]);
    }

    public function program(
        Request $request,
        string $accountSlug,
        string $editionSlug,
        FestivalLandingRegistry $landingRegistry,
        FestivalTimelinePresenter $timelinePresenter,
        FestivalPublicProgram $publicProgram,
    ): Response {
        $account = $this->account($request, $accountSlug);
        $edition = FestivalEdition::query()->whereBelongsTo($account)->published()->publiclyVisible()
            ->where('slug', $editionSlug)->firstOrFail();
        $publicTimelineViews = $timelinePresenter->publicScenes($edition);
        $program = $publicTimelineViews->isEmpty() ? $publicProgram->stages($edition) : [];
        $programPollingUrl = route('public.festivals.program', [$account->slug, $edition->slug, 'fragment' => 1]);
        $data = compact('account', 'edition', 'publicTimelineViews', 'program', 'programPollingUrl');

        if ($request->boolean('fragment')) {
            return response()->view('festivals.public._program', $data)->header('Cache-Control', 'no-store');
        }

        abort_if($program === [] && $publicTimelineViews->isEmpty(), 404);

        return response()->view('festivals.public.program', [
            ...$data,
            'landingTemplateKey' => $landingRegistry->effectiveTemplateKey($edition, $account),
            'landingPaletteKey' => $landingRegistry->effectivePaletteKey($edition),
        ]);
    }

    public function order(Request $request, string $accountSlug, string $accessToken, FestivalQrToken $qr): Response
    {
        $account = $this->account($request, $accountSlug);
        $order = $this->ticketOrder($account, $accessToken, [
            'edition',
            'items',
            'tickets.admissionType',
            'tickets.orderItem',
            'tickets.seat.edition',
            'tickets.streamEntitlement.stream',
        ]);
        $qrCodes = $this->ticketsAreAvailable($order)
            ? $order->tickets
                ->filter(fn ($ticket): bool => $ticket->status === FestivalTicketStatus::Valid
                    && $ticket->admissionType?->delivery_mode === FestivalAdmissionDeliveryMode::Venue)
                ->mapWithKeys(fn ($ticket): array => [$ticket->id => $qr->dataUri($ticket)])
            : collect();
        $ownSeatIds = $order->tickets->whereIn('id', $qrCodes->keys())->pluck('festival_seat_id')->filter()->values()->all();
        $ownSeatMap = $ownSeatIds !== [] ? app(FestivalHallOccupancy::class)->forOrder($order->edition, $ownSeatIds) : null;
        $statusUrl = route('public.festival-orders.status', [$account->slug, $accessToken]);
        $pdfUrl = route('public.festival-orders.pdf', [$account->slug, $accessToken]);
        $paymentUrl = $this->paymentIsAvailable($order) && $this->paymentLauncherData($order) !== null
            ? route('public.festival-orders.payment', [$account->slug, $accessToken])
            : null;

        return response()
            ->view('festivals.public.order', compact('account', 'order', 'qrCodes', 'statusUrl', 'pdfUrl', 'paymentUrl', 'ownSeatMap'))
            ->withHeaders($this->privateHeaders());
    }

    public function orderPayment(
        Request $request,
        string $accountSlug,
        string $accessToken,
        MonopayIframeCompatibility $iframeCompatibility,
    ): RedirectResponse|Response {
        $account = $this->account($request, $accountSlug);
        $order = $this->ticketOrder($account, $accessToken, ['edition']);
        $returnUrl = route('public.festival-orders.show', [$account->slug, $accessToken]);

        if (! $this->paymentIsAvailable($order)) {
            return redirect()->to($returnUrl);
        }

        $launcher = $this->paymentLauncherData($order);
        abort_if($launcher === null, 404);

        if ($launcher['type'] === 'redirect') {
            return redirect()->away($launcher['url']);
        }

        if ($launcher['type'] === 'form') {
            $checkout = PaymentCheckout::form($launcher['url'], $launcher['fields'], method: $launcher['method']);

            return response()
                ->view('payments.redirect-form', compact('account', 'checkout'))
                ->withHeaders($this->privateHeaders());
        }

        $iframeCheckout = $this->iframeCheckoutData($order);
        abort_if($iframeCheckout === null, 404);
        $hostedCheckoutUrl = $iframeCompatibility->hostedCheckoutUrl($iframeCheckout['page_url']);

        if (! $iframeCompatibility->allowsTicketIframe($request->userAgent())) {
            return redirect()->away($hostedCheckoutUrl)->withHeaders($this->privateHeaders());
        }

        return response()
            ->view('festivals.public.order-payment', [
                'account' => $account,
                'order' => $order,
                'pageUrl' => $iframeCheckout['page_url'],
                'hostedCheckoutUrl' => $hostedCheckoutUrl,
                'iframeOrigin' => $iframeCheckout['origin'],
                'returnUrl' => $returnUrl,
                'statusUrl' => route('public.festival-orders.status', [$account->slug, $accessToken]),
            ])
            ->withHeaders([
                ...$this->privateHeaders(),
                'Content-Security-Policy' => "frame-src {$iframeCheckout['origin']}; frame-ancestors 'self'",
                'Permissions-Policy' => "payment=(self \"{$iframeCheckout['origin']}\")",
            ]);
    }

    public function orderStatus(Request $request, string $accountSlug, string $accessToken): JsonResponse
    {
        $account = $this->account($request, $accountSlug);
        $order = FestivalTicketOrder::query()
            ->whereBelongsTo($account)
            ->where('access_token_hash', hash('sha256', $accessToken))
            ->whereHas('edition', fn ($query) => $query->publiclyVisible())
            ->with('edition:id,status,cancelled_at')
            ->with(['tickets' => fn ($query) => $query
                ->where('status', FestivalTicketStatus::Valid->value)
                ->whereHas('admissionType', fn ($query) => $query->where('delivery_mode', FestivalAdmissionDeliveryMode::Venue->value))
                ->with('admissionType:id,name')
                ->orderBy('id')
                ->limit(1)])
            ->withCount([
                'tickets as valid_tickets_count' => fn ($query) => $query
                    ->where('status', FestivalTicketStatus::Valid->value)
                    ->whereHas('admissionType', fn ($query) => $query->where('delivery_mode', FestivalAdmissionDeliveryMode::Venue->value)),
            ])
            ->firstOrFail();
        $ticketsAvailable = $this->ticketsAreAvailable($order);
        $terminal = $order->status !== FestivalTicketOrderStatus::Pending;

        return response()->json([
            'status' => $order->status->value,
            'terminal' => $terminal,
            'paid' => $ticketsAvailable,
            'tickets_ready' => $ticketsAvailable && (int) $order->valid_tickets_count > 0,
            'festival_cancelled' => $order->edition->cancelled_at !== null
                || $order->edition->status === FestivalEditionStatus::Archived,
            'ticket' => $ticketsAvailable && $order->tickets->isNotEmpty() ? [
                'code' => $order->tickets->first()->code,
                'type' => $order->tickets->first()->admissionType?->name,
                'customer' => $order->tickets->first()->holder_name ?: $order->buyer_name,
            ] : null,
        ])->withHeaders($this->privateHeaders());
    }

    public function orderPdf(Request $request, string $accountSlug, string $accessToken, FestivalTicketPdf $pdf): Response
    {
        $account = $this->account($request, $accountSlug);
        $order = FestivalTicketOrder::query()
            ->whereBelongsTo($account)
            ->where('access_token_hash', hash('sha256', $accessToken))
            ->whereHas('edition', fn ($query) => $query->publiclyVisible())
            ->where('status', FestivalTicketOrderStatus::Paid->value)
            ->whereHas('edition', fn ($query) => $query
                ->whereNull('cancelled_at')
                ->where('status', '!=', FestivalEditionStatus::Archived->value))
            ->with([
                'edition',
                'tickets' => fn ($query) => $query
                    ->where('status', FestivalTicketStatus::Valid->value)
                    ->whereHas('admissionType', fn ($query) => $query->where('delivery_mode', FestivalAdmissionDeliveryMode::Venue->value))
                    ->with(['admissionType', 'orderItem', 'seat.edition']),
            ])
            ->firstOrFail();

        abort_if($order->tickets->isEmpty(), 404);

        return $pdf->render($account, $order)
            ->download('festival-tickets-'.$order->order_id.'.pdf')
            ->withHeaders($this->privateHeaders());
    }

    public function ticketQr(Request $request, string $accountSlug, string $accessToken, string $ticketCode, FestivalQrToken $qr): Response
    {
        $account = $this->account($request, $accountSlug);
        $order = FestivalTicketOrder::query()
            ->whereBelongsTo($account)
            ->where('access_token_hash', hash('sha256', $accessToken))
            ->whereHas('edition', fn ($query) => $query->publiclyVisible())
            ->where('status', FestivalTicketOrderStatus::Paid->value)
            ->whereHas('edition', fn ($query) => $query
                ->whereNull('cancelled_at')
                ->where('status', '!=', FestivalEditionStatus::Archived->value))
            ->firstOrFail();
        $ticket = $order->tickets()
            ->where('code', $ticketCode)
            ->where('status', FestivalTicketStatus::Valid->value)
            ->whereHas('admissionType', fn ($query) => $query->where('delivery_mode', FestivalAdmissionDeliveryMode::Venue->value))
            ->firstOrFail();

        return response($qr->png($ticket), 200, [
            'Content-Type' => 'image/png',
            'Content-Disposition' => 'inline; filename="'.$ticket->code.'.png"',
            ...$this->privateHeaders(),
        ]);
    }

    /**
     * @param  list<string>  $with
     */
    private function ticketOrder(Account $account, string $accessToken, array $with = []): FestivalTicketOrder
    {
        return FestivalTicketOrder::query()
            ->whereBelongsTo($account)
            ->where('access_token_hash', hash('sha256', $accessToken))
            ->whereHas('edition', fn ($query) => $query->publiclyVisible())
            ->with($with)
            ->firstOrFail();
    }

    private function ticketsAreAvailable(FestivalTicketOrder $order): bool
    {
        return $order->status === FestivalTicketOrderStatus::Paid
            && $order->edition->cancelled_at === null
            && $order->edition->status !== FestivalEditionStatus::Archived;
    }

    private function paymentIsAvailable(FestivalTicketOrder $order): bool
    {
        $paymentDeadline = $order->payment_expires_at ?? $order->expires_at;

        return $order->status === FestivalTicketOrderStatus::Pending
            && $order->edition->ticketSalesAreOpen()
            && ($paymentDeadline === null || $paymentDeadline->isFuture());
    }

    /**
     * @return array{page_url: string, origin: string}|null
     */
    private function iframeCheckoutData(FestivalTicketOrder $order): ?array
    {
        if ($order->provider !== IntegrationProvider::Monopay->value
            || data_get($order->gateway_checkout_payload, 'request.displayType') !== 'iframe') {
            return null;
        }

        $pageUrl = data_get($order->gateway_checkout_payload, 'response.pageUrl');

        if (! is_string($pageUrl)) {
            return null;
        }

        $origin = MonopayGateway::trustedIframeOrigin($pageUrl);

        return $origin ? ['page_url' => $pageUrl, 'origin' => $origin] : null;
    }

    /** @return array{type: string, url: string, method: string, fields: array<string, mixed>}|null */
    private function paymentLauncherData(FestivalTicketOrder $order): ?array
    {
        $launcher = data_get($order->gateway_checkout_payload, '_launcher');

        if (! is_array($launcher)
            || ! in_array($launcher['type'] ?? null, ['redirect', 'form', 'iframe'], true)
            || ! is_string($launcher['url'] ?? null)
            || ! str_starts_with($launcher['url'], 'https://')) {
            $iframe = $this->iframeCheckoutData($order);

            return $iframe ? ['type' => 'iframe', 'url' => $iframe['page_url'], 'method' => 'GET', 'fields' => []] : null;
        }

        return [
            'type' => $launcher['type'],
            'url' => $launcher['url'],
            'method' => in_array(strtoupper((string) ($launcher['method'] ?? 'GET')), ['GET', 'POST'], true)
                ? strtoupper((string) ($launcher['method'] ?? 'GET'))
                : 'POST',
            'fields' => is_array($launcher['fields'] ?? null) ? $launcher['fields'] : [],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function privateHeaders(): array
    {
        return [
            'Cache-Control' => 'private, no-store, max-age=0',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
        ];
    }

    private function account(Request $request, string $slug): Account
    {
        $account = $request->attributes->get('festivalAccount');
        abort_unless($account instanceof Account && $account->slug === $slug, 404);

        return $account;
    }
}
