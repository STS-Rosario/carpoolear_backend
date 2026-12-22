<?php

namespace STS\Helpers;

class TripPriceHelper
{
    public static function occupantsForPriceCalculation(
        $rearMaxTwoPassengers,
        ?int $totalSeats = null
    ): int {
        if ($totalSeats !== null && $totalSeats >= 5) {
            return 5;
        }

        return (int) $rearMaxTwoPassengers > 0 ? 4 : 5;
    }

    public static function seatPriceCentsFromTripPriceCents(
        int $tripPriceCents,
        $rearMaxTwoPassengers,
        ?int $totalSeats = null
    ): int {
        return (int) round(
            $tripPriceCents / self::occupantsForPriceCalculation($rearMaxTwoPassengers, $totalSeats)
        );
    }
}
