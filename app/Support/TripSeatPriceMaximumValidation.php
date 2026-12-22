<?php

namespace STS\Support;

use STS\Helpers\TripPriceHelper;

final class TripSeatPriceMaximumValidation
{
    public static function isWithinMaximum(
        int $seatPriceCents,
        int $maximumTripPriceCents,
        mixed $rearMaxTwoPassengers,
        ?int $totalSeats = null
    ): bool {
        if ($seatPriceCents <= 0 || $maximumTripPriceCents <= 0) {
            return true;
        }

        $maximumSeatPriceCents = TripPriceHelper::seatPriceCentsFromTripPriceCents(
            $maximumTripPriceCents,
            $rearMaxTwoPassengers,
            $totalSeats
        );

        return $seatPriceCents <= $maximumSeatPriceCents;
    }
}
