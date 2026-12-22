<?php

namespace STS\Support;

use STS\Helpers\TripPriceHelper;

final class TripSeatPriceMaximumValidation
{
    public static function isWithinMaximum(
        int $seatPriceCents,
        int $recommendedTripPriceCents,
        mixed $rearMaxTwoPassengers,
        ?int $totalSeats = null
    ): bool {
        if ($seatPriceCents <= 0 || $recommendedTripPriceCents <= 0) {
            return true;
        }

        $maximumSeatPriceCents = TripPriceHelper::seatPriceCentsFromTripPriceCents(
            $recommendedTripPriceCents,
            $rearMaxTwoPassengers,
            $totalSeats
        );

        return $seatPriceCents <= $maximumSeatPriceCents;
    }
}
