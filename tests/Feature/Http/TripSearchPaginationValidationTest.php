<?php

namespace Tests\Feature\Http;

use Tests\TestCase;

class TripSearchPaginationValidationTest extends TestCase
{
    public function test_search_rejects_non_numeric_page_size_with_422(): void
    {
        $this->getJson('/api/trips?page_size=abc')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['page_size']);
    }

    public function test_search_rejects_malicious_page_size_payload_with_422(): void
    {
        $this->getJson('/api/trips?page_size='.rawurlencode('response.write(9459*9195)'))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['page_size']);
    }

    public function test_search_rejects_non_numeric_page_with_422(): void
    {
        $this->getJson('/api/trips?page=../../../etc/passwd&page_size=20')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['page']);
    }

    public function test_search_accepts_valid_pagination_params(): void
    {
        $this->getJson('/api/trips?page=1&page_size=20')
            ->assertOk()
            ->assertJsonPath('meta.pagination.per_page', 20)
            ->assertJsonPath('meta.pagination.current_page', 1);
    }
}
