<?php

namespace Tests\Unit\Services;

use Carbon\Carbon;
use STS\Models\PaymentAttempt;
use STS\Models\Trip;
use STS\Models\User;
use STS\Services\ClubCarpoolearSelladoWaiverService;
use Tests\TestCase;

class ClubCarpoolearSelladoWaiverServiceTest extends TestCase
{
    private ClubCarpoolearSelladoWaiverService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(ClubCarpoolearSelladoWaiverService::class);
    }

    public function test_waives_unpaid_sellado_for_trips_created_within_twenty_four_hours(): void
    {
        Carbon::setTestNow('2026-06-10 12:00:00');

        $user = User::factory()->create();
        $recentTrip = Trip::factory()->create([
            'user_id' => $user->id,
            'needs_sellado' => true,
            'state' => Trip::STATE_AWAITING_PAYMENT,
            'created_at' => Carbon::parse('2026-06-10 08:00:00'),
        ]);

        $oldTrip = Trip::factory()->create([
            'user_id' => $user->id,
            'needs_sellado' => true,
            'state' => Trip::STATE_AWAITING_PAYMENT,
            'created_at' => Carbon::parse('2026-06-08 08:00:00'),
        ]);

        $count = $this->service->waiveRecentUnpaidSelladoTrips($user);

        $this->assertSame(1, $count);
        $this->assertSame(Trip::STATE_READY, $recentTrip->fresh()->state);
        $this->assertDatabaseHas('payment_attempts', [
            'trip_id' => $recentTrip->id,
            'payment_status' => PaymentAttempt::STATUS_COMPLETED,
            'amount_cents' => 0,
        ]);
        $this->assertSame(Trip::STATE_AWAITING_PAYMENT, $oldTrip->fresh()->state);

        Carbon::setTestNow();
    }

    public function test_does_not_waive_trips_that_already_have_completed_sellado(): void
    {
        Carbon::setTestNow('2026-06-10 12:00:00');

        $user = User::factory()->create();
        $trip = Trip::factory()->create([
            'user_id' => $user->id,
            'needs_sellado' => true,
            'state' => Trip::STATE_AWAITING_PAYMENT,
            'created_at' => Carbon::parse('2026-06-10 10:00:00'),
        ]);
        PaymentAttempt::create([
            'trip_id' => $trip->id,
            'user_id' => $user->id,
            'payment_id' => '550011',
            'payment_status' => PaymentAttempt::STATUS_COMPLETED,
            'amount_cents' => 300000,
            'paid_at' => now(),
        ]);
        $trip->setStateReady()->save();

        $count = $this->service->waiveRecentUnpaidSelladoTrips($user);

        $this->assertSame(0, $count);

        Carbon::setTestNow();
    }
}
