<?php

namespace Tests\Unit\Services;

use STS\Services\RouteViaMerger;
use Tests\TestCase;

class RouteViaMergerTest extends TestCase
{
    public function test_inserts_vias_into_the_segment_after_each_named_point(): void
    {
        $points = [
            ['lat' => -34.6, 'lng' => -58.4, 'address' => 'Buenos Aires'],
            ['lat' => -32.95, 'lng' => -60.65, 'address' => 'Rosario'],
            ['lat' => -31.42, 'lng' => -64.18, 'address' => 'Córdoba'],
        ];

        $merged = RouteViaMerger::merge($points, [
            ['after_point_index' => 0, 'lat' => -33.9, 'lng' => -59.2],
            ['after_point_index' => 0, 'lat' => -33.3, 'lng' => -60.1],
            ['after_point_index' => 1, 'lat' => -32.0, 'lng' => -62.4],
        ]);

        $this->assertSame([
            ['lat' => -34.6, 'lng' => -58.4, 'address' => 'Buenos Aires'],
            ['lat' => -33.9, 'lng' => -59.2],
            ['lat' => -33.3, 'lng' => -60.1],
            ['lat' => -32.95, 'lng' => -60.65, 'address' => 'Rosario'],
            ['lat' => -32.0, 'lng' => -62.4],
            ['lat' => -31.42, 'lng' => -64.18, 'address' => 'Córdoba'],
        ], $merged);
    }

    public function test_drops_vias_that_cannot_shape_the_route(): void
    {
        $points = [
            ['lat' => -34.6, 'lng' => -58.4],
            ['lat' => -31.42, 'lng' => -64.18],
        ];

        $merged = RouteViaMerger::merge($points, [
            ['after_point_index' => 1, 'lat' => -33.0, 'lng' => -60.0],
            ['after_point_index' => -1, 'lat' => -33.1, 'lng' => -60.1],
            ['lat' => -33.2, 'lng' => -60.2],
            ['after_point_index' => 0, 'lat' => 'nope', 'lng' => -60.3],
        ]);

        $this->assertSame($points, $merged);
    }

    public function test_keeps_at_most_eight_vias_in_input_order(): void
    {
        $points = [
            ['lat' => 0, 'lng' => 0],
            ['lat' => 1, 'lng' => 1],
        ];
        $vias = [];
        for ($i = 0; $i < 9; $i++) {
            $vias[] = ['after_point_index' => 0, 'lat' => $i + 0.1, 'lng' => $i + 0.2];
        }

        $merged = RouteViaMerger::merge($points, $vias);

        $this->assertCount(10, $merged);
        $this->assertSame(0.1, $merged[1]['lat']);
        $this->assertSame(7.1, $merged[8]['lat']);
        $this->assertSame(1, $merged[9]['lat']);
    }
}
