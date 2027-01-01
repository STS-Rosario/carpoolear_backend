<?php

namespace STS\Support;

/**
 * Parses user-typed trip location queries for nodes_geo autocomplete.
 * Stored countries use OSM extract codes (CHL, ARG); users often type full names.
 */
final class TripLocationAutocompleteSearch
{
    private const COUNTRY_NAMES_TO_CODES = [
        'chile' => 'CHL',
        'argentina' => 'ARG',
        'brasil' => 'BRA',
        'brazil' => 'BRA',
        'uruguay' => 'URY',
        'paraguay' => 'PAR',
    ];

    /**
     * @return list<string>
     */
    public static function tokensFromInput(string $name): array
    {
        $normalized = self::normalizeCountryNames($name);
        $withoutSeparators = preg_replace('/[,;]+/', ' ', $normalized) ?? $normalized;
        $parts = preg_split('/\s+/u', trim($withoutSeparators), -1, PREG_SPLIT_NO_EMPTY);

        return is_array($parts) ? $parts : [];
    }

    private static function normalizeCountryNames(string $name): string
    {
        foreach (self::COUNTRY_NAMES_TO_CODES as $countryName => $code) {
            $name = preg_replace('/\b'.preg_quote($countryName, '/').'\b/iu', $code, $name) ?? $name;
        }

        return $name;
    }
}
