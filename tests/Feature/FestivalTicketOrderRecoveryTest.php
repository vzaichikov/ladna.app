<?php

namespace Tests\Feature;

use App\Actions\Festivals\FestivalTicketIssuer;
use App\Actions\Festivals\FestivalTicketScanner;
use App\Actions\Festivals\RestoreFestivalTicketOrder;
use App\Enums\AccountRole;
use App\Enums\FestivalEditionPurchaseStatus;
use App\Enums\FestivalTicketOrderStatus;
use App\Enums\FestivalTicketStatus;
use App\Models\Account;
use App\Models\FestivalActivityLog;
use App\Models\FestivalAdmissionType;
use App\Models\FestivalCashEntry;
use App\Models\FestivalEdition;
use App\Models\FestivalEditionPurchase;
use App\Models\FestivalNotification;
use App\Models\FestivalPortalUser;
use App\Models\FestivalSeat;
use App\Models\FestivalSeries;
use App\Models\FestivalTariffPackage;
use App\Models\FestivalTicketOrder;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FestivalTicketOrderRecoveryTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Queue::fake();
    }

    public function test_restoration_issues_a_missing_ticket_and_preserves_payment_facts(): void
    {
        [$account, $edition, $type, $owner, $guest] = $this->festival();
        $order = $this->order($edition, $type, $guest);
        $paymentFacts = $order->only(['amount_cents', 'currency', 'paid_at', 'gateway_invoice_id', 'gateway_payment_id', 'last_callback_payload']);

        $this->actingAs($owner)->post($this->restoreUrl($order))->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(FestivalTicketOrderStatus::Paid, $order->refresh()->status);
        $this->assertNull($order->failure_reason);
        $this->assertEquals($paymentFacts, $order->only(array_keys($paymentFacts)));
        $ticket = $order->tickets()->sole();
        $this->assertSame(FestivalTicketStatus::Valid, $ticket->status);
        $this->assertSame('awaiting_confirmation', app(FestivalTicketScanner::class)->checkIn($edition, $ticket->token_encrypted, $owner, 'qr', null)['state']);
    }

    public function test_restoration_adopts_only_the_exact_manual_replacement_and_preserves_its_qr_and_check_in(): void
    {
        [$account, $edition, $type, $owner, $guest, $purchase] = $this->festival(assigned: true);
        $type->update(['inventory' => 1]);
        $purchase->package->update(['max_tickets' => 1]);
        $seat = $this->seat($edition, $type);
        $original = $this->order($edition, $type, $guest, $seat);
        $replacement = $this->replacement($edition, $type, $guest, $seat);
        $ticket = $replacement->tickets()->sole();
        $token = $ticket->token_encrypted;
        $code = $ticket->code;
        app(FestivalTicketScanner::class)->checkIn($edition, $token, $owner, 'qr', null, true);
        $checkedInAt = $ticket->refresh()->checked_in_at;
        $paymentFacts = $original->only(['amount_cents', 'paid_at', 'gateway_invoice_id', 'gateway_payment_id', 'last_callback_payload']);
        $notificationIds = FestivalNotification::query()->where('festival_edition_id', $edition->id)->pluck('id')->all();

        $this->actingAs($owner)->post($this->restoreUrl($original))->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(FestivalTicketOrderStatus::Paid, $original->refresh()->status);
        $this->assertSame(FestivalTicketOrderStatus::Cancelled, $replacement->refresh()->status);
        $this->assertSame($ticket->id, $original->tickets()->sole()->id);
        $this->assertSame(0, $replacement->tickets()->count());
        $this->assertSame(1, $replacement->items()->count());
        $this->assertSame(1, $replacement->orderSeats()->count());
        $this->assertSame($original->items()->sole()->id, $ticket->refresh()->festival_ticket_order_item_id);
        $this->assertSame($token, $ticket->token_encrypted);
        $this->assertSame($code, $ticket->code);
        $this->assertTrue($ticket->is_checked_in);
        $this->assertEquals($checkedInAt, $ticket->checked_in_at);
        $this->assertSame(1, $ticket->scans()->count());
        $this->assertEquals($paymentFacts, $original->only(array_keys($paymentFacts)));
        $this->assertSame(0, $type->refresh()->remainingQuantity());
        $this->assertSame('already_checked_in', app(FestivalTicketScanner::class)->checkIn($edition, $token, $owner, 'qr', null)['state']);
        $this->assertSame($notificationIds, FestivalNotification::query()->where('festival_edition_id', $edition->id)->pluck('id')->all());
        $restoration = FestivalActivityLog::query()->where('subject_type', $original->getMorphClass())->where('subject_id', $original->id)->where('action', 'ticket_order.restored')->sole();
        $this->assertSame($owner->id, $restoration->actor_user_id);
        $this->assertSame($replacement->id, $restoration->payload['replacement_order_id']);
        $this->assertSame('seat_reservation_expired', $restoration->payload['previous_failure_reason']);
        $reconciliation = FestivalActivityLog::query()->where('subject_type', $replacement->getMorphClass())->where('subject_id', $replacement->id)->where('action', 'ticket_order.replacement_reconciled')->sole();
        $this->assertSame($owner->id, $reconciliation->actor_user_id);
        $this->assertSame($original->id, $reconciliation->payload['paid_order_id']);
        $this->assertSame($ticket->id, $reconciliation->payload['ticket_id']);
    }

    public function test_restoration_reclaims_an_available_assigned_seat(): void
    {
        [$account, $edition, $type, $owner, $guest] = $this->festival(assigned: true);
        $seat = $this->seat($edition, $type);
        $order = $this->order($edition, $type, $guest, $seat);

        $this->actingAs($owner)->post($this->restoreUrl($order))->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(FestivalTicketOrderStatus::Paid, $order->refresh()->status);
        $ticket = $order->tickets()->sole();
        $this->assertSame($seat->id, $ticket->festival_seat_id);
        $this->assertSame('awaiting_confirmation', app(FestivalTicketScanner::class)->checkIn($edition, $ticket->token_encrypted, $owner, 'qr', null)['state']);
    }

    public function test_existing_ticket_and_repeated_submission_never_issue_duplicate_qr_codes(): void
    {
        [$account, $edition, $type, $owner, $guest] = $this->festival();
        $order = $this->order($edition, $type, $guest);
        app(FestivalTicketIssuer::class)->execute($order);
        $ticket = $order->tickets()->sole();
        $token = $ticket->token_encrypted;

        app(RestoreFestivalTicketOrder::class)->execute($order, $owner);
        $this->actingAs($owner)->postJson($this->restoreUrl($order))->assertUnprocessable();

        $this->assertSame($ticket->id, $order->tickets()->sole()->id);
        $this->assertSame($token, $ticket->refresh()->token_encrypted);
    }

    #[DataProvider('unsafeReplacementCases')]
    public function test_restoration_rejects_a_replacement_that_is_not_an_exact_unpaid_manual_match(string $case): void
    {
        [$account, $edition, $type, $owner, $guest] = $this->festival(assigned: true);
        $seat = $this->seat($edition, $type);
        $original = $this->order($edition, $type, $guest, $seat);
        $replacement = $this->replacement($edition, $type, $guest, $seat);
        match ($case) {
            'different_guest' => $replacement->update(['festival_portal_user_id' => FestivalPortalUser::factory()->guest()->for($account)->create()->id]),
            'missing_guest' => $original->update(['festival_portal_user_id' => null]),
            'paid_amount' => $replacement->update(['amount_cents' => 100]),
            'provider' => $replacement->update(['provider' => 'monopay']),
            'gateway_payment' => $replacement->update(['gateway_payment_id' => 'another-payment']),
            'gateway_status' => $replacement->update(['gateway_status' => 'success']),
            'callback_payload' => $replacement->update(['last_callback_payload' => ['status' => 'success']]),
            'item_price' => $replacement->items()->update(['unit_price_cents' => 100]),
            'cash_history' => FestivalCashEntry::factory()->create(['festival_ticket_order_id' => $replacement->id]),
            'checkout_source' => $replacement->update(['source' => 'checkout']),
            'voided_ticket' => $replacement->tickets()->update(['status' => FestivalTicketStatus::Voided->value]),
        };

        $this->actingAs($owner)->postJson($this->restoreUrl($original))->assertUnprocessable();

        $this->assertSame(FestivalTicketOrderStatus::PaidRequiresRefund, $original->refresh()->status);
        $this->assertSame(FestivalTicketOrderStatus::Paid, $replacement->refresh()->status);
        $this->assertSame(0, $original->tickets()->count());
        $this->assertSame(1, $replacement->tickets()->count());
    }

    public static function unsafeReplacementCases(): array
    {
        return array_map(fn (string $case): array => [$case], ['different_guest', 'missing_guest', 'paid_amount', 'provider', 'gateway_payment', 'gateway_status', 'callback_payload', 'item_price', 'cash_history', 'checkout_source', 'voided_ticket']);
    }

    #[DataProvider('unavailableOrderCases')]
    public function test_restoration_rejects_unpaid_refunded_or_unavailable_orders(string $case): void
    {
        [$account, $edition, $type, $owner, $guest, $purchase] = $this->festival();
        $order = $this->order($edition, $type, $guest);
        match ($case) {
            'unpaid' => $order->update(['paid_at' => null]),
            'refunded' => $order->update(['status' => FestivalTicketOrderStatus::Refunded, 'refunded_at' => now()]),
            'refund_recorded' => $order->update(['refunded_at' => now()]),
            'pending' => $order->update(['status' => FestivalTicketOrderStatus::Pending]),
            'cancelled_edition' => $edition->update(['status' => 'cancelled', 'cancelled_at' => now()]),
            'inactive_type' => $type->update(['is_active' => false]),
            'online_type' => $type->update(['delivery_mode' => 'online_stream']),
            'inventory' => $type->update(['inventory' => 0]),
            'package_quota' => $purchase->package->update(['max_tickets' => 0]),
        };
        $previousStatus = $order->refresh()->status;

        $this->actingAs($owner)->postJson($this->restoreUrl($order))->assertUnprocessable();

        $this->assertSame($previousStatus, $order->refresh()->status);
        $this->assertSame(0, $order->tickets()->count());
    }

    public static function unavailableOrderCases(): array
    {
        return array_map(fn (string $case): array => [$case], ['unpaid', 'refunded', 'refund_recorded', 'pending', 'cancelled_edition', 'inactive_type', 'online_type', 'inventory', 'package_quota']);
    }

    #[DataProvider('unavailableSeatCases')]
    public function test_restoration_rejects_blocked_or_currently_held_seats(string $case): void
    {
        [$account, $edition, $type, $owner, $guest] = $this->festival(assigned: true);
        $seat = $this->seat($edition, $type);
        $order = $this->order($edition, $type, $guest, $seat);
        $seat->update($case === 'blocked' ? ['is_blocked' => true] : ['hold_key' => hash('sha256', 'another-browser'), 'hold_expires_at' => now()->addMinutes(5)]);

        $this->actingAs($owner)->postJson($this->restoreUrl($order))->assertUnprocessable();

        $this->assertSame(FestivalTicketOrderStatus::PaidRequiresRefund, $order->refresh()->status);
        $this->assertSame(0, $order->tickets()->count());
    }

    public static function unavailableSeatCases(): array
    {
        return [['blocked'], ['held']];
    }

    public function test_restoration_rejects_the_same_seat_repeated_across_order_items(): void
    {
        [$account, $edition, $type, $owner, $guest] = $this->festival(assigned: true);
        $seat = $this->seat($edition, $type);
        $order = $this->order($edition, $type, $guest, $seat);
        $duplicateItem = $order->items()->sole()->replicate();
        $duplicateItem->save();
        $duplicateItem->orderSeats()->create(['festival_seat_id' => $seat->id]);

        $this->actingAs($owner)->postJson($this->restoreUrl($order))->assertUnprocessable();

        $this->assertSame(FestivalTicketOrderStatus::PaidRequiresRefund, $order->refresh()->status);
        $this->assertSame(0, $order->tickets()->count());
    }

    public function test_restore_route_enforces_finance_account_edition_and_feature_boundaries(): void
    {
        [$account, $edition, $type, $owner, $guest] = $this->festival();
        $order = $this->order($edition, $type, $guest);
        $staff = User::factory()->create();
        $account->users()->attach($staff->id, ['role' => AccountRole::Trainer->value, 'permissions' => []]);
        $this->actingAs($staff)->postJson($this->restoreUrl($order))->assertForbidden();

        [$otherAccount, $otherEdition, $otherType, $otherOwner, $otherGuest] = $this->festival();
        $otherAccount->addOwner($owner);
        $otherOrder = $this->order($otherEdition, $otherType, $otherGuest);
        $this->actingAs($owner)->postJson(route('dashboard.accounts.festivals.ticket-orders.restore', [$account, $edition, $otherOrder]))->assertNotFound();
        $sameAccountEdition = FestivalEdition::factory()->published()->for($edition->series)->create(['account_id' => $account->id]);
        $this->postJson(route('dashboard.accounts.festivals.ticket-orders.restore', [$account, $sameAccountEdition, $order]))->assertNotFound();
        $account->update(['enable_festivals' => false]);
        $this->postJson($this->restoreUrl($order))->assertNotFound();
        $this->assertSame(FestivalTicketOrderStatus::PaidRequiresRefund, $order->refresh()->status);
    }

    public function test_refund_pending_orders_show_the_restore_button_in_both_staff_ticket_views(): void
    {
        [$account, $edition, $type, $owner, $guest] = $this->festival();
        $order = $this->order($edition, $type, $guest);
        $url = $this->restoreUrl($order);

        $this->actingAs($owner)->get(route('dashboard.accounts.festivals.ticket-orders.index', [$account, $edition]))
            ->assertOk()->assertSee($url, false)
            ->assertSee('data-confirm-accept="'.__('app.festival_restore_paid_order').'"', false);
        $this->get(route('dashboard.accounts.festivals.tickets.sold', [$account, $edition]))
            ->assertOk()->assertSee($url, false)
            ->assertSee('data-confirm-accept="'.__('app.festival_restore_paid_order').'"', false);
        $order->update(['status' => FestivalTicketOrderStatus::Paid]);
        $this->get(route('dashboard.accounts.festivals.ticket-orders.index', [$account, $edition]))->assertOk()->assertDontSee($url, false);
    }

    /** @return array{Account, FestivalEdition, FestivalAdmissionType, User, FestivalPortalUser, FestivalEditionPurchase} */
    private function festival(bool $assigned = false): array
    {
        $account = Account::factory()->create(['enable_festivals' => true, 'default_language' => 'en']);
        $series = FestivalSeries::factory()->for($account)->create();
        $edition = FestivalEdition::factory()->published()->for($series)->create(['account_id' => $account->id, 'assigned_seating_enabled' => $assigned]);
        $owner = User::factory()->create();
        $account->addOwner($owner);
        $plan = SubscriptionPlan::factory()->create(['currency' => 'UAH']);
        $package = FestivalTariffPackage::factory()->create(['subscription_plan_id' => $plan->id, 'max_tickets' => 20]);
        $purchase = FestivalEditionPurchase::factory()->create([
            'account_id' => $account->id,
            'subscription_plan_id' => $plan->id,
            'festival_tariff_package_id' => $package->id,
            'festival_edition_id' => $edition->id,
            'status' => FestivalEditionPurchaseStatus::Redeemed,
        ]);
        $type = FestivalAdmissionType::factory()->for($edition)->create(['account_id' => $account->id, 'delivery_mode' => 'venue', 'is_assigned_seating' => $assigned, 'inventory' => 20, 'is_active' => true]);
        $guest = FestivalPortalUser::factory()->guest()->for($account)->create();

        return [$account, $edition, $type, $owner, $guest, $purchase];
    }

    private function order(FestivalEdition $edition, FestivalAdmissionType $type, FestivalPortalUser $guest, ?FestivalSeat $seat = null): FestivalTicketOrder
    {
        $order = FestivalTicketOrder::factory()->for($edition)->create([
            'account_id' => $edition->account_id,
            'festival_portal_user_id' => $guest->id,
            'status' => FestivalTicketOrderStatus::PaidRequiresRefund,
            'amount_cents' => 15000,
            'subtotal_cents' => 15000,
            'provider' => 'monopay',
            'paid_at' => now()->subHour()->startOfSecond(),
            'expires_at' => null,
            'failure_reason' => 'seat_reservation_expired',
            'gateway_invoice_id' => 'invoice-'.$guest->id,
            'gateway_payment_id' => 'payment-'.$guest->id,
            'last_callback_payload' => ['status' => 'success', 'amount' => 15000],
        ]);
        $item = $order->items()->create([
            'account_id' => $edition->account_id,
            'festival_admission_type_id' => $type->id,
            'admission_name' => $type->name,
            'price_tier' => 'regular',
            'unit_price_cents' => 15000,
            'quantity' => 1,
            'total_cents' => 15000,
            'subtotal_cents' => 15000,
            'discount_cents' => 0,
            'final_total_cents' => 15000,
        ]);
        if ($seat) {
            $item->orderSeats()->create(['festival_seat_id' => $seat->id]);
        }

        return $order;
    }

    private function replacement(FestivalEdition $edition, FestivalAdmissionType $type, FestivalPortalUser $guest, FestivalSeat $seat): FestivalTicketOrder
    {
        $order = $this->order($edition, $type, $guest, $seat);
        $order->update([
            'source' => 'manual',
            'status' => FestivalTicketOrderStatus::Paid,
            'provider' => null,
            'amount_cents' => 0,
            'subtotal_cents' => 0,
            'gateway_invoice_id' => null,
            'gateway_payment_id' => null,
            'last_callback_payload' => null,
            'failure_reason' => null,
        ]);
        $order->items()->update(['price_tier' => 'manual', 'unit_price_cents' => 0, 'total_cents' => 0, 'subtotal_cents' => 0, 'final_total_cents' => 0]);
        app(FestivalTicketIssuer::class)->execute($order);

        return $order;
    }

    private function seat(FestivalEdition $edition, FestivalAdmissionType $type): FestivalSeat
    {
        return $edition->seats()->create(['account_id' => $edition->account_id, 'festival_admission_type_id' => $type->id, 'floor_key' => 'main', 'section' => 'Stalls', 'group_kind' => 'row', 'group_label' => 'A', 'seat_number' => '1', 'x' => 1000, 'y' => 2000]);
    }

    private function restoreUrl(FestivalTicketOrder $order): string
    {
        return route('dashboard.accounts.festivals.ticket-orders.restore', [$order->account_id, $order->festival_edition_id, $order]);
    }
}
