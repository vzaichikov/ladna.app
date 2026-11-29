<?php

namespace Tests\Feature;

use App\Enums\AccountRole;
use App\Enums\FestivalAdmissionDeliveryMode;
use App\Enums\FestivalTicketOrderStatus;
use App\Enums\FestivalTicketStatus;
use App\Enums\StudioPermission;
use App\Models\Account;
use App\Models\AccountMembership;
use App\Models\FestivalEdition;
use App\Models\FestivalOnlineStream;
use App\Models\FestivalSeries;
use App\Models\FestivalStreamEntitlement;
use App\Models\FestivalStreamIpLease;
use App\Models\User;
use App\Support\Festivals\FestivalStreamAccessService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class FestivalTicketStreamConnectionsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Queue::fake();
        config([
            'services.festival_stream.public_url' => 'https://stream.ladna.test',
            'services.festival_stream.ip_hmac_key' => 'test-ip-hmac-key',
            'services.festival_stream.internal_secret' => 'test-internal-secret',
            'services.festival_stream.max_ip_leases' => 5,
        ]);
    }

    public function test_only_successful_viewer_authorization_records_connection_and_updates_at_most_every_thirty_seconds(): void
    {
        [, , $stream, , $entitlement] = $this->festival();
        $this->travelTo(now()->startOfSecond());
        $access = app(FestivalStreamAccessService::class);
        $access->consumeBootstrapToken($access->bootstrapToken($entitlement), '203.0.113.15');
        $ticket = $entitlement->ticket;
        $this->assertNull($ticket->fresh()->last_stream_connected_at);
        $cookie = $access->viewerCookie($entitlement, '203.0.113.15');
        try {
            $access->authorizeViewerCookie($cookie, $stream->path, '203.0.113.16');
            $this->fail('Wrong-IP authorization was accepted.');
        } catch (ValidationException) {
            $this->assertNull($ticket->fresh()->last_stream_connected_at);
        }

        $access->authorizeViewerCookie($cookie, $stream->path, '203.0.113.15');
        $firstConnectedAt = $ticket->fresh()->last_stream_connected_at;
        $this->assertTrue($firstConnectedAt->equalTo(now()));
        $this->travel(10)->seconds();
        $access->authorizeViewerCookie($cookie, $stream->path, '203.0.113.15');
        $this->assertTrue($ticket->fresh()->last_stream_connected_at->equalTo($firstConnectedAt));
        $this->travel(21)->seconds();
        $access->authorizeViewerCookie($cookie, $stream->path, '203.0.113.15');
        $lastConnectedAt = $ticket->fresh()->last_stream_connected_at;
        $this->assertTrue($lastConnectedAt->equalTo(now()));
        $entitlement->leases()->delete();
        try {
            $access->authorizeViewerCookie($cookie, $stream->path, '203.0.113.15');
            $this->fail('A deleted lease was accepted.');
        } catch (ValidationException) {
            $this->assertTrue($ticket->fresh()->last_stream_connected_at->equalTo($lastConnectedAt));
        }
        $entitlement->delete();
        $this->assertTrue($ticket->fresh()->last_stream_connected_at->equalTo($lastConnectedAt));
    }

    public function test_reset_only_releases_the_target_ticket_and_preserves_connection_evidence_and_payment(): void
    {
        [$account, $edition, $stream, $owner, $entitlement] = $this->festival();
        $otherEntitlement = FestivalStreamEntitlement::factory()->create(['festival_online_stream_id' => $stream->id]);
        FestivalStreamIpLease::factory()->count(2)->create(['festival_stream_entitlement_id' => $otherEntitlement->id, 'account_id' => $otherEntitlement->account_id]);
        $access = app(FestivalStreamAccessService::class);
        $access->acquireLease($entitlement, $entitlement->portalUser, '203.0.113.20');
        $cookie = $access->viewerCookie($entitlement, '203.0.113.20');
        $access->authorizeViewerCookie($cookie, $stream->path, '203.0.113.20');
        $ticket = $entitlement->ticket->fresh();
        $timestamp = $ticket->last_stream_connected_at;
        $order = $ticket->order;
        $returnUrl = route('dashboard.accounts.festivals.tickets.sold', [$account, $edition, 'view' => 'list', 'q' => $ticket->code]);

        $this->actingAs($owner)->from($returnUrl)->delete($this->resetUrl($entitlement))
            ->assertRedirect($returnUrl)
            ->assertSessionHas('status', __('app.festival_ticket_stream_connections_reset', ['code' => $ticket->code]));
        $this->assertSame(0, $entitlement->leases()->count());
        $this->assertSame(2, $otherEntitlement->leases()->count());
        $this->assertModelExists($entitlement);
        $this->assertTrue($ticket->fresh()->last_stream_connected_at->equalTo($timestamp));
        $this->assertSame(FestivalTicketStatus::Valid, $ticket->fresh()->status);
        $this->assertSame(FestivalTicketOrderStatus::Paid, $order->fresh()->status);
        $this->assertSame($order->amount_cents, $order->fresh()->amount_cents);
        $this->delete($this->resetUrl($entitlement))->assertRedirect();
        $this->expectException(ValidationException::class);
        $access->authorizeViewerCookie($cookie, $stream->path, '203.0.113.20');
    }

    public function test_reset_requires_both_finance_and_streaming_permissions(): void
    {
        [$account, , , , $entitlement] = $this->festival();
        FestivalStreamIpLease::factory()->create(['festival_stream_entitlement_id' => $entitlement->id, 'account_id' => $entitlement->account_id]);
        foreach ([[StudioPermission::ManageFestivalFinance], [StudioPermission::ManageFestivalStreaming], []] as $permissions) {
            $this->actingAs($this->staff($account, $permissions))->delete($this->resetUrl($entitlement))->assertForbidden();
            $this->assertSame(1, $entitlement->leases()->count());
        }
        $this->actingAs($this->staff($account, [StudioPermission::ManageFestivalFinance, StudioPermission::ManageFestivalStreaming]))
            ->delete($this->resetUrl($entitlement))->assertRedirect();
        $this->assertSame(0, $entitlement->leases()->count());
    }

    public function test_reset_rejects_other_accounts_editions_and_disabled_festival_capability(): void
    {
        [$account, $edition, , $owner, $entitlement] = $this->festival();
        [$otherAccount, $otherEdition, , , $otherEntitlement] = $this->festival();
        $otherAccount->addOwner($owner);
        FestivalStreamIpLease::factory()->create(['festival_stream_entitlement_id' => $entitlement->id, 'account_id' => $entitlement->account_id]);
        $sameAccountEdition = FestivalEdition::factory()->published()->for($edition->series)->create(['account_id' => $account->id]);
        $this->actingAs($owner);
        $this->delete(route('dashboard.accounts.festivals.tickets.stream-leases.destroy', [$account, $edition, $otherEntitlement->ticket]))->assertNotFound();
        $this->delete(route('dashboard.accounts.festivals.tickets.stream-leases.destroy', [$account, $sameAccountEdition, $entitlement->ticket]))->assertNotFound();
        $this->delete(route('dashboard.accounts.festivals.tickets.stream-leases.destroy', [$account, $otherEdition, $otherEntitlement->ticket]))->assertNotFound();
        $account->update(['enable_festivals' => false]);
        $this->delete($this->resetUrl($entitlement))->assertNotFound();
        $this->assertSame(1, $entitlement->leases()->count());
    }

    public function test_reset_rejects_venue_tickets_and_mismatched_or_missing_entitlements(): void
    {
        [$account, , , $owner, $entitlement] = $this->festival();
        [$otherAccount, , $otherStream] = $this->festival();
        FestivalStreamIpLease::factory()->create(['festival_stream_entitlement_id' => $entitlement->id, 'account_id' => $entitlement->account_id]);
        $this->actingAs($owner);
        $entitlement->ticket->admissionType->update(['delivery_mode' => FestivalAdmissionDeliveryMode::Venue]);
        $this->delete($this->resetUrl($entitlement))->assertNotFound();
        $entitlement->ticket->admissionType->update(['delivery_mode' => FestivalAdmissionDeliveryMode::OnlineStream]);
        $entitlement->update(['account_id' => $otherAccount->id]);
        $this->delete($this->resetUrl($entitlement))->assertNotFound();
        $this->assertSame(1, $entitlement->leases()->count());
        $originalStreamId = $entitlement->festival_online_stream_id;
        $entitlement->update(['account_id' => $account->id, 'festival_online_stream_id' => $otherStream->id]);
        $this->delete($this->resetUrl($entitlement))->assertNotFound();
        $this->assertSame(1, $entitlement->leases()->count());
        $entitlement->update(['festival_online_stream_id' => $originalStreamId]);
        $url = $this->resetUrl($entitlement);
        $entitlement->delete();
        $this->delete($url)->assertNotFound();
    }

    public function test_sold_list_only_shows_online_connection_details_and_excludes_expired_leases(): void
    {
        [$account, $edition, $stream, $owner, $entitlement] = $this->festival();
        $unconnectedEntitlement = FestivalStreamEntitlement::factory()->create(['festival_online_stream_id' => $stream->id]);
        $venueEntitlement = FestivalStreamEntitlement::factory()->create(['festival_online_stream_id' => $stream->id]);
        $venueTicket = $venueEntitlement->ticket;
        $venueTicket->admissionType->update(['delivery_mode' => FestivalAdmissionDeliveryMode::Venue]);
        $venueEntitlement->delete();
        FestivalStreamIpLease::factory()->count(2)->create(['festival_stream_entitlement_id' => $entitlement->id, 'account_id' => $entitlement->account_id]);
        FestivalStreamIpLease::factory()->create(['festival_stream_entitlement_id' => $entitlement->id, 'account_id' => $entitlement->account_id, 'expires_at' => now()->subSecond()]);
        $ticket = $entitlement->ticket;
        $ticket->forceFill(['last_stream_connected_at' => now()->subMinute()])->save();
        $url = route('dashboard.accounts.festivals.tickets.sold', [$account, $edition, 'view' => 'list']);
        $response = $this->actingAs($owner)->get($url)->assertOk()
            ->assertSee('data-festival-ticket-stream="'.$ticket->id.'"', false)
            ->assertDontSee('data-festival-ticket-stream="'.$venueTicket->id.'"', false)
            ->assertSee(__('app.festival_ticket_stream_active_count', ['count' => 2, 'limit' => 5]))
            ->assertSee($this->resetUrl($entitlement), false);
        $response->assertSee('data-festival-ticket-stream="'.$unconnectedEntitlement->festival_ticket_id.'"', false)->assertSee(__('app.festival_ticket_stream_not_recorded'));
        $this->assertSame(5, $response->viewData('streamConnectionLimit'));
        $listedTicket = $response->viewData('tickets')->firstWhere('id', $ticket->id);
        $this->assertTrue($listedTicket->relationLoaded('streamEntitlement'));
        $this->assertSame(2, $listedTicket->streamEntitlement->active_leases_count);
        $this->actingAs($this->staff($account, [StudioPermission::ManageFestivalFinance]))->get($url)
            ->assertOk()->assertSee('data-festival-ticket-stream="'.$ticket->id.'"', false)
            ->assertDontSee('data-festival-ticket-stream-reset', false);
        $this->actingAs($this->staff($account, [StudioPermission::ManageFestivalStreaming]))->get($url)->assertForbidden();
    }

    /** @return array{Account, FestivalEdition, FestivalOnlineStream, User, FestivalStreamEntitlement} */
    private function festival(): array
    {
        $account = Account::factory()->create(['enable_festivals' => true]);
        $edition = FestivalEdition::factory()->published()->for(FestivalSeries::factory()->for($account))->create(['account_id' => $account->id]);
        $stream = FestivalOnlineStream::factory()->enabled()->youtube()->for($edition, 'edition')->create(['account_id' => $account->id]);
        $owner = User::factory()->create();
        $account->addOwner($owner);
        $entitlement = FestivalStreamEntitlement::factory()->create(['festival_online_stream_id' => $stream->id]);

        return [$account, $edition, $stream, $owner, $entitlement];
    }

    /** @param list<StudioPermission> $permissions */
    private function staff(Account $account, array $permissions): User
    {
        return AccountMembership::factory()->for($account)->create([
            'role' => AccountRole::Trainer,
            'permissions' => array_map(fn (StudioPermission $permission): string => $permission->value, $permissions),
        ])->user;
    }

    private function resetUrl(FestivalStreamEntitlement $entitlement): string
    {
        return route('dashboard.accounts.festivals.tickets.stream-leases.destroy', [$entitlement->ticket->account_id, $entitlement->ticket->festival_edition_id, $entitlement->ticket]);
    }
}
