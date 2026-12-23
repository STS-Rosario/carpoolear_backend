<?php

namespace Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use STS\Support\TripSeatPriceMaximumValidation;

class TripSeatPriceMaximumValidationTest extends TestCase
{
    private const RECOMMENDED_TRIP_PRICE_CENTS = 6_345_351;

    private const MAXIMUM_TRIP_PRICE_CENTS = 7_297_139;

    public function test_allows_contribution_above_recommended_cap_when_below_maximum_cap(): void
    {
        $seatAboveRecommendedCap = 1_600_000;

        $this->assertTrue(
            TripSeatPriceMaximumValidation::isWithinMaximum(
                seatPriceCents: $seatAboveRecommendedCap,
                maximumTripPriceCents: self::MAXIMUM_TRIP_PRICE_CENTS,
                rearMaxTwoPassengers: true,
                totalSeats: 4
            )
        );
    }

    public function test_allows_contribution_at_four_seat_cap(): void
    {
        $this->assertTrue(
            TripSeatPriceMaximumValidation::isWithinMaximum(
                seatPriceCents: 1_500_000,
                maximumTripPriceCents: self::MAXIMUM_TRIP_PRICE_CENTS,
                rearMaxTwoPassengers: true,
                totalSeats: 4
            )
        );
    }

    public function test_rejects_contribution_above_cap_after_five_seats_and_five_place_divisor(): void
    {
        $this->assertFalse(
            TripSeatPriceMaximumValidation::isWithinMaximum(
                seatPriceCents: 1_600_000,
                maximumTripPriceCents: self::MAXIMUM_TRIP_PRICE_CENTS,
                rearMaxTwoPassengers: false,
                totalSeats: 5
            )
        );
    }

    public function test_rejects_trip_240_edit_payload_with_four_offered_seats_and_five_lugares_layout(): void
    {
        $this->assertFalse(
            TripSeatPriceMaximumValidation::isWithinMaximum(
                seatPriceCents: 1_600_000,
                maximumTripPriceCents: self::MAXIMUM_TRIP_PRICE_CENTS,
                rearMaxTwoPassengers: false,
                totalSeats: 4
            )
        );
    }

    public function test_uses_five_place_divisor_when_total_seats_exceed_three_even_if_rear_comfort_still_true(): void
    {
        $this->assertFalse(
            TripSeatPriceMaximumValidation::isWithinMaximum(
                seatPriceCents: 1_600_000,
                maximumTripPriceCents: self::MAXIMUM_TRIP_PRICE_CENTS,
                rearMaxTwoPassengers: true,
                totalSeats: 5
            )
        );
    }
}
