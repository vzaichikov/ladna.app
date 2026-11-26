<?php

namespace Tests\Feature;

use App\Enums\AccountRole;
use App\Enums\FestivalStreamOverride;
use App\Enums\StudioPermission;
use App\Models\Account;
use App\Models\AccountMembership;
use App\Models\FestivalEdition;
use App\Models\FestivalOnlineStream;
use App\Models\FestivalSeries;
use App\Models\User;
use App\Support\Festivals\FestivalStreamAccessService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class FestivalStreamingPermissionsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Queue::fake();
        Http::fake();
        config([
            'services.festival_stream.api_url' => 'http://127.0.0.1:9998',
            'services.festival_stream.public_url' => 'https://stream.ladna.test',
            'services.festival_stream.obs_server' => 'rtmp://100.64.0.10:1935',
            'services.festival_stream.hls_origin_url' => 'http://127.0.0.1:8898',
            'services.festival_stream.ip_hmac_key' => 'test-ip-hmac-key',
            'services.festival_stream.internal_secret' => 'test-internal-secret',
        ]);
    }

    public function test_finance_permission_does_not_allow_any_stream_operation(): void
    {
        [$account, $edition, $stream] = $this->festival();
        $staff = $this->staff($account, StudioPermission::ManageFestivalFinance);
        $this->actingAs($staff)->get(route('dashboard.accounts.festivals.admission-types.index', [$account, $edition]))
            ->assertOk()
            ->assertDontSee(route('dashboard.accounts.festivals.online-stream.edit', [$account, $edition]), false);

        foreach (['edit' => 'GET', 'status' => 'GET', 'preview' => 'GET', 'update' => 'PUT', 'start' => 'PATCH', 'stop' => 'PATCH', 'reset-leases' => 'DELETE'] as $action => $method) {
            $this->call($method, route('dashboard.accounts.festivals.online-stream.'.$action, [$account, $edition]))
                ->assertForbidden();
        }

        $this->assertTrue($stream->fresh()->is_enabled);
        $this->expectException(ValidationException::class);
        app(FestivalStreamAccessService::class)->staffPreviewBootstrapToken($stream, $staff, '203.0.113.70');
    }

    public function test_streaming_permission_allows_navigation_and_all_stream_operations_without_finance(): void
    {
        [$account, $edition, $stream] = $this->festival();
        $staff = $this->staff($account, StudioPermission::ManageFestivalStreaming);
        $settingsUrl = route('dashboard.accounts.festivals.online-stream.edit', [$account, $edition]);
        $this->assertTrue($staff->can('view', $edition));
        $this->actingAs($staff)->get(route('dashboard.accounts.show', $account))
            ->assertOk()->assertSee(route('dashboard.accounts.festivals.index', $account), false);
        $this->get(route('dashboard.accounts.festivals.index', $account))->assertOk()->assertSee($edition->title);
        $this->get(route('dashboard.accounts.festivals.show', [$account, $edition]))
            ->assertOk()->assertSee($settingsUrl, false);
        $this->get($settingsUrl)->assertOk()
            ->assertDontSee(route('dashboard.accounts.festivals.tickets.sold', [$account, $edition]), false);

        $this->put(route('dashboard.accounts.festivals.online-stream.update', [$account, $edition]), [
            'is_enabled' => 1,
            'provider' => 'youtube',
            'youtube_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'rotate_publisher_token' => 0,
        ])->assertRedirect($settingsUrl)->assertSessionHasNoErrors();
        $this->assertSame('dQw4w9WgXcQ', $stream->fresh()->youtube_video_id);
        $this->from($settingsUrl)->patch(route('dashboard.accounts.festivals.online-stream.start', [$account, $edition]))
            ->assertRedirect($settingsUrl)->assertSessionHasNoErrors();
        $this->assertSame(FestivalStreamOverride::Open, $stream->fresh()->playback_override);
        $this->getJson(route('dashboard.accounts.festivals.online-stream.status', [$account, $edition]))
            ->assertOk()->assertJsonPath('playback_open', true);
        $this->get(route('dashboard.accounts.festivals.online-stream.preview', [$account, $edition]))
            ->assertRedirectContains('https://stream.ladna.test/festival-stream/bootstrap?token=');
        $this->delete(route('dashboard.accounts.festivals.online-stream.reset-leases', [$account, $edition]))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->patch(route('dashboard.accounts.festivals.online-stream.stop', [$account, $edition]))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(FestivalStreamOverride::Closed, $stream->fresh()->playback_override);
        $this->assertFalse($staff->can('manageFestivalFinance', $account));
        $this->assertSame(AccountRole::Trainer, $account->membershipFor($staff)->role);
    }

    public function test_streaming_permission_does_not_allow_finance_or_ticket_sales_configuration(): void
    {
        [$account, $edition] = $this->festival();
        $this->actingAs($this->staff($account, StudioPermission::ManageFestivalStreaming));

        foreach (['admission-types.index', 'ticket-orders.index', 'tickets.sold', 'settings.fees'] as $route) {
            $this->get(route('dashboard.accounts.festivals.'.$route, [$account, $edition]))->assertForbidden();
        }
        $this->post(route('dashboard.accounts.festivals.admission-types.store', [$account, $edition]), [])->assertForbidden();
        $this->post(route('dashboard.accounts.festivals.charge-definitions.store', [$account, $edition]), [])->assertForbidden();
    }

    public function test_stream_preview_credentials_are_revoked_when_only_finance_permission_remains(): void
    {
        [$account, $edition, $stream] = $this->festival();
        $staff = $this->staff($account, StudioPermission::ManageFestivalStreaming);
        $access = app(FestivalStreamAccessService::class);
        $bootstrap = $access->staffPreviewBootstrapToken($stream, $staff, '203.0.113.70');
        $viewer = $access->consumeBootstrapCredential($bootstrap, '203.0.113.70');
        $cookie = $access->viewerCredentialCookie($viewer, '203.0.113.70');
        $this->assertTrue($access->authorizeViewerCredential($cookie, $stream->path, '203.0.113.70')->isStaffPreview);

        $account->membershipFor($staff)->update(['permissions' => [StudioPermission::ManageFestivalFinance->value]]);
        $this->actingAs($staff)->get(route('dashboard.accounts.festivals.online-stream.preview', [$account, $edition]))->assertForbidden();
        foreach (['bootstrap' => $bootstrap, 'viewer' => $cookie] as $type => $credential) {
            try {
                if ($type === 'bootstrap') {
                    $access->consumeBootstrapCredential($credential, '203.0.113.70');
                } else {
                    $access->authorizeViewerCredential($credential, $stream->path, '203.0.113.70');
                }
                $this->fail('Revoked streaming credentials remained valid.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('stream', $exception->errors());
            }
        }
    }

    public function test_event_festival_staff_can_preview_without_finance_until_the_edition_expires(): void
    {
        [$account, $edition, $stream] = $this->festival();
        $membership = AccountMembership::factory()->for($account)->create(['role' => AccountRole::EventFestivalStaff, 'permissions' => []]);
        $staff = $membership->user;
        $this->assertFalse($staff->can('manageFestivalFinance', $account));
        $response = $this->actingAs($staff)->get(route('dashboard.accounts.festivals.online-stream.preview', [$account, $edition]))
            ->assertRedirectContains('https://stream.ladna.test/festival-stream/bootstrap?token=');
        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        $access = app(FestivalStreamAccessService::class);
        $viewer = $access->consumeBootstrapCredential($query['token'], '127.0.0.1');
        $cookie = $access->viewerCredentialCookie($viewer, '127.0.0.1');
        $this->assertTrue($viewer->isStaffPreview);

        $edition->update(['ends_at' => now()->subDays(2)]);
        $this->get(route('dashboard.accounts.festivals.online-stream.preview', [$account, $edition]))->assertForbidden();
        $this->expectException(ValidationException::class);
        $access->authorizeViewerCredential($cookie, $stream->path, '127.0.0.1');
    }

    public function test_streaming_permission_is_account_scoped_and_requires_festival_capability(): void
    {
        [$account, $edition] = $this->festival();
        [$otherAccount, $otherEdition] = $this->festival();
        $this->actingAs($this->staff($account, StudioPermission::ManageFestivalStreaming));
        $this->get(route('dashboard.accounts.festivals.online-stream.edit', [$otherAccount, $otherEdition]))->assertForbidden();
        $this->get(route('dashboard.accounts.festivals.online-stream.edit', [$account, $otherEdition]))->assertNotFound();
        $account->update(['enable_festivals' => false]);
        $this->get(route('dashboard.accounts.festivals.online-stream.edit', [$account, $edition]))->assertNotFound();
    }

    public function test_streaming_requires_an_explicit_grant_for_default_staff_roles_but_not_owners(): void
    {
        [$account] = $this->festival();
        foreach ([AccountRole::Admin, AccountRole::Manager, AccountRole::Trainer, AccountRole::Receptionist] as $role) {
            $membership = AccountMembership::factory()->for($account)->create(['role' => $role, 'permissions' => null]);
            $this->assertFalse($membership->user->can('manageFestivalStreaming', $account));
        }

        $owner = User::factory()->create();
        $account->addOwner($owner);
        $this->assertTrue($owner->can('manageFestivalStreaming', $account));
    }

    /** @return array{Account, FestivalEdition, FestivalOnlineStream} */
    private function festival(): array
    {
        $account = Account::factory()->create(['enable_festivals' => true]);
        $edition = FestivalEdition::factory()->for(FestivalSeries::factory()->for($account))->published()->create(['account_id' => $account->id]);
        $stream = FestivalOnlineStream::factory()->for($edition, 'edition')->create(['account_id' => $account->id, 'is_enabled' => true]);

        return [$account, $edition, $stream];
    }

    private function staff(Account $account, StudioPermission $permission): User
    {
        return AccountMembership::factory()->for($account)->create([
            'role' => AccountRole::Trainer,
            'permissions' => [$permission->value],
        ])->user;
    }
}
