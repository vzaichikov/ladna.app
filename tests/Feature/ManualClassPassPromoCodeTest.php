<?php

namespace Tests\Feature;

use App\Actions\RecalculateCustomerClassPassPayment;
use App\Enums\AccountRole;
use App\Enums\PromoCodeDiscountType;
use App\Enums\StudioPermission;
use App\Models\Account;
use App\Models\ClassBooking;
use App\Models\ClassPassPlan;
use App\Models\ClassType;
use App\Models\Customer;
use App\Models\CustomerClassPassReservation;
use App\Models\CustomerPurchase;
use App\Models\Location;
use App\Models\Room;
use App\Models\ScheduledClass;
use App\Models\StudioPromoCode;
use App\Models\User;
use App\Support\CustomerBookingLedgerInvestigation;
use App\Support\Promotions\StudioPromoCodeService;
use App\Support\StudioClassScheduleDetails;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ManualClassPassPromoCodeTest extends TestCase
{
    use DatabaseTransactions;

    public function test_discounted_manual_issue_settles_the_pass_and_records_only_received_cash(): void
    {
        [$owner, $account, $customer, $plan, $location, $promo] = $this->context();

        $this->actingAs($owner)->post($this->issueUrl($account, $customer), [
            'class_pass_plan_id' => $plan->id,
            'issued_location_id' => $location->id,
            'promo_code' => ' charm20 ',
            'paid_amount' => '800',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $pass = $customer->customerClassPasses()->sole();
        $this->assertSame(100000, $pass->price_cents);
        $this->assertSame(80000, $pass->payableAmountCents());
        $this->assertSame(80000, $pass->paid_amount_cents);
        $this->assertSame(0, $pass->remainingPaymentCents());
        $this->assertTrue($pass->is_paid);
        $this->assertSame($promo->id, $pass->studio_promo_code_id);
        $this->assertSame('CHARM20', $pass->promo_code);
        $this->assertSame(80000, $pass->purchases()->sole()->amount_cents);
        $cash = $account->studioCashEntries()->sole();
        $this->assertSame(80000, $cash->amount_cents);
        $this->assertSame($location->id, $cash->location_id);
        $this->assertSame(0, $account->customerClassPasses()->outstandingBalance()->count());
    }

    public function test_paid_flag_uses_the_discounted_total(): void
    {
        [$owner, $account, $customer, $plan, $location] = $this->context();

        $this->actingAs($owner)->post($this->issueUrl($account, $customer), [
            'class_pass_plan_id' => $plan->id,
            'issued_location_id' => $location->id,
            'promo_code' => 'CHARM20',
            'is_paid' => '1',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(80000, $account->studioCashEntries()->sole()->amount_cents);
        $this->assertTrue($customer->customerClassPasses()->sole()->is_paid);
    }

    public function test_schedule_and_customer_ledger_report_the_discounted_remaining_balance(): void
    {
        [$owner, $account, $customer, $plan, $location] = $this->context();
        $this->actingAs($owner)->post($this->issueUrl($account, $customer), [
            'class_pass_plan_id' => $plan->id,
            'issued_location_id' => $location->id,
            'promo_code' => 'CHARM20',
            'paid_amount' => '300',
        ])->assertSessionHasNoErrors();
        $pass = $customer->customerClassPasses()->sole();
        $classType = ClassType::factory()->for($account)->create();
        $room = Room::factory()->for($account)->for($location)->create();
        $scheduledClass = ScheduledClass::factory()->for($account)->for($location)->for($room)->for($classType)->create([
            'trainer_id' => null,
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHour(),
        ]);
        $booking = ClassBooking::factory()->for($account)->for($customer)->for($scheduledClass)->create();
        CustomerClassPassReservation::factory()->for($account)->for($pass, 'customerClassPass')->for($booking, 'classBooking')->for($scheduledClass)->create();

        $ledger = app(CustomerBookingLedgerInvestigation::class)->investigate($account, $customer->id);
        $this->assertSame(50000, $ledger['passes'][0]['remaining_payment_cents']);
        $details = app(StudioClassScheduleDetails::class)->forDay($account, $scheduledClass->starts_at);
        $this->assertSame(50000, $details['classes'][0]['bookings'][0]['class_pass']['remaining_payment_cents']);
    }

    public function test_installments_keep_the_original_discount_after_the_promo_changes(): void
    {
        [$owner, $account, $customer, $plan, $location, $promo] = $this->context();

        $this->actingAs($owner)->post($this->issueUrl($account, $customer), [
            'class_pass_plan_id' => $plan->id,
            'issued_location_id' => $location->id,
            'promo_code' => 'CHARM20',
            'paid_amount' => '300',
        ])->assertSessionHasNoErrors();

        $pass = $customer->customerClassPasses()->sole();
        $this->assertSame(50000, $pass->remainingPaymentCents());
        $promo->update(['discount_value' => 90, 'is_active' => false]);
        $plan->update(['price_cents' => 200000]);

        $this->actingAs($owner)->post(route('dashboard.accounts.customer-class-passes.payments.store', [$account, $pass]), [
            'location_id' => $location->id,
            'amount' => '500',
        ])->assertSessionHasNoErrors();

        $pass = app(RecalculateCustomerClassPassPayment::class)->execute($pass);
        $this->assertSame(100000, $pass->price_cents);
        $this->assertSame(80000, $pass->payableAmountCents());
        $this->assertSame(80000, $pass->paid_amount_cents);
        $this->assertTrue($pass->is_paid);
        $this->assertSame(2, $pass->purchases()->count());
        $this->assertSame(80000, (int) $account->studioCashEntries()->sum('amount_cents'));
        $this->assertSame(1, $promo->customerClassPasses()->count());
        $this->assertSame(0, $promo->customerPurchases()->count());
    }

    public function test_unpaid_discounted_issue_consumes_one_use_without_a_cash_movement(): void
    {
        [$owner, $account, $customer, $plan, $location, $promo] = $this->context();
        $payload = ['class_pass_plan_id' => $plan->id, 'issued_location_id' => $location->id, 'promo_code' => 'CHARM20'];

        $this->actingAs($owner)->post($this->issueUrl($account, $customer), $payload)->assertSessionHasNoErrors();
        $pass = $customer->customerClassPasses()->sole();
        $this->assertSame(80000, $pass->remainingPaymentCents());
        $this->assertFalse($pass->is_paid);
        $this->assertSame(0, $account->studioCashEntries()->count());
        $this->assertSame(0, $pass->purchases()->count());

        $this->actingAs($owner)->post($this->issueUrl($account, $customer), $payload)->assertSessionHasErrors('promo_code');
        $this->assertSame(1, $customer->customerClassPasses()->count());

        $this->actingAs($owner)->get(route('dashboard.accounts.promo-codes.index', $account))
            ->assertOk()->assertDontSee('action="'.route('dashboard.accounts.promo-codes.destroy', [$account, $promo]).'"', false);
        $this->actingAs($owner)->delete(route('dashboard.accounts.promo-codes.destroy', [$account, $promo]))
            ->assertSessionHasErrors('promo_code');
    }

    public function test_free_manual_issue_uses_the_shared_online_limit_without_creating_cash(): void
    {
        [$owner, $account, $customer, $plan, $location, $promo] = $this->context();
        $promo->update(['discount_value' => 100, 'max_total_uses' => 1]);

        $this->actingAs($owner)->post($this->issueUrl($account, $customer), [
            'class_pass_plan_id' => $plan->id,
            'issued_location_id' => $location->id,
            'promo_code' => 'CHARM20',
        ])->assertSessionHasNoErrors();

        $pass = $customer->customerClassPasses()->sole();
        $this->assertTrue($pass->is_paid);
        $this->assertSame(0, $pass->payableAmountCents());
        $this->assertSame(0, $account->studioCashEntries()->count());
        $this->assertSame(0, $account->customerClassPasses()->outstandingBalance()->count());
        $otherCustomer = Customer::factory()->for($account)->create();

        $this->expectException(ValidationException::class);
        app(StudioPromoCodeService::class)->quote($account, $plan, $otherCustomer, 'CHARM20');
    }

    public function test_existing_online_use_prevents_manual_use_of_an_exhausted_code(): void
    {
        [$owner, $account, $customer, $plan, $location, $promo] = $this->context();
        $promo->update(['max_total_uses' => 1]);
        CustomerPurchase::factory()->for($account)->for($customer)->for($plan)->create([
            'studio_promo_code_id' => $promo->id,
            'status' => 'payment_pending',
            'expires_at' => now()->addHour(),
        ]);

        $this->actingAs($owner)->post($this->issueUrl($account, $customer), [
            'class_pass_plan_id' => $plan->id,
            'issued_location_id' => $location->id,
            'promo_code' => 'CHARM20',
        ])->assertSessionHasErrors('promo_code');

        $this->assertSame(0, $customer->customerClassPasses()->count());
    }

    public function test_manual_promo_identity_limit_keeps_the_email_at_issuance(): void
    {
        [$owner, $account, $customer, $plan, $location] = $this->context();
        $customer->update(['email' => 'discount-customer@example.test']);
        $payload = ['class_pass_plan_id' => $plan->id, 'issued_location_id' => $location->id, 'promo_code' => 'CHARM20'];
        $this->actingAs($owner)->post($this->issueUrl($account, $customer), $payload)->assertSessionHasNoErrors();
        $customer->update(['email' => 'changed-customer@example.test']);
        $otherCustomer = Customer::factory()->for($account)->create(['email' => 'discount-customer@example.test']);

        $this->actingAs($owner)->post($this->issueUrl($account, $otherCustomer), $payload)->assertSessionHasErrors('promo_code');
        $this->assertSame(0, $otherCustomer->customerClassPasses()->count());
    }

    public function test_manual_issue_rejects_payment_above_the_discounted_total(): void
    {
        [$owner, $account, $customer, $plan, $location] = $this->context();

        $this->actingAs($owner)->post($this->issueUrl($account, $customer), [
            'class_pass_plan_id' => $plan->id,
            'issued_location_id' => $location->id,
            'promo_code' => 'CHARM20',
            'paid_amount' => '800.01',
        ])->assertSessionHasErrors('paid_amount');

        $this->assertSame(0, $customer->customerClassPasses()->count());
        $this->assertSame(0, $account->studioCashEntries()->count());
    }

    #[DataProvider('unavailablePromotions')]
    public function test_unavailable_codes_do_not_issue_a_pass_or_record_cash(string $scenario): void
    {
        [$owner, $account, $customer, $plan, $location, $promo] = $this->context();
        match ($scenario) {
            'missing' => $promo->update(['code' => 'OTHER']),
            'expired' => $promo->update(['ends_at' => now()->subMinute()]),
            'inactive' => $promo->update(['is_active' => false]),
            'foreign' => $promo->update(['account_id' => Account::factory()->create()->id]),
            'wrong_plan' => $promo->classPassPlans()->detach(),
            'wrong_currency' => $promo->update(['currency' => 'EUR']),
            'quantity' => $promo->update(['discount_type' => PromoCodeDiscountType::BuyXGetY, 'discount_value' => 0, 'buy_quantity' => 1, 'free_quantity' => 1]),
        };

        $this->actingAs($owner)->post($this->issueUrl($account, $customer), [
            'class_pass_plan_id' => $plan->id,
            'issued_location_id' => $location->id,
            'promo_code' => 'CHARM20',
            'paid_amount' => '800',
        ])->assertSessionHasErrors('promo_code');

        $this->assertSame(0, $customer->customerClassPasses()->count());
        $this->assertSame(0, $account->studioCashEntries()->count());
    }

    public static function unavailablePromotions(): array
    {
        return array_map(fn (string $scenario): array => [$scenario], [
            'missing', 'expired', 'inactive', 'foreign', 'wrong_plan', 'wrong_currency', 'quantity',
        ]);
    }

    public function test_issue_staff_can_preview_the_discount_without_consuming_it(): void
    {
        [, $account, $customer, $plan, , $promo] = $this->context();
        $staff = User::factory()->create();
        $account->users()->attach($staff->id, [
            'role' => AccountRole::Trainer->value,
            'permissions' => [StudioPermission::IssueCustomerClassPasses->value],
        ]);

        $this->actingAs($staff)->postJson(route('dashboard.accounts.customers.class-passes.promo-code.quote', [$account, $customer]), [
            'class_pass_plan_id' => $plan->id,
            'promo_code' => ' charm20 ',
        ])->assertOk()->assertJsonPath('code', 'CHARM20')
            ->assertJsonPath('subtotal_cents', 100000)->assertJsonPath('discount_cents', 20000)->assertJsonPath('total_cents', 80000);

        $this->assertSame(0, $customer->customerClassPasses()->count());
        $this->assertSame(0, $promo->customerPurchases()->count());
    }

    public function test_unpermitted_and_foreign_customers_cannot_use_the_promo_preview(): void
    {
        [$owner, $account, , $plan] = $this->context();
        $foreignCustomer = Customer::factory()->create();
        $payload = ['class_pass_plan_id' => $plan->id, 'promo_code' => 'CHARM20'];

        $this->actingAs($owner)->postJson(route('dashboard.accounts.customers.class-passes.promo-code.quote', [$account, $foreignCustomer]), $payload)
            ->assertNotFound();
        $this->actingAs(User::factory()->create())->postJson(route('dashboard.accounts.customers.class-passes.promo-code.quote', [$account, $foreignCustomer]), $payload)
            ->assertForbidden();
    }

    /** @return array{User, Account, Customer, ClassPassPlan, Location, StudioPromoCode} */
    private function context(): array
    {
        $owner = User::factory()->create();
        $account = Account::factory()->create(['default_currency' => 'UAH']);
        $account->addOwner($owner);
        $customer = Customer::factory()->for($account)->create();
        $plan = ClassPassPlan::factory()->for($account)->create(['price_cents' => 100000, 'currency' => 'UAH']);
        $location = Location::factory()->for($account)->create();
        $promo = StudioPromoCode::factory()->for($account)->create(['code' => 'CHARM20', 'discount_value' => 20]);
        $promo->classPassPlans()->attach($plan);

        return [$owner, $account, $customer, $plan, $location, $promo];
    }

    private function issueUrl(Account $account, Customer $customer): string
    {
        return route('dashboard.accounts.customers.class-passes.store', [$account, $customer]);
    }
}
