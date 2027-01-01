<?php

namespace Tests\Unit\Support;

use STS\Support\TripLocationAutocompleteSearch;
use Tests\TestCase;

class TripLocationAutocompleteSearchTest extends TestCase
{
    public function test_tokens_replace_chile_with_chl_and_split_on_whitespace(): void
    {
        $tokens = TripLocationAutocompleteSearch::tokensFromInput('Santiago Chile');

        $this->assertSame(['Santiago', 'CHL'], $tokens);
    }

    public function test_tokens_split_comma_separated_parts(): void
    {
        $tokens = TripLocationAutocompleteSearch::tokensFromInput('Pucon, Chile');

        $this->assertSame(['Pucon', 'CHL'], $tokens);
    }

    public function test_tokens_normalize_argentina_to_arg(): void
    {
        $tokens = TripLocationAutocompleteSearch::tokensFromInput('Córdoba Argentina');

        $this->assertSame(['Córdoba', 'ARG'], $tokens);
    }
}
