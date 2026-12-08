<?php

namespace Tests\Feature\Http;

use Database\Seeders\DonationTierSeeder;
use STS\Http\Middleware\UserAdmin;
use STS\Models\DonationPayment;
use STS\Models\DonationSubscription;
use STS\Models\DonationSubscriptionCharge;
use STS\Models\DonationTier;
use STS\Models\ManualIdentityValidation;
use STS\Models\PaymentAttempt;
use STS\Models\Trip;
use STS\Models\User;
use Tests\TestCase;

class AdminIncomeReportApiTest extends TestCase
{
    private const URL = 'api/admin/income-report';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'carpoolear.module_trip_creation_payment_amount_cents' => 251500,
            'carpoolear.manual_identity_validation_cost_cents' => 750000,
        ]);
    }

    private function superadmin(): User
    {
        $user = User::factory()->create(['is_admin' => true, 'admin_role' => 'superadmin']);

        return $user->fresh();
    }

    private function actingAsSuperadmin(): User
    {
        $admin = $this->superadmin();
        $this->actingAs($admin, 'api');
        $this->withoutMiddleware(UserAdmin::class);

        return $admin;
    }

    public function test_helpdesk_cannot_read_income_report(): void
    {
        $helpdesk = User::factory()->create(['is_admin' => true, 'admin_role' => 'helpdesk']);
        $this->actingAs($helpdesk, 'api');
        $this->withoutMiddleware(UserAdmin::class);

        $this->getJson(self::URL.'?from=2026-11-01&to=2026-11-30')->assertForbidden();
    }

    public function test_validates_date_range(): void
    {
        $this->actingAsSuperadmin();

        $this->getJson(self::URL)->assertUnprocessable()->assertJsonValidationErrors(['from', 'to']);
        $this->getJson(self::URL.'?from=2026-11-30&to=2026-11-01')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['to']);
    }

    public function test_aggregates_gross_and_carpoolear_earnings_in_range(): void
    {
        $this->actingAsSuperadmin();
        $this->seed(DonationTierSeeder::class);
        $tier = DonationTier::where('slug', 'cafe')->firstOrFail();

        $tripA = Trip::factory()->create();
        $tripB = Trip::factory()->create();

        $attemptUser = $tripA->user_id;
        PaymentAttempt::query()->create([
            'trip_id' => $tripA->id,
            'user_id' => $attemptUser,
            'payment_status' => PaymentAttempt::STATUS_COMPLETED,
            'amount_cents' => 300000,
            'paid_at' => '2026-11-10 12:00:00',
        ]);
        // Second completed attempt for the same trip: still one sellado line item.
        PaymentAttempt::query()->create([
            'trip_id' => $tripA->id,
            'user_id' => $attemptUser,
            'payment_status' => PaymentAttempt::STATUS_COMPLETED,
            'amount_cents' => 100000,
            'paid_at' => '2026-11-11 12:00:00',
        ]);
        PaymentAttempt::query()->create([
            'trip_id' => $tripB->id,
            'user_id' => $tripB->user_id,
            'payment_status' => PaymentAttempt::STATUS_COMPLETED,
            'amount_cents' => 0,
            'payment_data' => ['transaction_amount' => 2515.00],
            'paid_at' => '2026-11-12 12:00:00',
        ]);
        $outsideTrip = Trip::factory()->create();
        PaymentAttempt::query()->create([
            'trip_id' => $outsideTrip->id,
            'user_id' => $outsideTrip->user_id,
            'payment_status' => PaymentAttempt::STATUS_COMPLETED,
            'amount_cents' => 0,
            'paid_at' => '2026-10-31 23:59:59',
        ]);

        $donor = User::factory()->create();
        DonationPayment::create([
            'user_id' => $donor->id,
            'donation_tier_id' => $tier->id,
            'amount_cents' => 500000,
            'status' => 'approved',
            'source' => 'aportar',
            'mp_payment_id' => 'mp-once-income-1',
            'paid_at' => '2026-11-05 10:00:00',
        ]);

        $subscriber = User::factory()->create();
        $subscription = DonationSubscription::create([
            'user_id' => $subscriber->id,
            'donation_tier_id' => $tier->id,
            'status' => 'authorized',
            'transaction_amount_cents' => 750000,
            'mp_preapproval_id' => 'pre-income-1',
        ]);
        DonationSubscriptionCharge::create([
            'donation_subscription_id' => $subscription->id,
            'amount_cents' => 750000,
            'status' => 'approved',
            'mp_payment_id' => 'mp-club-income-1',
            'charged_at' => '2026-11-20 08:00:00',
        ]);

        $reviewer = User::factory()->create();
        $endUser = User::factory()->create();
        ManualIdentityValidation::create([
            'user_id' => $endUser->id,
            'paid' => true,
            'paid_at' => '2026-11-08 09:00:00',
            'submitted_at' => '2026-11-08 09:00:00',
            'review_status' => ManualIdentityValidation::REVIEW_STATUS_APPROVED,
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => '2026-11-08 10:00:00',
        ]);
        ManualIdentityValidation::create([
            'user_id' => User::factory()->create()->id,
            'paid' => true,
            'paid_at' => '2026-11-09 09:00:00',
            'submitted_at' => '2026-11-09 09:00:00',
            'review_status' => 'approve',
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => '2026-11-09 11:00:00',
        ]);

        $payload = $this->getJson(self::URL.'?from=2026-11-01&to=2026-11-30')
            ->assertOk()
            ->json();

        $this->assertSame(
            ['from' => '2026-11-01', 'to' => '2026-11-30'],
            $payload['filters']
        );

        $byLine = collect($payload['lines'])->keyBy('line');

        $selladoCents = 300000 + 251500;
        $donationOnceCents = 500000;
        $clubCents = 750000;
        $manualGrossCents = 750000 * 2;
        $manualCarpoolearCents = (int) round($manualGrossCents * 0.25);
        $projectShareCents = static function (int $cents): int {
            return (int) round($cents * 0.90);
        };

        $this->assertSame('100% cobrado', $byLine['un_litro_sellado']['note']);
        $this->assertSame(2, $byLine['un_litro_sellado']['item_count']);
        $this->assertSame($selladoCents, $byLine['un_litro_sellado']['amount_cents']);
        $this->assertSame($projectShareCents($selladoCents), $byLine['un_litro_sellado_carpoolear']['amount_cents']);
        $this->assertSame('90% Carpoolear (10% STS)', $byLine['un_litro_sellado_carpoolear']['note']);

        $this->assertSame('100% cobrado', $byLine['donation_once']['note']);
        $this->assertSame(1, $byLine['donation_once']['item_count']);
        $this->assertSame($donationOnceCents, $byLine['donation_once']['amount_cents']);
        $this->assertSame($projectShareCents($donationOnceCents), $byLine['donation_once_carpoolear']['amount_cents']);

        $this->assertSame('100% cobrado', $byLine['club_carpoolear']['note']);
        $this->assertSame(1, $byLine['club_carpoolear']['item_count']);
        $this->assertSame($clubCents, $byLine['club_carpoolear']['amount_cents']);
        $this->assertSame($projectShareCents($clubCents), $byLine['club_carpoolear_neto']['amount_cents']);

        $this->assertSame('100% cobrado', $byLine['manual_identity_gross']['note']);
        $this->assertSame(2, $byLine['manual_identity_gross']['item_count']);
        $this->assertSame($manualGrossCents, $byLine['manual_identity_gross']['amount_cents']);
        $this->assertSame(2, $byLine['manual_identity_carpoolear']['item_count']);
        $this->assertSame($manualCarpoolearCents, $byLine['manual_identity_carpoolear']['amount_cents']);
        $this->assertSame('25% Carpoolear', $byLine['manual_identity_carpoolear']['note']);

        $grossTotal = $selladoCents + $donationOnceCents + $clubCents + $manualGrossCents;
        $carpoolearTotal = $projectShareCents($selladoCents)
            + $projectShareCents($donationOnceCents)
            + $projectShareCents($clubCents)
            + $manualCarpoolearCents;

        $this->assertNull($byLine['TOTAL_gross_collected']['item_count']);
        $this->assertSame($grossTotal, $byLine['TOTAL_gross_collected']['amount_cents']);

        $this->assertNull($byLine['TOTAL_carpoolear_earnings']['item_count']);
        $this->assertSame($carpoolearTotal, $byLine['TOTAL_carpoolear_earnings']['amount_cents']);
        $this->assertSame(
            'Sellado, donaciones y club al 90% + manual al 25%',
            $byLine['TOTAL_carpoolear_earnings']['note']
        );
    }
}
