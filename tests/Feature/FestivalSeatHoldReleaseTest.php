<?php

namespace Tests\Feature;

use App\Enums\AccountRole;
use App\Enums\FestivalTicketOrderStatus;
use App\Enums\StudioPermission;
use App\Models\Account;
use App\Models\FestivalAdmissionType;
use App\Models\FestivalEdition;
use App\Models\FestivalSeat;
use App\Models\FestivalSeries;
use App\Models\FestivalTicketOrder;
use App\Models\IntegrationSetting;
use App\Models\User;
use App\Support\Festivals\FestivalPaymentService;
use App\Support\Festivals\FestivalSeatReservations;
use App\Support\Payments\PaymentCallbackResult;
use App\Support\Payments\PaymentCallbackStatus;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FestivalSeatHoldReleaseTest extends TestCase
{
    use DatabaseTransactions;

    public function test_staff_release_only_the_selected_prehold_and_record_the_reason(): void
    {
        [$account, $edition, $seat, $operator] = $this->venue();
        $other = $seat->replicate();
        $other->seat_number = '2';
        $other->save();
        $payload = $this->payload($account, $edition, $seat, $operator);
        $this->assertStringNotContainsString($seat->hold_key, json_encode($payload));
        $this->postJson($this->url($account, $edition, $seat), $payload)->assertOk();
        $this->assertNull($seat->refresh()->hold_key);
        $this->assertNull($seat->hold_expires_at);
        $this->assertNotNull($other->refresh()->hold_key);
        $this->assertDatabaseHas('festival_activity_logs', [
            'actor_user_id' => $operator->id, 'action' => 'seat.hold_released',
            'subject_id' => $seat->id, 'payload->reason' => 'Checkout failed.',
        ]);
        $this->postJson($this->url($account, $edition, $seat), $payload)->assertUnprocessable();
    }

    public function test_replacement_holds_paid_seats_and_blocked_seats_are_protected(): void
    {
        [$account, $edition, $seat, $operator] = $this->venue();
        $payload = $this->payload($account, $edition, $seat, $operator);
        $seat->update(['hold_key' => hash('sha256', 'replacement')]);
        $this->postJson($this->url($account, $edition, $seat), $payload)->assertUnprocessable();
        $this->assertSame(hash('sha256', 'replacement'), $seat->refresh()->hold_key);
        $payload = $this->payload($account, $edition, $seat, $operator);
        $seat->update(['is_blocked' => true]);
        $this->postJson($this->url($account, $edition, $seat), $payload)->assertUnprocessable();
        $seat->update(['is_blocked' => false]);
        $order = $this->order($edition, $seat);
        $payload = $this->payload($account, $edition, $seat, $operator);
        $order->update(['status' => 'paid', 'paid_at' => now()]);
        $this->postJson($this->url($account, $edition, $seat), $payload)->assertUnprocessable();
        $this->assertSame(FestivalTicketOrderStatus::Paid, $order->refresh()->status);
    }

    public function test_release_requires_door_access_a_reason_and_matching_scope(): void
    {
        [$account, $edition, $seat, $operator] = $this->venue();
        $payload = $this->payload($account, $edition, $seat, $operator);
        $this->postJson($this->url($account, $edition, $seat), array_replace($payload, ['reason' => ' ']))
            ->assertUnprocessable()->assertJsonValidationErrors('reason');
        $scanOnly = User::factory()->create();
        $account->users()->attach($scanOnly, ['role' => AccountRole::Trainer->value, 'permissions' => [StudioPermission::CheckInFestivalTickets->value]]);
        $this->actingAs($scanOnly)->postJson($this->url($account, $edition, $seat), $payload)->assertForbidden();
        [$otherAccount, $otherEdition, $otherSeat] = $this->venue();
        $this->actingAs($operator)->postJson($this->url($account, $edition, $otherSeat), $payload)->assertNotFound();
        $this->postJson($this->url($account, $otherEdition, $seat), $payload)->assertNotFound();
        $this->postJson($this->url($otherAccount, $otherEdition, $otherSeat), $payload)->assertForbidden();
        $this->assertNotNull($seat->refresh()->hold_key);
    }

    public function test_unstarted_order_can_be_cancelled_but_payment_creation_is_protected(): void
    {
        [$account, $edition, $seat, $operator] = $this->venue();
        $order = $this->order($edition, $seat);
        $payload = $this->payload($account, $edition, $seat, $operator);
        $order->update(['payment_expires_at' => now()->addMinutes(30)]);
        $this->postJson($this->url($account, $edition, $seat), $payload)->assertUnprocessable();
        $payload = $this->payload($account, $edition, $seat, $operator);
        $this->postJson($this->url($account, $edition, $seat), $payload)->assertUnprocessable();
        $this->assertSame(FestivalTicketOrderStatus::Pending, $order->refresh()->status);
        $order->update(['payment_expires_at' => null]);
        $payload = $this->payload($account, $edition, $seat, $operator);
        $this->postJson($this->url($account, $edition, $seat), $payload)->assertOk();
        $this->assertSame(FestivalTicketOrderStatus::Cancelled, $order->refresh()->status);
        $this->assertSame(1, $order->orderSeats()->count());
        $late = app(FestivalPaymentService::class)->completeOrder($order, new PaymentCallbackResult(
            $order->order_id, PaymentCallbackStatus::Paid, amountCents: $order->amount_cents, currency: $order->currency,
        ));
        $this->assertSame(FestivalTicketOrderStatus::PaidRequiresRefund, $late->status);
        $this->assertSame(0, $late->tickets()->count());
    }

    #[DataProvider('bankStates')]
    public function test_bank_status_is_checked_before_release(string $bankStatus, string $expectedStatus, bool $released): void
    {
        [$account, $edition, $seat, $operator] = $this->venue();
        $order = $this->order($edition, $seat, true);
        $this->fakeBank($order, $bankStatus);
        $response = $this->postJson($this->url($account, $edition, $seat), $this->payload($account, $edition, $seat, $operator));
        $released ? $response->assertOk() : $response->assertUnprocessable();
        $this->assertSame($expectedStatus, $order->refresh()->status->value);
        $this->assertSame(! $released, app(FestivalSeatReservations::class)->live($edition)->whereKey($seat->id)->exists());
        $this->assertSame($bankStatus === 'success' ? 1 : 0, $order->tickets()->count());
        $this->assertSame(1, $order->orderSeats()->count());
    }

    public static function bankStates(): array
    {
        return [
            ['failure', 'failed', true], ['expired', 'expired', true],
            ['processing', 'pending', false], ['created', 'pending', false], ['success', 'paid', false],
        ];
    }

    public function test_bank_error_and_mismatched_invoice_do_not_release_inventory(): void
    {
        [$account, $edition, $seat, $operator] = $this->venue();
        $order = $this->order($edition, $seat, true);
        $payload = $this->payload($account, $edition, $seat, $operator);
        Http::fake(['api.monobank.ua/*' => Http::response([], 503)]);
        $this->postJson($this->url($account, $edition, $seat), $payload)->assertUnprocessable();
        $this->fakeBank($order, 'failure', ['invoiceId' => 'wrong-invoice']);
        $this->postJson($this->url($account, $edition, $seat), $payload)->assertUnprocessable();
        $this->assertSame(FestivalTicketOrderStatus::Pending, $order->refresh()->status);
        $this->assertTrue(app(FestivalSeatReservations::class)->live($edition)->whereKey($seat->id)->exists());
    }

    public function test_checkout_created_after_the_screen_was_opened_cannot_be_cancelled_with_the_old_token(): void
    {
        [$account, $edition, $seat, $operator] = $this->venue();
        $payload = $this->payload($account, $edition, $seat, $operator);
        $order = $this->order($edition, $seat);
        $this->postJson($this->url($account, $edition, $seat), $payload)->assertUnprocessable();
        $this->assertSame(FestivalTicketOrderStatus::Pending, $order->refresh()->status);
    }

    public function test_a_paid_callback_during_the_bank_check_cannot_be_overwritten_by_failure(): void
    {
        [$account, $edition, $seat, $operator] = $this->venue();
        $order = $this->order($edition, $seat, true);
        $payload = $this->payload($account, $edition, $seat, $operator);
        Http::fake(['api.monobank.ua/*' => function () use ($order) {
            app(FestivalPaymentService::class)->completeOrder($order, new PaymentCallbackResult(
                $order->order_id, PaymentCallbackStatus::Paid, amountCents: $order->amount_cents, currency: $order->currency,
            ));

            return Http::response([
                'invoiceId' => $order->gateway_invoice_id, 'reference' => $order->order_id,
                'amount' => $order->amount_cents, 'ccy' => 980, 'status' => 'failure',
            ]);
        }]);
        $this->postJson($this->url($account, $edition, $seat), $payload)->assertUnprocessable();
        $this->assertSame(FestivalTicketOrderStatus::Paid, $order->refresh()->status);
        $this->assertSame(1, $order->tickets()->count());
    }

    public function test_unknown_gateway_or_missing_bank_integration_cannot_release_an_invoice(): void
    {
        [$account, $edition, $seat, $operator] = $this->venue();
        $order = $this->order($edition, $seat, true);
        $payload = $this->payload($account, $edition, $seat, $operator);
        $order->update(['provider' => 'wayforpay']);
        $this->postJson($this->url($account, $edition, $seat), $payload)->assertUnprocessable();
        $order->update(['provider' => 'monopay']);
        IntegrationSetting::forAccount($account)->where('provider', 'monopay')->update(['is_enabled' => false]);
        $this->postJson($this->url($account, $edition, $seat), $payload)->assertUnprocessable();
        $this->assertSame(FestivalTicketOrderStatus::Pending, $order->refresh()->status);
    }

    private function venue(): array
    {
        Queue::fake();
        Http::preventStrayRequests();
        $account = Account::factory()->create(['enable_festivals' => true, 'default_currency' => 'UAH']);
        $series = FestivalSeries::factory()->for($account)->create();
        $edition = FestivalEdition::factory()->published()->for($series)->create([
            'account_id' => $account->id, 'assigned_seating_enabled' => true,
            'seating_floors' => [['id' => 'main', 'label' => 'Main', 'width' => 900, 'height' => 600]],
        ]);
        $type = FestivalAdmissionType::factory()->for($edition)->create([
            'account_id' => $account->id, 'is_assigned_seating' => true, 'price_cents' => 10000, 'inventory' => 20,
        ]);
        $seat = $edition->seats()->create([
            'account_id' => $account->id, 'festival_admission_type_id' => $type->id,
            'floor_key' => 'main', 'section' => 'Left', 'group_kind' => 'table', 'group_label' => '18', 'seat_number' => '1',
            'x' => 3000, 'y' => 3000, 'hold_key' => hash('sha256', 'checkout'), 'hold_expires_at' => now()->addMinutes(10),
        ]);
        $operator = User::factory()->create();
        $account->users()->attach($operator, ['role' => AccountRole::Receptionist->value]);

        return [$account, $edition, $seat, $operator];
    }

    private function order(FestivalEdition $edition, FestivalSeat $seat, bool $started = false): FestivalTicketOrder
    {
        $order = FestivalTicketOrder::factory()->create([
            'account_id' => $edition->account_id, 'festival_edition_id' => $edition->id,
            'provider' => 'monopay', 'amount_cents' => 10000,
            'gateway_invoice_id' => $started ? 'test-invoice' : null,
            'payment_expires_at' => $started ? now()->addMinutes(30) : null,
        ]);
        $item = $order->items()->create([
            'festival_admission_type_id' => $seat->festival_admission_type_id,
            'account_id' => $edition->account_id, 'admission_name' => 'Seated', 'quantity' => 1, 'unit_price_cents' => 10000, 'total_cents' => 10000,
        ]);
        app(FestivalSeatReservations::class)->attach($item, collect([$seat]));
        if ($started) {
            IntegrationSetting::query()->create([
                'scope_type' => 'account', 'scope_id' => $edition->account_id, 'account_id' => $edition->account_id,
                'provider' => 'monopay', 'category' => 'payment', 'is_enabled' => true,
                'credentials' => ['api_token' => 'test-token'],
            ]);
        }

        return $order;
    }

    private function fakeBank(FestivalTicketOrder $order, string $status, array $overrides = []): void
    {
        Http::fake(['api.monobank.ua/*' => Http::response(array_replace([
            'invoiceId' => $order->gateway_invoice_id, 'reference' => $order->order_id,
            'amount' => $order->amount_cents, 'ccy' => 980, 'status' => $status, 'modifiedDate' => now()->toIso8601String(),
        ], $overrides))]);
    }

    private function payload(Account $account, FestivalEdition $edition, FestivalSeat $seat, User $operator): array
    {
        $response = $this->actingAs($operator)->getJson(route('dashboard.accounts.festivals.attendance.data', [$account, $edition, 'view' => 'hall']))->assertOk();
        $projection = collect($response->json('hall.seats'))->firstWhere('id', $seat->id);
        $this->assertNotEmpty($projection['release_token'] ?? null);

        return ['reservation_token' => $projection['release_token'], 'reason' => 'Checkout failed.'];
    }

    private function url(Account $account, FestivalEdition $edition, FestivalSeat $seat): string
    {
        return route('dashboard.accounts.festivals.entrance.seats.release', [$account, $edition, $seat]);
    }
}
