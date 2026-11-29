<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\FestivalAdmissionType;
use App\Models\FestivalEdition;
use App\Models\FestivalOnlineStream;
use App\Models\FestivalSeries;
use App\Models\FestivalTicketOrder;
use App\Support\Festivals\FestivalPaymentService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FestivalEndedTicketSalesTest extends TestCase
{
    use DatabaseTransactions;

    #[DataProvider('endedLandingCases')]
    public function test_ended_festival_keeps_public_information_but_hides_purchase_controls(string $template, string $ending): void
    {
        $this->freezeTime();
        [$account, $edition, $type] = $this->festival($template);
        $this->endFestival($edition, $ending);

        $this->get(route('public.festivals.show', [$account->slug, $edition->slug]))
            ->assertOk()
            ->assertSee($edition->title)
            ->assertSee(__('app.event_sales_closed'))
            ->assertDontSee('data-festival-ticket-checkout', false)
            ->assertDontSee(__('app.buy_tickets'))
            ->assertDontSee('data-festival-seat-picker', false);
        $this->assertFalse(FestivalAdmissionType::query()->availableForSale()->whereKey($type->id)->exists());
    }

    public static function endedLandingCases(): array
    {
        return [
            ['general', 'elapsed'], ['general', 'completed'], ['general', 'exact'],
            ['velvet_night', 'elapsed'], ['velvet_night', 'completed'], ['velvet_night', 'exact'],
        ];
    }

    #[DataProvider('staleCheckoutCases')]
    public function test_stale_checkout_cannot_create_an_order_or_guest_after_the_festival_ends(string $ending, string $admission): void
    {
        $this->freezeTime();
        Mail::fake();
        [$account, $edition, $type] = $this->festival();
        if ($admission === 'paid') {
            $type->update(['price_cents' => 10000]);
        } elseif ($admission === 'online') {
            $stream = FestivalOnlineStream::factory()->enabled()->create([
                'account_id' => $account->id,
                'festival_edition_id' => $edition->id,
            ]);
            $type = FestivalAdmissionType::factory()->online($stream)->create();
        }
        $this->endFestival($edition, $ending);

        $this->postJson(route('public.festivals.admission.store', [$account->slug, $edition->slug]), $this->checkoutInput($type))
            ->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->assertDatabaseCount('festival_ticket_orders', 0);
        $this->assertDatabaseCount('festival_portal_users', 0);
        Mail::assertNothingSent();
    }

    public static function staleCheckoutCases(): array
    {
        return [
            ['elapsed', 'free'], ['completed', 'free'], ['exact', 'free'],
            ['elapsed', 'paid'], ['completed', 'paid'], ['exact', 'paid'],
            ['elapsed', 'online'], ['completed', 'online'], ['exact', 'online'],
        ];
    }

    public static function endingCases(): array
    {
        return [['elapsed'], ['completed'], ['exact']];
    }

    #[DataProvider('endingCases')]
    public function test_ended_festival_cannot_start_or_resume_a_pending_payment(string $ending): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        [$account, $edition] = $this->festival();
        $order = FestivalTicketOrder::factory()->for($edition)->create([
            'account_id' => $account->id,
            'amount_cents' => 10000,
            'provider' => 'monopay',
            'gateway_checkout_payload' => ['_launcher' => ['type' => 'redirect', 'url' => 'https://pay.example.test/invoice']],
        ]);
        $this->endFestival($edition, $ending);
        $privateUrl = route('public.festival-orders.show', [$account->slug, $order->access_token_encrypted]);
        $paymentUrl = route('public.festival-orders.payment', [$account->slug, $order->access_token_encrypted]);
        $this->get($paymentUrl)->assertRedirect($privateUrl);
        $this->get($privateUrl)->assertOk()->assertDontSee($paymentUrl, false);

        try {
            app(FestivalPaymentService::class)->startOrder($order);
            $this->fail('An ended Festival must not start a new gateway payment.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('items', $exception->errors());
        }
        $this->assertSame('pending', $order->fresh()->status->value);
        Http::assertNothingSent();
    }

    public function test_paid_tickets_remain_available_after_the_festival_ends(): void
    {
        Mail::fake();
        [$account, $edition, $type] = $this->festival();
        $this->post(route('public.festivals.admission.store', [$account->slug, $edition->slug]), $this->checkoutInput($type))
            ->assertSessionHasNoErrors();
        $order = $edition->ticketOrders()->sole();
        $ticket = $order->tickets()->sole();
        $this->endFestival($edition, 'completed');

        $this->get(route('public.festival-orders.show', [$account->slug, $order->access_token_encrypted]))
            ->assertOk()->assertSee($ticket->code);
        $this->getJson(route('public.festival-orders.status', [$account->slug, $order->access_token_encrypted]))
            ->assertOk()->assertJsonPath('paid', true)->assertJsonPath('tickets_ready', true);
        $this->assertSame('paid', $order->fresh()->status->value);
    }

    /** @return array{Account, FestivalEdition, FestivalAdmissionType} */
    private function festival(string $template = 'general'): array
    {
        $account = Account::factory()->create(['enable_festivals' => true, 'allowed_festival_landing_templates' => ['velvet_night']]);
        $series = FestivalSeries::factory()->for($account)->create();
        $edition = FestivalEdition::factory()->published()->for($series)->create([
            'account_id' => $account->id,
            'landing_template' => $template,
            'starts_at' => now()->subHours(2),
            'ends_at' => now()->addHour(),
        ]);
        $type = FestivalAdmissionType::factory()->for($edition)->create(['account_id' => $account->id, 'price_cents' => 0]);

        return [$account, $edition, $type];
    }

    private function endFestival(FestivalEdition $edition, string $ending): void
    {
        $edition->update(match ($ending) {
            'elapsed' => ['ends_at' => now()->subSecond()],
            'exact' => ['ends_at' => now()],
            'completed' => ['status' => 'completed'],
        });
    }

    /** @return array<string, mixed> */
    private function checkoutInput(FestivalAdmissionType $type): array
    {
        return [
            'buyer_name' => 'Festival Guest',
            'buyer_email' => 'guest@example.test',
            'buyer_email_confirmation' => 'guest@example.test',
            'buyer_phone' => '+380501112233',
            'items' => [$type->id => 1],
            'terms' => '1',
        ];
    }
}
