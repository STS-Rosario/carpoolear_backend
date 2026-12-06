<?php

namespace STS\Services;

use STS\Models\DonationTier;

class PlatformDonationMercadoPagoLabel
{
    public const RECURRING_PREFIX = 'Club Carpoolear';

    public const LEGACY_RECURRING_PREFIX = 'Donación mensual Carpoolear';

    public static function oneTimeTitle(?DonationTier $tier): string
    {
        $category = self::categoryName($tier);

        return $category === null
            ? 'Donación Carpoolear'
            : 'Donación Carpoolear - '.$category;
    }

    public static function recurringReason(DonationTier $tier): string
    {
        return self::RECURRING_PREFIX.' - '.self::categoryName($tier);
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    public static function planMatchesTier(array $plan, DonationTier $tier): bool
    {
        $amount = (float) ($plan['auto_recurring']['transaction_amount'] ?? 0);
        $expected = ((float) $tier->amount_cents) / 100;

        return abs($amount - $expected) < 0.001
            && ($plan['reason'] ?? '') === self::recurringReason($tier);
    }

    public static function isRecurringDescription(string $description): bool
    {
        return str_starts_with($description, self::RECURRING_PREFIX)
            || str_starts_with($description, self::LEGACY_RECURRING_PREFIX);
    }

    public static function categoryName(?DonationTier $tier): ?string
    {
        return match ($tier?->slug) {
            'cafe' => 'Café',
            'beer' => 'Pinta de cerveza',
            'food' => 'Comida',
            null, '' => null,
            default => $tier->slug,
        };
    }
}
