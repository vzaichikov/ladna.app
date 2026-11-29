<?php

namespace Tests\Feature;

use App\Actions\Festivals\CreateFestivalTicketOrder;
use App\Actions\Festivals\FestivalTicketIssuer;
use App\Actions\Festivals\ResolveFestivalGuest;
use App\Enums\AccountStatus;
use App\Enums\FestivalAdmissionDeliveryMode;
use App\Enums\FestivalStreamOverride;
use App\Enums\FestivalStreamProvider;
use App\Enums\FestivalTicketOrderStatus;
use App\Enums\FestivalTicketStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Account;
use App\Models\AccountSubscription;
use App\Models\FestivalAdmissionType;
use App\Models\FestivalEdition;
use App\Models\FestivalOnlineStream;
use App\Models\FestivalPortalUser;
use App\Models\FestivalSeries;
use App\Models\FestivalStreamEntitlement;
use App\Models\FestivalTicketOrder;
use App\Models\IntegrationSetting;
use App\Models\User;
use App\Support\Festivals\FestivalMediaMtxGateway;
use App\Support\Festivals\FestivalPaymentService;
use App\Support\Festivals\FestivalPromoCodePricing;
use App\Support\Festivals\FestivalSeatReservations;
use App\Support\Festivals\FestivalStreamAccessService;
use App\Support\Festivals\FestivalTelegramIdentityLinker;
use App\Support\Payments\PaymentCallbackResult;
use App\Support\Payments\PaymentCallbackStatus;
use App\Support\Payments\PaymentGatewayRegistry;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FestivalOnlineStreamingTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Queue::fake();
        config([
            'services.festival_stream.api_url' => 'http://127.0.0.1:9998',
            'services.festival_stream.public_url' => 'https://stream.ladna.test',
            'services.festival_stream.obs_server' => 'rtmp://100.64.0.10:1935',
            'services.festival_stream.hls_origin_url' => 'http://127.0.0.1:8898',
            'services.festival_stream.ip_hmac_key' => 'test-ip-hmac-key',
            'services.festival_stream.internal_secret' => 'test-internal-secret',
        ]);
    }

    public function test_stream_configuration_is_created_disabled_and_online_types_require_explicit_enablement(): void
    {
        [$account, $edition, $owner] = $this->festival();
        $streamUrl = route('dashboard.accounts.festivals.online-stream.update', [$account, $edition]);

        $this->actingAs($owner)->put($streamUrl, $this->streamPayload(['is_enabled' => 1]))
            ->assertSessionHasNoErrors();
        $stream = $edition->onlineStream()->firstOrFail();
        $this->assertFalse($stream->is_enabled);
        $this->assertSame(FestivalStreamProvider::MediaMtx, $stream->provider);
        $this->assertSame(FestivalStreamOverride::Closed, $stream->playback_override);
        $this->assertNull($stream->opens_at);
        $this->assertNull($stream->closes_at);

        $createTypeUrl = route('dashboard.accounts.festivals.admission-types.store', [$account, $edition]);
        $this->actingAs($owner)->from($createTypeUrl)->post($createTypeUrl, $this->admissionPayload())
            ->assertSessionHasErrors('delivery_mode');

        $this->actingAs($owner)->put($streamUrl, $this->streamPayload(['is_enabled' => 1]))
            ->assertSessionHasNoErrors();
        $this->assertTrue($stream->refresh()->is_enabled);
        $this->actingAs($owner)->post($createTypeUrl, $this->admissionPayload())
            ->assertSessionHasNoErrors();

        $type = $edition->admissionTypes()->where('delivery_mode', FestivalAdmissionDeliveryMode::OnlineStream->value)->sole();
        $this->assertSame($stream->id, $type->festival_online_stream_id);
        $this->assertSame(1, $type->max_per_order);
    }

    public function test_stream_cannot_be_enabled_until_the_dedicated_infrastructure_is_configured(): void
    {
        [$account, $edition, $owner] = $this->festival();
        $streamUrl = route('dashboard.accounts.festivals.online-stream.update', [$account, $edition]);

        $this->actingAs($owner)->put($streamUrl, $this->streamPayload())
            ->assertSessionHasNoErrors();
        config(['services.festival_stream.api_url' => '']);
        $this->actingAs($owner)->from($streamUrl)->put($streamUrl, $this->streamPayload(['is_enabled' => 1]))
            ->assertSessionHasErrors('is_enabled');

        $this->assertFalse($edition->onlineStream()->firstOrFail()->is_enabled);
    }

    public function test_disabled_or_missing_stream_hides_online_products_and_rejects_direct_checkout(): void
    {
        [$account, $edition] = $this->festival();
        $guest = FestivalPortalUser::factory()->guest()->for($account)->create();
        $withoutStream = FestivalAdmissionType::factory()->for($edition)->create([
            'account_id' => $account->id,
            'delivery_mode' => FestivalAdmissionDeliveryMode::OnlineStream,
            'festival_online_stream_id' => null,
        ]);
        $this->assertFalse($edition->admissionTypes()->availableForSale()->whereKey($withoutStream)->exists());

        $stream = FestivalOnlineStream::factory()->for($edition, 'edition')->create(['account_id' => $account->id]);
        $type = FestivalAdmissionType::factory()->online($stream)->create();
        $this->assertFalse($edition->admissionTypes()->availableForSale()->whereKey($type)->exists());

        $this->expectException(ValidationException::class);
        $this->createOrderAction($account)->execute($edition, $this->orderInput($type), $guest);
    }

    public function test_online_checkout_requires_one_guest_one_item_quantity_one_and_blocks_duplicates(): void
    {
        [$account, $edition] = $this->festival();
        $stream = FestivalOnlineStream::factory()->enabled()->for($edition, 'edition')->create(['account_id' => $account->id]);
        $type = FestivalAdmissionType::factory()->online($stream)->create();
        $guest = FestivalPortalUser::factory()->guest()->for($account)->create();
        $registrant = FestivalPortalUser::factory()->for($account)->create();
        $create = $this->createOrderAction($account);

        try {
            $create->execute($edition, $this->orderInput($type, 2), $guest);
            $this->fail('Online quantity two was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('items', $exception->errors());
        }
        try {
            $create->execute($edition, $this->orderInput($type), $registrant);
            $this->fail('A Registrant was accepted as the ticket cabinet owner.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('buyer_email', $exception->errors());
        }

        $order = $create->execute($edition, $this->orderInput($type), $guest);
        $this->assertSame($guest->id, $order->festival_portal_user_id);
        $this->expectException(ValidationException::class);
        $create->execute($edition, $this->orderInput($type), $guest);
    }

    public function test_online_ticket_issuance_and_late_conflict_callback_are_atomic(): void
    {
        [$account, $edition] = $this->festival();
        $stream = FestivalOnlineStream::factory()->enabled()->for($edition, 'edition')->create(['account_id' => $account->id]);
        $type = FestivalAdmissionType::factory()->online($stream)->create(['inventory' => 10]);
        $guest = FestivalPortalUser::factory()->guest()->for($account)->create();
        [$paidOrder, $entitlement] = $this->issuedOnlineOrder($stream, $type, $guest);

        $this->assertSame($guest->id, $entitlement->festival_portal_user_id);
        $this->assertSame($paidOrder->tickets()->sole()->id, $entitlement->festival_ticket_id);

        $late = FestivalTicketOrder::factory()->for($edition)->create([
            'account_id' => $account->id,
            'festival_portal_user_id' => $guest->id,
            'provider' => 'monopay',
            'amount_cents' => $type->price_cents,
            'expires_at' => now()->subMinute(),
        ]);
        $this->addOrderItem($late, $type);
        app(FestivalPaymentService::class)->completeOrder($late, new PaymentCallbackResult(
            orderId: $late->order_id,
            status: PaymentCallbackStatus::Paid,
            amountCents: $late->amount_cents,
            currency: $late->currency,
        ));

        $this->assertSame(FestivalTicketOrderStatus::PaidRequiresRefund, $late->refresh()->status);
        $this->assertSame('online_access_conflict', $late->failure_reason);
        $this->assertSame(0, $late->tickets()->count());
    }

    public function test_refund_required_late_payment_does_not_invalidate_the_current_pending_purchase(): void
    {
        [$account, $edition] = $this->festival();
        $stream = FestivalOnlineStream::factory()->enabled()->for($edition, 'edition')->create(['account_id' => $account->id]);
        $type = FestivalAdmissionType::factory()->online($stream)->create(['inventory' => 10]);
        $guest = FestivalPortalUser::factory()->guest()->for($account)->create();
        $late = FestivalTicketOrder::factory()->for($edition)->create([
            'account_id' => $account->id,
            'festival_portal_user_id' => $guest->id,
            'provider' => 'monopay',
            'amount_cents' => $type->price_cents,
            'expires_at' => now()->subMinute(),
        ]);
        $this->addOrderItem($late, $type);
        $current = FestivalTicketOrder::factory()->for($edition)->create([
            'account_id' => $account->id,
            'festival_portal_user_id' => $guest->id,
            'provider' => 'monopay',
            'amount_cents' => $type->price_cents,
            'expires_at' => now()->addMinutes(20),
        ]);
        $this->addOrderItem($current, $type);
        $callback = fn (FestivalTicketOrder $order): PaymentCallbackResult => new PaymentCallbackResult(
            orderId: $order->order_id,
            status: PaymentCallbackStatus::Paid,
            amountCents: $order->amount_cents,
            currency: $order->currency,
        );

        app(FestivalPaymentService::class)->completeOrder($late, $callback($late));
        $this->assertSame(FestivalTicketOrderStatus::PaidRequiresRefund, $late->refresh()->status);
        app(FestivalPaymentService::class)->completeOrder($current, $callback($current));

        $this->assertSame(FestivalTicketOrderStatus::Paid, $current->refresh()->status);
        $this->assertNotNull($current->tickets()->sole()->streamEntitlement);
    }

    public function test_staff_cannot_disable_stream_with_active_online_orders_but_can_stop_playback(): void
    {
        [$account, $edition, $owner] = $this->festival();
        $stream = FestivalOnlineStream::factory()->enabled()->for($edition, 'edition')->create(['account_id' => $account->id]);
        $type = FestivalAdmissionType::factory()->online($stream)->create();
        $guest = FestivalPortalUser::factory()->guest()->for($account)->create();
        $this->createOrderAction($account)->execute($edition, $this->orderInput($type), $guest);
        $url = route('dashboard.accounts.festivals.online-stream.update', [$account, $edition]);

        $this->actingAs($owner)->from($url)->put($url, $this->streamPayload(['is_enabled' => 0]))
            ->assertSessionHasErrors('is_enabled');
        $this->assertTrue($stream->refresh()->is_enabled);

        $this->actingAs($owner)
            ->from($url)
            ->patch(route('dashboard.accounts.festivals.online-stream.stop', [$account, $edition]))
            ->assertRedirect($url)
            ->assertSessionHasNoErrors();
        $this->assertSame(FestivalStreamOverride::Closed, $stream->refresh()->playback_override);
        $this->assertTrue($stream->is_enabled);
    }

    public function test_authorized_staff_manually_start_and_stop_playback_with_tenant_and_enablement_guards(): void
    {
        [$account, $edition, $owner] = $this->festival();
        $stream = FestivalOnlineStream::factory()->for($edition, 'edition')->create([
            'account_id' => $account->id,
            'opens_at' => now()->subHour(),
            'closes_at' => now()->addHour(),
            'playback_override' => FestivalStreamOverride::Automatic,
        ]);
        $settingsUrl = route('dashboard.accounts.festivals.online-stream.edit', [$account, $edition]);
        $startUrl = route('dashboard.accounts.festivals.online-stream.start', [$account, $edition]);
        $stopUrl = route('dashboard.accounts.festivals.online-stream.stop', [$account, $edition]);

        $this->assertFalse($stream->isOpen());
        $this->actingAs($owner)->from($settingsUrl)->patch($startUrl)
            ->assertRedirect($settingsUrl)
            ->assertSessionHasErrors('stream');

        $stream->update(['is_enabled' => true]);
        $this->actingAs($owner)->from($settingsUrl)->patch($startUrl)
            ->assertRedirect($settingsUrl)
            ->assertSessionHas('status', __('app.festival_stream_started'));
        $this->assertSame(FestivalStreamOverride::Open, $stream->refresh()->playback_override);
        $this->assertTrue($stream->isOpen());
        $this->assertNull($stream->opens_at);
        $this->assertNull($stream->closes_at);

        $this->actingAs($owner)->from($settingsUrl)->patch($stopUrl)
            ->assertRedirect($settingsUrl)
            ->assertSessionHas('status', __('app.festival_stream_stopped'));
        $this->assertSame(FestivalStreamOverride::Closed, $stream->refresh()->playback_override);
        $this->assertFalse($stream->isOpen());

        $staff = User::factory()->create();
        $account->users()->attach($staff, ['role' => 'manager']);
        $this->actingAs($staff)->patch($startUrl)->assertForbidden();

        $otherAccount = Account::factory()->create(['enable_festivals' => true]);
        $otherAccount->addOwner($owner);
        $this->actingAs($owner)
            ->patch(route('dashboard.accounts.festivals.online-stream.start', [$otherAccount, $edition]))
            ->assertNotFound();
    }

    public function test_staff_must_close_online_ticket_sales_before_disabling_streaming(): void
    {
        [$account, $edition, $owner] = $this->festival();
        $stream = FestivalOnlineStream::factory()->enabled()->for($edition, 'edition')->create(['account_id' => $account->id]);
        $type = FestivalAdmissionType::factory()->online($stream)->create();
        $url = route('dashboard.accounts.festivals.online-stream.update', [$account, $edition]);

        $this->actingAs($owner)->from($url)->put($url, $this->streamPayload(['is_enabled' => 0]))
            ->assertSessionHasErrors('is_enabled');
        $type->update(['is_active' => false]);
        $this->actingAs($owner)->put($url, $this->streamPayload(['is_enabled' => 0]))
            ->assertSessionHasNoErrors();

        $this->assertFalse($stream->refresh()->is_enabled);
        $this->assertSame(FestivalStreamOverride::Closed, $stream->playback_override);
    }

    public function test_authorized_staff_can_preview_the_real_stream_without_a_ticket_schedule_or_ip_limit(): void
    {
        [$account, $edition, $owner] = $this->festival();
        $stream = FestivalOnlineStream::factory()->enabled()->for($edition, 'edition')->create([
            'account_id' => $account->id,
            'opens_at' => now()->addDay(),
            'closes_at' => now()->addDays(2),
            'playback_override' => FestivalStreamOverride::Closed,
        ]);
        $previewUrl = route('dashboard.accounts.festivals.online-stream.preview', [$account, $edition]);

        $response = $this->actingAs($owner)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.70'])
            ->get($previewUrl)
            ->assertRedirectContains('https://stream.ladna.test/festival-stream/bootstrap?token=');
        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);
        $access = app(FestivalStreamAccessService::class);
        $viewer = $access->consumeBootstrapCredential((string) ($query['token'] ?? ''), '203.0.113.70');

        $this->assertTrue($viewer->isStaffPreview);
        $this->assertTrue($viewer->account->is($account));
        $this->assertTrue($viewer->stream->is($stream));
        $this->assertNull($viewer->entitlement);
        $this->assertSame(0, FestivalStreamEntitlement::query()->whereBelongsTo($stream, 'stream')->count());
        $this->assertDatabaseCount('festival_stream_ip_leases', 0);

        $cookie = $access->viewerCredentialCookie($viewer, '203.0.113.70');
        $this->assertTrue($access->authorizeViewerCredential($cookie, $stream->path, '198.51.100.90')->isStaffPreview);
        $cookieName = $access->viewerCookieName($stream->path);
        $gatewayHeaders = [
            'X-Festival-Stream-Secret' => 'test-internal-secret',
            'X-Festival-Stream-Path' => $stream->path,
            'X-Original-Client-IP' => '198.51.100.90',
        ];
        $this->withCookie($cookieName, $cookie)
            ->withHeaders($gatewayHeaders)
            ->get(route('internal.festival-stream.authorize'))
            ->assertNoContent();
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.90'])
            ->withCookie($cookieName, $cookie)
            ->get(route('festival.stream.player', $stream->path))
            ->assertOk()
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'self' ".rtrim((string) config('app.url'), '/'))
            ->assertViewHas('isStaffPreview', true)
            ->assertViewHas('isEmbed', true)
            ->assertSee('data-festival-stream-staff-preview', false)
            ->assertSee('h-dvh', false)
            ->assertDontSee(__('app.festival_stream_preview_player_help'))
            ->assertDontSee($edition->title);

        foreach ([$cookie.'forged', $cookie] as $index => $invalidCookie) {
            try {
                $access->authorizeViewerCredential($invalidCookie, $index === 0 ? $stream->path : 'wrong-path', '198.51.100.90');
                $this->fail('Invalid staff preview credentials were accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('stream', $exception->errors());
            }
        }
    }

    public function test_staff_preview_requires_streaming_permission_and_is_revoked_when_access_or_stream_is_disabled(): void
    {
        [$account, $edition, $owner] = $this->festival();
        $stream = FestivalOnlineStream::factory()->enabled()->for($edition, 'edition')->create(['account_id' => $account->id]);
        $staff = User::factory()->create();
        $account->users()->attach($staff, ['role' => 'manager']);
        $previewUrl = route('dashboard.accounts.festivals.online-stream.preview', [$account, $edition]);

        $this->actingAs($staff)->get($previewUrl)->assertForbidden();
        $otherAccount = Account::factory()->create(['enable_festivals' => true]);
        $otherAccount->addOwner($owner);
        $this->actingAs($owner)
            ->get(route('dashboard.accounts.festivals.online-stream.preview', [$otherAccount, $edition]))
            ->assertNotFound();

        $access = app(FestivalStreamAccessService::class);
        $viewer = $access->consumeBootstrapCredential(
            $access->staffPreviewBootstrapToken($stream, $owner, '203.0.113.71'),
            '203.0.113.71',
        );
        $cookie = $access->viewerCredentialCookie($viewer, '203.0.113.71');
        $account->memberships()->whereBelongsTo($owner)->delete();
        $this->assertStaffPreviewDenied($access, $cookie, $stream->path);

        $account->addOwner($owner);
        $stream->update(['is_enabled' => false]);
        $this->actingAs($owner)->get($previewUrl)->assertStatus(409);
        $this->assertStaffPreviewDenied($access, $cookie, $stream->path);

        $stream->update(['is_enabled' => true]);
        $account->update(['status' => AccountStatus::Suspended]);
        $this->assertStaffPreviewDenied($access, $cookie, $stream->path);
    }

    public function test_stream_panel_shows_obs_setup_help_and_only_enables_preview_for_an_enabled_stream(): void
    {
        [$account, $edition, $owner] = $this->festival();
        $stream = FestivalOnlineStream::factory()->for($edition, 'edition')->create(['account_id' => $account->id]);
        Http::fake([
            'http://127.0.0.1:9998/v3/paths/get/*' => Http::response([], 404),
        ]);
        $url = route('dashboard.accounts.festivals.online-stream.edit', [$account, $edition]);
        $previewUrl = route('dashboard.accounts.festivals.online-stream.preview', [$account, $edition]);
        $statusUrl = route('dashboard.accounts.festivals.online-stream.status', [$account, $edition]);

        $this->actingAs($owner)->get($url)
            ->assertOk()
            ->assertSee('data-festival-stream-configuration', false)
            ->assertSee('data-festival-stream-status', false)
            ->assertSee($statusUrl, false)
            ->assertSee(__('app.festival_stream_obs_quick_setup'))
            ->assertSee(__('app.festival_stream_provider_mediamtx'))
            ->assertSee(__('app.festival_stream_provider_youtube'))
            ->assertSee('name="provider"', false)
            ->assertSee('name="youtube_url"', false)
            ->assertSee(__('app.festival_stream_youtube_warning_title'))
            ->assertSee('1920x1080')
            ->assertSee('6000')
            ->assertSee('12–16')
            ->assertSee(route('help.show', 'festival-online-streaming').'#help-section-festival-online-streaming-online-streaming', false)
            ->assertSee(__('app.festival_stream_start'))
            ->assertSee(__('app.festival_stream_stop'))
            ->assertDontSee('name="opens_at"', false)
            ->assertDontSee('name="closes_at"', false)
            ->assertDontSee('name="playback_override"', false)
            ->assertDontSee('data-festival-stream-staff-preview', false)
            ->assertDontSee('data-festival-stream-staff-preview-tab', false);

        $stream->update(['is_enabled' => true]);
        $this->actingAs($owner)->get($url)
            ->assertOk()
            ->assertSee($url.'?tab=preview', false)
            ->assertDontSee(__('app.festival_stream_preview_copy'));
        $this->actingAs($owner)->get($url.'?tab=preview')
            ->assertOk()
            ->assertViewHas('activeStreamTab', 'preview')
            ->assertSee('data-festival-stream-staff-preview-tab', false)
            ->assertSee('<iframe', false)
            ->assertSee('allow="autoplay; fullscreen"', false)
            ->assertSee('scrolling="no"', false)
            ->assertSee($previewUrl, false);
    }

    public function test_authorized_staff_can_poll_live_mediamtx_status_without_exposing_other_paths_or_accounts(): void
    {
        [$account, $edition, $owner] = $this->festival();
        $stream = FestivalOnlineStream::factory()->enabled()->for($edition, 'edition')->create(['account_id' => $account->id]);
        $staff = User::factory()->create();
        $account->users()->attach($staff, ['role' => 'manager']);
        Http::fake([
            'http://127.0.0.1:9998/v3/paths/get/*' => Http::response([
                'online' => true,
                'onlineTime' => '2026-08-14T12:00:00Z',
                'tracks2' => [['codec' => 'H264'], ['codec' => 'MPEG4Audio']],
            ]),
            'http://127.0.0.1:9998/v3/hlssessions/list*' => Http::response([
                'items' => [
                    ['path' => $stream->path, 'isCDN' => false],
                    ['path' => $stream->path, 'isCDN' => false],
                    ['path' => $stream->path, 'isCDN' => true],
                    ['path' => 'another-festival', 'isCDN' => false],
                ],
            ]),
        ]);
        $url = route('dashboard.accounts.festivals.online-stream.status', [$account, $edition]);

        $this->actingAs($owner)->getJson($url)
            ->assertOk()
            ->assertJson([
                'server_online' => true,
                'publisher_online' => true,
                'readers' => 2,
                'connected_at' => '2026-08-14T12:00:00Z',
                'tracks' => ['H264', 'MPEG4Audio'],
            ])
            ->assertJsonStructure(['checked_at']);
        $this->actingAs($staff)->getJson($url)->assertForbidden();

        $otherAccount = Account::factory()->create(['enable_festivals' => true]);
        $otherAccount->addOwner($owner);
        $this->actingAs($owner)
            ->getJson(route('dashboard.accounts.festivals.online-stream.status', [$otherAccount, $edition]))
            ->assertNotFound();
        Http::assertSentCount(2);
    }

    public function test_refund_revokes_entitlement_and_allows_a_legitimate_repurchase(): void
    {
        [$account, $edition, $owner] = $this->festival();
        $stream = FestivalOnlineStream::factory()->enabled()->for($edition, 'edition')->create(['account_id' => $account->id]);
        $type = FestivalAdmissionType::factory()->online($stream)->create();
        $guest = FestivalPortalUser::factory()->guest()->for($account)->create();
        [$order, $entitlement] = $this->issuedOnlineOrder($stream, $type, $guest);
        $ticket = $entitlement->ticket;

        $this->actingAs($owner)->post(route('dashboard.accounts.festivals.ticket-orders.refund', [$account, $edition, $order]), [
            'reason' => 'External gateway refund completed.',
        ])->assertSessionHasNoErrors();

        $this->assertSame(FestivalTicketOrderStatus::Refunded, $order->refresh()->status);
        $this->assertSame(FestivalTicketStatus::Refunded, $ticket->refresh()->status);
        $this->assertDatabaseMissing('festival_stream_entitlements', ['id' => $entitlement->id]);
        $replacement = $this->createOrderAction($account)->execute($edition, $this->orderInput($type), $guest);
        $this->assertSame(FestivalTicketOrderStatus::Pending, $replacement->status);
    }

    public function test_voided_online_ticket_revokes_entitlement_and_allows_a_legitimate_repurchase(): void
    {
        [$account, $edition, $owner] = $this->festival();
        $stream = FestivalOnlineStream::factory()->enabled()->for($edition, 'edition')->create(['account_id' => $account->id]);
        $type = FestivalAdmissionType::factory()->online($stream)->create();
        $guest = FestivalPortalUser::factory()->guest()->for($account)->create();
        [, $entitlement] = $this->issuedOnlineOrder($stream, $type, $guest);
        $ticket = $entitlement->ticket;

        $this->actingAs($owner)->post(route('dashboard.accounts.festivals.tickets.void', [$account, $edition, $ticket]), [
            'reason' => 'Access invalidated by the organizer.',
        ])->assertSessionHasNoErrors();

        $this->assertSame(FestivalTicketStatus::Voided, $ticket->refresh()->status);
        $this->assertDatabaseMissing('festival_stream_entitlements', ['id' => $entitlement->id]);
        $replacement = $this->createOrderAction($account)->execute($edition, $this->orderInput($type), $guest);
        $this->assertSame(FestivalTicketOrderStatus::Pending, $replacement->status);
    }

    public function test_five_ip_leases_are_normalized_idempotent_expiring_and_never_store_raw_ips(): void
    {
        [$account, $edition, $owner] = $this->festival();
        $stream = FestivalOnlineStream::factory()->enabled()->for($edition, 'edition')->create(['account_id' => $account->id]);
        $type = FestivalAdmissionType::factory()->online($stream)->create();
        $guest = FestivalPortalUser::factory()->guest()->for($account)->create();
        [, $entitlement] = $this->issuedOnlineOrder($stream, $type, $guest);
        $access = app(FestivalStreamAccessService::class);

        $access->acquireLease($entitlement, $guest, '203.0.113.10');
        $access->acquireLease($entitlement, $guest, '::ffff:203.0.113.10');
        $access->acquireLease($entitlement, $guest, '2001:db8::1');
        $access->acquireLease($entitlement, $guest, '198.51.100.20');
        $access->acquireLease($entitlement, $guest, '198.51.100.21');
        $access->acquireLease($entitlement, $guest, '198.51.100.22');
        $this->assertSame(5, $entitlement->leases()->count());
        $this->assertFalse(DB::table('festival_stream_ip_leases')->pluck('ip_hash')->contains('203.0.113.10'));

        try {
            $access->acquireLease($entitlement, $guest, '192.0.2.30');
            $this->fail('A sixth active public IP was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('stream', $exception->errors());
        }

        $entitlement->leases()->oldest('id')->firstOrFail()->update(['expires_at' => now()->subSecond()]);
        $access->acquireLease($entitlement, $guest, '192.0.2.30');
        $this->assertSame(5, $entitlement->leases()->count());

        $this->actingAs($owner)->delete(route('dashboard.accounts.festivals.online-stream.reset-leases', [$account, $edition]))
            ->assertSessionHasNoErrors();
        $this->assertSame(0, $entitlement->leases()->count());
    }

    #[DataProvider('streamProviders')]
    public function test_paid_ticket_bootstrap_accepts_network_family_changes_and_binds_viewer_to_stream_ip(FestivalStreamProvider $provider): void
    {
        [$account, $edition] = $this->festival();
        $stream = FestivalOnlineStream::factory()->enabled()->youtube()->for($edition, 'edition')->create([
            'account_id' => $account->id,
            'provider' => $provider,
        ]);
        $type = FestivalAdmissionType::factory()->online($stream)->create();
        $guest = FestivalPortalUser::factory()->guest()->for($account)->create();
        [$order, $entitlement] = $this->issuedOnlineOrder($stream, $type, $guest);
        $watch = $this->withServerVariables(['REMOTE_ADDR' => '2001:db8::15'])
            ->get(route('public.festival-orders.stream.watch', [$account->slug, $order->access_token_encrypted, $entitlement]))
            ->assertRedirect();
        parse_str(parse_url($watch->headers->get('Location'), PHP_URL_QUERY), $query);
        $bootstrapUrl = route('festival.stream.bootstrap', ['token' => $query['token']]);
        $access = app(FestivalStreamAccessService::class);
        $cookieName = $access->viewerCookieName($stream->path);
        $bootstrap = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.15'])
            ->get($bootstrapUrl)->assertRedirect('/festival-stream/watch/'.$stream->path);
        $this->assertSame(1, $entitlement->leases()->count());
        $this->withCookie($cookieName, $bootstrap->getCookie($cookieName)->getValue())
            ->get(route('festival.stream.player', $stream->path))->assertOk();
        $this->get(route('festival.stream.heartbeat', $stream->path))->assertNoContent();
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8::15'])
            ->get(route('festival.stream.player', $stream->path))->assertForbidden();

        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8::16'])->get($bootstrapUrl)->assertRedirect();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.17'])->get($bootstrapUrl)->assertRedirect();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.18'])->get($bootstrapUrl)->assertRedirect();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.19'])->get($bootstrapUrl)->assertRedirect();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.20'])->get($bootstrapUrl)->assertForbidden();
        $this->assertSame(5, $entitlement->leases()->count());
        $this->travel(31)->seconds();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.15'])->get($bootstrapUrl)->assertForbidden();
        $this->travelBack();
        $entitlement->ticket->update(['status' => FestivalTicketStatus::Voided]);
        $this->get($bootstrapUrl)->assertForbidden();
    }

    #[DataProvider('streamProviders')]
    public function test_paid_viewer_can_reconnect_after_network_change_and_idle_lease_without_bypassing_revocation(FestivalStreamProvider $provider): void
    {
        [$account, $edition] = $this->festival();
        $stream = FestivalOnlineStream::factory()->enabled()->youtube()->for($edition, 'edition')->create([
            'account_id' => $account->id,
            'provider' => $provider,
        ]);
        $type = FestivalAdmissionType::factory()->online($stream)->create();
        $guest = FestivalPortalUser::factory()->guest()->for($account)->create();
        [$order, $entitlement] = $this->issuedOnlineOrder($stream, $type, $guest);
        $access = app(FestivalStreamAccessService::class);
        $watchUrl = route('public.festival-orders.stream.watch', [$account->slug, $order->access_token_encrypted, $entitlement]);
        $cookieName = $access->viewerCookieName($stream->path);
        $playerUrl = route('festival.stream.player', $stream->path);
        $heartbeatUrl = route('festival.stream.heartbeat', $stream->path);

        foreach (['203.0.113.20', '203.0.113.21', '203.0.113.21'] as $index => $ip) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip]);
            if ($index === 2) {
                $this->travel(3)->minutes();
            }
            if ($index > 0) {
                $this->get($heartbeatUrl)->assertForbidden();
            }
            $watch = $this->get($watchUrl)->assertRedirect();
            parse_str(parse_url($watch->headers->get('Location'), PHP_URL_QUERY), $query);
            $bootstrap = $this->get(route('festival.stream.bootstrap', ['token' => $query['token']]))->assertRedirect();
            $this->withCookie($cookieName, $bootstrap->getCookie($cookieName)->getValue());
            $this->get($playerUrl)->assertOk()
                ->assertSee('data-refresh-url="'.$watchUrl.'"', false)
                ->assertSee('data-festival-stream-reconnect', false);
            $this->get($heartbeatUrl)->assertNoContent();
        }

        $entitlement->ticket->update(['status' => FestivalTicketStatus::Voided]);
        $this->get($heartbeatUrl)->assertForbidden();
        $this->get($watchUrl)->assertNotFound();
        $this->travelBack();
    }

    public function test_viewer_tokens_reject_forgery_wrong_ip_path_closed_window_and_disabled_stream(): void
    {
        [$account, $edition] = $this->festival();
        $stream = FestivalOnlineStream::factory()->enabled()->for($edition, 'edition')->create(['account_id' => $account->id]);
        $type = FestivalAdmissionType::factory()->online($stream)->create();
        $guest = FestivalPortalUser::factory()->guest()->for($account)->create();
        [, $entitlement] = $this->issuedOnlineOrder($stream, $type, $guest);
        $access = app(FestivalStreamAccessService::class);
        $access->acquireLease($entitlement, $guest, '203.0.113.40');
        $cookie = $access->viewerCookie($entitlement, '203.0.113.40');
        $cookieName = $access->viewerCookieName($stream->path);
        $this->assertStringStartsWith('ladna_festival_stream_', $cookieName);
        $this->assertTrue($access->authorizeViewerCookie($cookie, $stream->path, '203.0.113.40')->is($entitlement));
        $gatewayHeaders = [
            'X-Festival-Stream-Secret' => 'test-internal-secret',
            'X-Festival-Stream-Path' => $stream->path,
            'X-Original-Client-IP' => '203.0.113.40',
        ];
        $this->withCookie($cookieName, $cookie)
            ->withHeaders($gatewayHeaders)
            ->get(route('internal.festival-stream.authorize'))
            ->assertNoContent();
        $this->withCookie($cookieName, $cookie.'forged')
            ->withHeaders($gatewayHeaders)
            ->get(route('internal.festival-stream.authorize'))
            ->assertForbidden();
        $this->get(route('festival.stream.bootstrap', ['token' => 'forged']))->assertForbidden();

        foreach ([
            fn () => $access->authorizeViewerCookie($cookie.'forged', $stream->path, '203.0.113.40'),
            fn () => $access->authorizeViewerCookie($cookie, $stream->path, '203.0.113.41'),
            fn () => $access->authorizeViewerCookie($cookie, 'wrong-path', '203.0.113.40'),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('Invalid viewer credentials were accepted.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        config(['services.festival_stream.session_seconds' => 1]);
        $expiredCookie = $access->viewerCookie($entitlement, '203.0.113.40');
        $this->travel(2)->seconds();
        try {
            $access->authorizeViewerCookie($expiredCookie, $stream->path, '203.0.113.40');
            $this->fail('An expired viewer cookie was accepted.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        } finally {
            $this->travelBack();
        }

        $stream->update(['playback_override' => FestivalStreamOverride::Closed]);
        $this->expectException(ValidationException::class);
        $access->authorizeViewerCookie($cookie, $stream->path, '203.0.113.40');
    }

    public function test_valid_ip_bound_cookie_renders_the_stream_player_with_its_account_context(): void
    {
        [$account, $edition] = $this->festival();
        $stream = FestivalOnlineStream::factory()->enabled()->for($edition, 'edition')->create(['account_id' => $account->id]);
        $type = FestivalAdmissionType::factory()->online($stream)->create();
        $guest = FestivalPortalUser::factory()->guest()->for($account)->create();
        [, $entitlement] = $this->issuedOnlineOrder($stream, $type, $guest);
        $access = app(FestivalStreamAccessService::class);
        $access->acquireLease($entitlement, $guest, '203.0.113.40');
        $cookie = $access->viewerCookie($entitlement, '203.0.113.40');

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.40'])
            ->withCookie($access->viewerCookieName($stream->path), $cookie)
            ->get(route('festival.stream.player', $stream->path))
            ->assertOk()
            ->assertViewIs('festivals.portal.stream-player')
            ->assertViewHas('account', fn (Account $viewAccount): bool => $viewAccount->is($account))
            ->assertViewHas('stream', fn (FestivalOnlineStream $viewStream): bool => $viewStream->is($stream))
            ->assertViewHas('isEmbed', false)
            ->assertSee($edition->title)
            ->assertSee($account->name)
            ->assertSee(rtrim((string) config('app.url'), '/').'/'.$account->slug, false)
            ->assertSee('https://stream.ladna.test/hls/'.$stream->path.'/index.m3u8', false)
            ->assertSee('https://stream.ladna.test/festival-stream/heartbeat/'.$stream->path, false)
            ->assertDontSee('rel="manifest"', false)
            ->assertDontSee('data-app-update', false)
            ->assertDontSee('data-customer-footer-legal-links', false)
            ->assertDontSee('data-customer-footer-locale-switcher', false);
    }

    #[DataProvider('streamProviders')]
    public function test_paid_viewers_can_wait_before_playback_and_follow_manual_start_and_stop(FestivalStreamProvider $provider): void
    {
        $this->travelTo(Carbon::parse('2026-11-27 16:00:00', 'UTC'));
        [$account, $edition] = $this->festival();
        $edition->update(['starts_at' => now()->addDays(2)]);
        $edition->media()->create([
            'account_id' => $account->id,
            'kind' => 'image',
            'external_url' => 'https://example.test/festival-cover.jpg',
            'is_cover' => true,
        ]);
        $stream = FestivalOnlineStream::factory()->enabled()->youtube()->for($edition, 'edition')->create([
            'account_id' => $account->id,
            'provider' => $provider,
            'playback_override' => FestivalStreamOverride::Closed,
        ]);
        $type = FestivalAdmissionType::factory()->online($stream)->create();
        $guest = FestivalPortalUser::factory()->guest()->for($account)->create();
        [$order, $entitlement] = $this->issuedOnlineOrder($stream, $type, $guest);
        $access = app(FestivalStreamAccessService::class);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.40']);

        $watch = $this->get(route('public.festival-orders.stream.watch', [$account->slug, $order->access_token_encrypted, $entitlement]));
        $this->assertStringStartsWith('https://stream.ladna.test/festival-stream/bootstrap?token=', $watch->headers->get('Location'));
        parse_str(parse_url($watch->headers->get('Location'), PHP_URL_QUERY), $query);
        $cookieName = $access->viewerCookieName($stream->path);
        $bootstrap = $this->get(route('festival.stream.bootstrap', ['token' => $query['token']]))
            ->assertRedirect('/festival-stream/watch/'.$stream->path)
            ->assertCookie($cookieName);
        $this->withCookie($cookieName, $bootstrap->getCookie($cookieName)->getValue());
        $playerUrl = route('festival.stream.player', $stream->path);
        $heartbeatUrl = route('festival.stream.heartbeat', $stream->path);

        $this->get($playerUrl)->assertOk()
            ->assertSee('data-festival-stream-waiting', false)
            ->assertSee('https://example.test/festival-cover.jpg', false)
            ->assertSee('data-festival-stream-countdown', false)
            ->assertSee('2026-11-29T18:00:00+02:00', false)
            ->assertSee('href="'.route('public.festival-orders.stream.watch', [$account->slug, $order->access_token_encrypted, $entitlement]).'"', false)
            ->assertDontSee('<iframe', false)
            ->assertDontSee('<video', false)
            ->assertDontSee($stream->youtube_video_id, false)
            ->assertDontSee('/hls/', false);
        $this->get($heartbeatUrl)->assertNoContent()->assertHeader('X-Festival-Stream-Open', '0');
        $this->withHeaders([
            'X-Festival-Stream-Secret' => 'test-internal-secret',
            'X-Festival-Stream-Path' => $stream->path,
            'X-Original-Client-IP' => '203.0.113.40',
        ])->get(route('internal.festival-stream.authorize'))->assertForbidden();

        $stream->update(['playback_override' => FestivalStreamOverride::Open]);
        $this->get($heartbeatUrl)->assertNoContent()->assertHeader('X-Festival-Stream-Open', '1');
        $live = $this->get($playerUrl)->assertOk()
            ->assertDontSee('data-festival-stream-waiting', false)
            ->assertSee('data-festival-stream-player', false)
            ->assertDontSee(__('app.festival_stream_youtube_sharing_limit'));
        if ($provider === FestivalStreamProvider::YouTube) {
            $live->assertSee('allowfullscreen', false)
                ->assertSee('allow="autoplay; encrypted-media; picture-in-picture; fullscreen"', false);
        } else {
            $live->assertSee('controls autoplay playsinline', false);
        }

        $stream->update(['playback_override' => FestivalStreamOverride::Closed]);
        $this->get($heartbeatUrl)->assertNoContent()->assertHeader('X-Festival-Stream-Open', '0');
        $waiting = $this->get($playerUrl)->assertOk()->assertSee('data-festival-stream-waiting', false)->assertDontSee('<iframe', false)->assertDontSee('<video', false);
        $this->travel(9)->hours();
        $this->get($heartbeatUrl)->assertForbidden();
        $refresh = $this->get($waiting->viewData('refreshUrl'));
        $this->assertStringStartsWith('https://stream.ladna.test/festival-stream/bootstrap?token=', $refresh->headers->get('Location'));
        parse_str(parse_url($refresh->headers->get('Location'), PHP_URL_QUERY), $refreshQuery);
        $this->get(route('festival.stream.bootstrap', ['token' => $refreshQuery['token']]))
            ->assertRedirect('/festival-stream/watch/'.$stream->path)->assertCookie($cookieName);
    }

    /** @return array<string, array{FestivalStreamProvider}> */
    public static function streamProviders(): array
    {
        return [
            'YouTube' => [FestivalStreamProvider::YouTube],
            'MediaMTX' => [FestivalStreamProvider::MediaMtx],
        ];
    }

    public function test_waiting_page_after_scheduled_start_has_no_countdown_or_inactive_hero(): void
    {
        [$account, $edition] = $this->festival();
        $edition->update(['starts_at' => now()->subHour()]);
        $edition->media()->create([
            'account_id' => $account->id,
            'kind' => 'image',
            'external_url' => 'https://example.test/inactive-cover.jpg',
            'is_cover' => true,
            'is_active' => false,
        ]);
        $stream = FestivalOnlineStream::factory()->enabled()->youtube()->for($edition, 'edition')->create(['account_id' => $account->id]);
        $type = FestivalAdmissionType::factory()->online($stream)->create();
        $guest = FestivalPortalUser::factory()->guest()->for($account)->create();
        [, $entitlement] = $this->issuedOnlineOrder($stream, $type, $guest);
        $access = app(FestivalStreamAccessService::class);
        $access->acquireLease($entitlement, $guest, '203.0.113.40');
        $cookie = $access->viewerCookie($entitlement, '203.0.113.40');
        $stream->update(['playback_override' => FestivalStreamOverride::Automatic]);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.40'])
            ->withCookie($access->viewerCookieName($stream->path), $cookie)
            ->get(route('festival.stream.player', $stream->path))->assertOk()
            ->assertSee('data-festival-stream-waiting', false)
            ->assertDontSee('data-festival-stream-countdown ', false)
            ->assertDontSee('inactive-cover.jpg', false)
            ->assertDontSee('<iframe', false);
    }

    #[DataProvider('waitingAccessRevocations')]
    public function test_waiting_page_and_heartbeat_reject_revoked_access(string $revocation): void
    {
        [$account, $edition] = $this->festival();
        $stream = FestivalOnlineStream::factory()->enabled()->youtube()->for($edition, 'edition')->create(['account_id' => $account->id]);
        $type = FestivalAdmissionType::factory()->online($stream)->create();
        $guest = FestivalPortalUser::factory()->guest()->for($account)->create();
        [$order, $entitlement] = $this->issuedOnlineOrder($stream, $type, $guest);
        $access = app(FestivalStreamAccessService::class);
        $access->acquireLease($entitlement, $guest, '203.0.113.40');
        $cookie = $access->viewerCookie($entitlement, '203.0.113.40');
        $stream->update(['playback_override' => FestivalStreamOverride::Closed]);
        match ($revocation) {
            'private' => $edition->update(['is_private' => true]),
            'guest' => $guest->update(['is_active' => false]),
            'disabled' => $stream->update(['is_enabled' => false]),
            'capability' => $account->update(['enable_festivals' => false]),
            'ticket' => $entitlement->ticket->update(['status' => FestivalTicketStatus::Voided]),
            'refund' => $order->update(['status' => FestivalTicketOrderStatus::Refunded]),
            'lease' => $entitlement->leases()->delete(),
        };

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.40'])
            ->withCookie($access->viewerCookieName($stream->path), $cookie);
        $this->get(route('festival.stream.player', $stream->path))->assertForbidden();
        $this->get(route('festival.stream.heartbeat', $stream->path))->assertForbidden();
    }

    /** @return array<string, array{string}> */
    public static function waitingAccessRevocations(): array
    {
        return collect(['private', 'guest', 'disabled', 'capability', 'ticket', 'refund', 'lease'])
            ->mapWithKeys(fn (string $reason): array => [$reason => [$reason]])->all();
    }

    public function test_minted_viewer_access_is_revoked_with_account_capability_or_subscription(): void
    {
        [$account, $edition] = $this->festival();
        $stream = FestivalOnlineStream::factory()->enabled()->for($edition, 'edition')->create(['account_id' => $account->id]);
        $type = FestivalAdmissionType::factory()->online($stream)->create();
        $guest = FestivalPortalUser::factory()->guest()->for($account)->create();
        [, $entitlement] = $this->issuedOnlineOrder($stream, $type, $guest);
        $access = app(FestivalStreamAccessService::class);
        $access->acquireLease($entitlement, $guest, '203.0.113.40');
        $cookie = $access->viewerCookie($entitlement, '203.0.113.40');

        $account->update(['enable_festivals' => false]);
        $this->assertViewerAccessDenied($access, $cookie, $stream->path);

        $account->update(['enable_festivals' => true, 'status' => AccountStatus::Suspended]);
        $this->assertViewerAccessDenied($access, $cookie, $stream->path);

        $account->update(['status' => AccountStatus::Active]);
        AccountSubscription::factory()->for($account)->create(['status' => SubscriptionStatus::Expired]);
        $this->assertViewerAccessDenied($access, $cookie, $stream->path);
    }

    public function test_private_edition_revokes_existing_viewer_cookies_while_preserving_staff_preview(): void
    {
        [$account, $edition, $owner] = $this->festival();
        $stream = FestivalOnlineStream::factory()->enabled()->for($edition, 'edition')->create(['account_id' => $account->id]);
        $type = FestivalAdmissionType::factory()->online($stream)->create();
        $guest = FestivalPortalUser::factory()->guest()->for($account)->create();
        [, $entitlement] = $this->issuedOnlineOrder($stream, $type, $guest);
        $access = app(FestivalStreamAccessService::class);
        $access->acquireLease($entitlement, $guest, '203.0.113.40');
        $cookie = $access->viewerCookie($entitlement, '203.0.113.40');

        $edition->update(['is_private' => true]);

        $this->assertViewerAccessDenied($access, $cookie, $stream->path);
        $access->assertStaffPreviewAccessible($stream->fresh(), $owner);
        $this->assertTrue($edition->refresh()->is_private);
    }

    public function test_private_order_watch_and_release_are_exact_token_owner_and_account_scoped(): void
    {
        [$account, $edition] = $this->festival();
        $stream = FestivalOnlineStream::factory()->enabled()->for($edition, 'edition')->create(['account_id' => $account->id]);
        $type = FestivalAdmissionType::factory()->online($stream)->create(['name' => 'Private online access']);
        $guest = FestivalPortalUser::factory()->guest()->for($account)->create();
        [$order, $entitlement] = $this->issuedOnlineOrder($stream, $type, $guest);
        $this->assertSame(1, $guest->ticketOrders()->count());
        $this->assertSame(1, $guest->ticketOrders()->whereBelongsTo($account)->count());
        $watchUrl = route('public.festival-orders.stream.watch', [$account->slug, $order->access_token_encrypted, $entitlement]);
        $releaseUrl = route('public.festival-orders.stream.release', [$account->slug, $order->access_token_encrypted, $entitlement]);

        $this->get(route('public.festival-orders.show', [$account->slug, $order->access_token_encrypted]))
            ->assertOk()
            ->assertSee($watchUrl, false)
            ->assertSee($releaseUrl, false)
            ->assertSee('Private online access');
        $watch = $this->get($watchUrl)
            ->assertRedirectContains('https://stream.ladna.test/festival-stream/bootstrap?token=');
        $this->assertSame(0, $entitlement->leases()->count());
        parse_str(parse_url($watch->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->get(route('festival.stream.bootstrap', ['token' => $query['token']]))->assertRedirect();
        $this->assertSame(1, $entitlement->leases()->count());
        $this->delete($releaseUrl)
            ->assertRedirect(route('public.festival-orders.show', [$account->slug, $order->access_token_encrypted]));
        $this->assertSame(0, $entitlement->leases()->count());

        $this->get(route('public.festival-orders.stream.watch', [$account->slug, 'wrong-token', $entitlement]))->assertNotFound();

        $otherGuest = FestivalPortalUser::factory()->guest()->for($account)->create();
        [$otherOrder] = $this->issuedOnlineOrder($stream, $type, $otherGuest);
        $this->get(route('public.festival-orders.stream.watch', [$account->slug, $otherOrder->access_token_encrypted, $entitlement]))->assertNotFound();

        $otherAccount = Account::factory()->create(['enable_festivals' => true]);
        $this->get(route('public.festival-orders.stream.watch', [$otherAccount->slug, $order->access_token_encrypted, $entitlement]))->assertNotFound();
    }

    public function test_publisher_auth_and_mediamtx_status_use_the_dedicated_service_contract(): void
    {
        [$account, $edition] = $this->festival();
        $stream = FestivalOnlineStream::factory()->enabled()->for($edition, 'edition')->create(['account_id' => $account->id]);
        config(['services.festival_stream.api_url' => 'http://127.0.0.1:9998']);
        Http::fake([
            'http://127.0.0.1:9998/v3/paths/get/*' => Http::response([
                'online' => true,
                'onlineTime' => '2026-08-14T12:00:00Z',
                'tracks2' => [['codec' => 'H264'], ['codec' => 'MPEG4Audio']],
            ]),
            'http://127.0.0.1:9998/v3/hlssessions/list*' => Http::response([
                'items' => [
                    ['path' => $stream->path, 'isCDN' => false],
                    ['path' => $stream->path, 'isCDN' => false],
                ],
            ]),
        ]);

        $this->assertSame([
            'publisher_online' => true,
            'readers' => 2,
            'connected_at' => '2026-08-14T12:00:00Z',
            'tracks' => ['H264', 'MPEG4Audio'],
        ], app(FestivalMediaMtxGateway::class)->status($stream));
        $payload = [
            'action' => 'publish',
            'protocol' => 'rtmp',
            'path' => $stream->path,
            'query' => 'token='.rawurlencode($stream->publisher_token_encrypted),
        ];
        $this->withHeader('X-Festival-Stream-Secret', 'test-internal-secret')
            ->postJson(route('internal.festival-stream.publisher-authorize'), $payload)
            ->assertNoContent();
        $this->withoutHeader('X-Festival-Stream-Secret')
            ->postJson(route('internal.festival-stream.publisher-authorize', ['key' => 'test-internal-secret']), $payload)
            ->assertUnauthorized();
        $this->withHeader('X-Festival-Stream-Secret', 'wrong-secret')
            ->postJson(route('internal.festival-stream.publisher-authorize'), $payload)
            ->assertUnauthorized();
        Http::assertSentCount(2);
    }

    public function test_youtube_fallback_is_stored_as_an_id_and_can_be_enabled_without_mediamtx(): void
    {
        [$account, $edition, $owner] = $this->festival();
        $url = route('dashboard.accounts.festivals.online-stream.update', [$account, $edition]);
        config([
            'services.festival_stream.api_url' => '',
            'services.festival_stream.obs_server' => '',
            'services.festival_stream.hls_origin_url' => '',
        ]);

        $payload = $this->streamPayload([
            'provider' => FestivalStreamProvider::YouTube->value,
            'youtube_url' => 'https://youtu.be/dQw4w9WgXcQ?si=share-token',
            'is_enabled' => 1,
        ]);
        $this->actingAs($owner)->put($url, $payload)->assertSessionHasNoErrors();
        $stream = $edition->onlineStream()->firstOrFail();
        $this->assertFalse($stream->is_enabled);
        $this->assertSame(FestivalStreamProvider::YouTube, $stream->provider);
        $this->assertSame('dQw4w9WgXcQ', $stream->youtube_video_id);

        $this->actingAs($owner)->put($url, $payload)->assertSessionHasNoErrors();
        $this->assertTrue($stream->refresh()->is_enabled);
        $this->assertDatabaseMissing('festival_online_streams', ['youtube_video_id' => 'https://youtu.be/dQw4w9WgXcQ?si=share-token']);
    }

    public function test_source_switching_is_manual_and_keeps_existing_ticket_access(): void
    {
        [$account, $edition, $owner] = $this->festival();
        $stream = FestivalOnlineStream::factory()->enabled()->for($edition, 'edition')->create([
            'account_id' => $account->id,
            'youtube_video_id' => 'dQw4w9WgXcQ',
        ]);
        $type = FestivalAdmissionType::factory()->online($stream)->create();
        $guest = FestivalPortalUser::factory()->guest()->for($account)->create();
        [, $entitlement] = $this->issuedOnlineOrder($stream, $type, $guest);
        $access = app(FestivalStreamAccessService::class);
        $access->acquireLease($entitlement, $guest, '203.0.113.81');
        $cookie = $access->viewerCookie($entitlement, '203.0.113.81');
        $settingsUrl = route('dashboard.accounts.festivals.online-stream.update', [$account, $edition]);
        $youtubePayload = $this->streamPayload([
            'is_enabled' => 1,
            'provider' => FestivalStreamProvider::YouTube->value,
            'youtube_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
        ]);

        $this->actingAs($owner)->from($settingsUrl)->put($settingsUrl, $youtubePayload)
            ->assertSessionHasErrors('provider');
        $this->assertSame(FestivalStreamProvider::MediaMtx, $stream->refresh()->provider);

        $this->actingAs($owner)->patch(route('dashboard.accounts.festivals.online-stream.stop', [$account, $edition]))
            ->assertSessionHasNoErrors();
        $this->actingAs($owner)->put($settingsUrl, $youtubePayload)->assertSessionHasNoErrors();
        $this->actingAs($owner)->patch(route('dashboard.accounts.festivals.online-stream.start', [$account, $edition]))
            ->assertSessionHasNoErrors();
        $this->assertSame(FestivalStreamProvider::YouTube, $stream->refresh()->provider);
        $this->assertTrue($access->authorizeViewerCredential($cookie, $stream->path, '203.0.113.81')->entitlement?->is($entitlement));
        $this->assertDatabaseHas('festival_stream_entitlements', ['id' => $entitlement->id, 'festival_online_stream_id' => $stream->id]);

        $this->actingAs($owner)->from($settingsUrl)->put($settingsUrl, [
            ...$youtubePayload,
            'youtube_url' => 'https://youtu.be/aaaaaaaaaaa',
        ])->assertSessionHasErrors('youtube_url');
        $this->assertSame('dQw4w9WgXcQ', $stream->refresh()->youtube_video_id);

        $oldTokenHash = $stream->publisher_token_hash;
        $this->actingAs($owner)->put($settingsUrl, [
            ...$youtubePayload,
            'rotate_publisher_token' => 1,
        ])->assertSessionHasNoErrors();
        $this->assertNotSame($oldTokenHash, $stream->refresh()->publisher_token_hash);
    }

    public function test_youtube_player_uses_the_existing_authorization_wrapper_but_denies_hls_and_rtmp(): void
    {
        [$account, $edition, $owner] = $this->festival();
        $stream = FestivalOnlineStream::factory()->enabled()->youtube()->for($edition, 'edition')->create(['account_id' => $account->id]);
        $type = FestivalAdmissionType::factory()->online($stream)->create();
        $guest = FestivalPortalUser::factory()->guest()->for($account)->create();
        [, $entitlement] = $this->issuedOnlineOrder($stream, $type, $guest);
        $access = app(FestivalStreamAccessService::class);
        $access->acquireLease($entitlement, $guest, '203.0.113.82');
        $cookie = $access->viewerCookie($entitlement, '203.0.113.82');
        $cookieName = $access->viewerCookieName($stream->path);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.82'])
            ->withCookie($cookieName, $cookie)
            ->get(route('festival.stream.player', $stream->path))
            ->assertOk()
            ->assertHeader('Content-Security-Policy', "frame-src https://www.youtube-nocookie.com; frame-ancestors 'self' ".rtrim((string) config('app.url'), '/'))
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertSee('https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?autoplay=1&amp;playsinline=1&amp;rel=0&amp;controls=1&amp;fs=1', false)
            ->assertSee('data-stream-provider="youtube"', false)
            ->assertSee('sandbox="allow-scripts allow-same-origin allow-presentation"', false)
            ->assertDontSee('/hls/'.$stream->path, false)
            ->assertDontSee('https://www.youtube.com/watch', false);

        $headers = [
            'X-Festival-Stream-Secret' => 'test-internal-secret',
            'X-Festival-Stream-Path' => $stream->path,
            'X-Original-Client-IP' => '203.0.113.82',
        ];
        $this->withCookie($cookieName, $cookie)->withHeaders($headers)
            ->get(route('internal.festival-stream.authorize'))
            ->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.82'])
            ->withCookie($cookieName, $cookie)
            ->get(route('festival.stream.heartbeat', $stream->path))
            ->assertNoContent();
        $this->withHeader('X-Festival-Stream-Secret', 'test-internal-secret')
            ->postJson(route('internal.festival-stream.publisher-authorize'), [
                'action' => 'publish',
                'protocol' => 'rtmp',
                'path' => $stream->path,
                'query' => 'token='.rawurlencode($stream->publisher_token_encrypted),
            ])->assertUnauthorized();

        $viewer = $access->consumeBootstrapCredential(
            $access->staffPreviewBootstrapToken($stream, $owner, '203.0.113.83'),
            '203.0.113.83',
        );
        $staffCookie = $access->viewerCredentialCookie($viewer, '203.0.113.83');
        $this->withCookie($cookieName, $staffCookie)->withHeaders([...$headers, 'X-Original-Client-IP' => '203.0.113.83'])
            ->get(route('internal.festival-stream.authorize'))
            ->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.99'])
            ->withCookie($cookieName, $staffCookie)
            ->get(route('festival.stream.player', $stream->path))
            ->assertOk()
            ->assertSee('data-festival-stream-staff-preview', false)
            ->assertSee('data-stream-provider="youtube"', false)
            ->assertSee('h-dvh', false)
            ->assertDontSee($edition->title);
    }

    public function test_youtube_status_counts_only_current_ladna_ticket_networks_without_calling_mediamtx(): void
    {
        [$account, $edition, $owner] = $this->festival();
        $stream = FestivalOnlineStream::factory()->enabled()->youtube()->for($edition, 'edition')->create(['account_id' => $account->id]);
        $type = FestivalAdmissionType::factory()->online($stream)->create();
        $guest = FestivalPortalUser::factory()->guest()->for($account)->create();
        [, $entitlement] = $this->issuedOnlineOrder($stream, $type, $guest);
        $access = app(FestivalStreamAccessService::class);
        $access->acquireLease($entitlement, $guest, '203.0.113.84');
        $access->acquireLease($entitlement, $guest, '203.0.113.85');
        $entitlement->leases()->where('ip_hash', '!=', $entitlement->leases()->oldest('id')->value('ip_hash'))->update(['expires_at' => now()->subSecond()]);
        Http::fake();

        $this->actingAs($owner)
            ->getJson(route('dashboard.accounts.festivals.online-stream.status', [$account, $edition]))
            ->assertOk()
            ->assertJson([
                'provider' => FestivalStreamProvider::YouTube->value,
                'playback_open' => true,
                'configured' => true,
                'server_online' => false,
                'readers' => 1,
            ]);
        Http::assertNothingSent();
    }

    public function test_youtube_start_requires_a_configured_video_id(): void
    {
        [$account, $edition, $owner] = $this->festival();
        $stream = FestivalOnlineStream::factory()->create([
            'account_id' => $account->id,
            'festival_edition_id' => $edition->id,
            'provider' => FestivalStreamProvider::YouTube,
            'youtube_video_id' => null,
            'is_enabled' => true,
        ]);

        $this->actingAs($owner)
            ->patch(route('dashboard.accounts.festivals.online-stream.start', [$account, $edition]))
            ->assertSessionHasErrors('stream');
        $this->assertFalse($stream->refresh()->isOpen());
    }

    private function assertViewerAccessDenied(FestivalStreamAccessService $access, string $cookie, string $path): void
    {
        try {
            $access->authorizeViewerCookie($cookie, $path, '203.0.113.40');
            $this->fail('Viewer access remained available after the account capability was revoked.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('stream', $exception->errors());
        }
    }

    private function assertStaffPreviewDenied(FestivalStreamAccessService $access, string $cookie, string $path): void
    {
        try {
            $access->authorizeViewerCredential($cookie, $path, '198.51.100.90');
            $this->fail('Staff preview remained available after its authorization was revoked.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('stream', $exception->errors());
        }
    }

    /** @return array{Account, FestivalEdition, User} */
    private function festival(): array
    {
        $account = Account::factory()->create(['enable_festivals' => true]);
        $owner = User::factory()->create();
        $account->addOwner($owner);
        $edition = FestivalEdition::factory()->published()->for(FestivalSeries::factory()->for($account))->create([
            'account_id' => $account->id,
            'timezone' => 'Europe/Kyiv',
        ]);

        return [$account, $edition, $owner];
    }

    private function createOrderAction(Account $account): CreateFestivalTicketOrder
    {
        $setting = new IntegrationSetting(['provider' => 'monopay', 'is_enabled' => true]);
        $setting->account_id = $account->id;
        $gateways = Mockery::mock(PaymentGatewayRegistry::class);
        $gateways->shouldReceive('availableSettingsFor')->andReturn(collect([$setting]));

        return new CreateFestivalTicketOrder(
            $gateways,
            app(ResolveFestivalGuest::class),
            app(FestivalTelegramIdentityLinker::class),
            app(FestivalPromoCodePricing::class),
            app(FestivalSeatReservations::class),
            app(FestivalTicketIssuer::class),
        );
    }

    /** @return array{FestivalTicketOrder, FestivalStreamEntitlement} */
    private function issuedOnlineOrder(FestivalOnlineStream $stream, FestivalAdmissionType $type, FestivalPortalUser $guest): array
    {
        $order = FestivalTicketOrder::factory()->create([
            'account_id' => $stream->account_id,
            'festival_edition_id' => $stream->festival_edition_id,
            'festival_portal_user_id' => $guest->id,
            'status' => FestivalTicketOrderStatus::Paid,
            'paid_at' => now(),
            'expires_at' => null,
            'amount_cents' => $type->price_cents,
        ]);
        $this->addOrderItem($order, $type);
        app(FestivalTicketIssuer::class)->execute($order);

        return [$order->refresh(), $order->tickets()->sole()->streamEntitlement()->firstOrFail()];
    }

    private function addOrderItem(FestivalTicketOrder $order, FestivalAdmissionType $type): void
    {
        $order->items()->create([
            'account_id' => $order->account_id,
            'festival_admission_type_id' => $type->id,
            'admission_name' => $type->name,
            'unit_price_cents' => $type->price_cents,
            'quantity' => 1,
            'total_cents' => $type->price_cents,
        ]);
    }

    /** @return array<string, mixed> */
    private function orderInput(FestivalAdmissionType $type, int $quantity = 1): array
    {
        return [
            'buyer_name' => 'Online Guest',
            'buyer_email' => 'online@example.test',
            'buyer_phone' => '+380501112233',
            'provider' => 'monopay',
            'items' => [['admission_type_id' => $type->id, 'quantity' => $quantity]],
            'terms' => true,
        ];
    }

    /** @param array<string, mixed> $overrides */
    private function streamPayload(array $overrides = []): array
    {
        return [
            'is_enabled' => 0,
            'provider' => FestivalStreamProvider::MediaMtx->value,
            'rotate_publisher_token' => 0,
            ...$overrides,
        ];
    }

    /** @return array<string, mixed> */
    private function admissionPayload(): array
    {
        return [
            'delivery_mode' => FestivalAdmissionDeliveryMode::OnlineStream->value,
            'name' => 'Online access',
            'description' => 'Live stream access',
            'inventory' => 100,
            'price' => '300.00',
            'max_per_order' => 10,
            'is_active' => 1,
        ];
    }
}
