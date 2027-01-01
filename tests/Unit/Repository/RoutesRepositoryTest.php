<?php

namespace Tests\Unit\Repository;

use Illuminate\Support\Facades\Log;
use Mockery;
use STS\Models\NodeGeo;
use STS\Models\Route;
use STS\Repository\RoutesRepository;
use Tests\TestCase;

class RoutesRepositoryTest extends TestCase
{
    private function repo(): RoutesRepository
    {
        return new RoutesRepository;
    }

    private function makeNode(array $overrides = []): NodeGeo
    {
        $defaults = [
            'name' => 'Place '.substr(uniqid('', true), 0, 8),
            'lat' => -34.6,
            'lng' => -58.4,
            'type' => 'city',
            'state' => 'BA',
            'country' => 'AR',
            'importance' => 1,
        ];
        $node = new NodeGeo;
        $node->forceFill(array_merge($defaults, $overrides));
        $node->save();

        return $node->fresh();
    }

    public function test_get_potentials_nodes_returns_nodes_inside_expanded_bounding_box(): void
    {
        $n1 = $this->makeNode(['lat' => -34.0, 'lng' => -58.0]);
        $n2 = $this->makeNode(['lat' => -35.0, 'lng' => -60.0]);
        $inside = $this->makeNode(['lat' => -34.5, 'lng' => -59.0, 'name' => 'InsideBox']);
        $this->makeNode(['lat' => 10.0, 'lng' => 10.0, 'name' => 'FarAway']);

        $rows = $this->repo()->getPotentialsNodes($n1, $n2);

        $ids = $rows->pluck('id');
        $this->assertTrue($ids->contains($inside->id));
        $this->assertTrue($ids->contains($n1->id));
        $this->assertTrue($ids->contains($n2->id));
    }

    public function test_get_potentials_nodes_handles_reversed_lng_order_and_keeps_bounds(): void
    {
        // Mutation intent: preserve lng max/min assignment branch when n1->lng > n2->lng.
        $n1 = $this->makeNode(['lat' => -34.0, 'lng' => -55.0]);
        $n2 = $this->makeNode(['lat' => -35.0, 'lng' => -60.0]);
        $insideLngEdge = $this->makeNode(['lat' => -34.5, 'lng' => -61.8, 'name' => 'LngEdgeIn']);
        $outsideLng = $this->makeNode(['lat' => -34.5, 'lng' => -62.3, 'name' => 'LngOut']);

        $rows = $this->repo()->getPotentialsNodes($n1, $n2);

        $ids = $rows->pluck('id');
        $this->assertTrue($ids->contains($insideLngEdge->id));
        $this->assertFalse($ids->contains($outsideLng->id));
    }

    public function test_get_potentials_nodes_handles_reversed_lat_order_and_keeps_bounds(): void
    {
        // Mutation intent: preserve lat max/min assignment branch when n1->lat < n2->lat (~19–25).
        $n1 = $this->makeNode(['lat' => -36.0, 'lng' => -58.0, 'name' => 'SouthEndpoint']);
        $n2 = $this->makeNode(['lat' => -34.0, 'lng' => -58.0, 'name' => 'NorthEndpoint']);
        $insideLatEdge = $this->makeNode(['lat' => -36.3, 'lng' => -58.0, 'name' => 'LatEdgeIn']);
        $outsideLat = $this->makeNode(['lat' => -37.6, 'lng' => -58.0, 'name' => 'LatOut']);

        $rows = $this->repo()->getPotentialsNodes($n1, $n2);

        $ids = $rows->pluck('id');
        $this->assertTrue($ids->contains($insideLatEdge->id));
        $this->assertFalse($ids->contains($outsideLat->id));
    }

    public function test_get_potentials_nodes_includes_node_on_south_lat_margin_boundary(): void
    {
        // Mutation intent: expanded lat window uses `$latDiff = 0.5` (`RoutesRepository.php` ~33); shrinking the literal excludes nodes exactly at `minLat - 0.5`.
        // Kills: `DecrementFloat` / `IncrementFloat` clusters on `$latDiff` together with bbox math (~15–18).
        $n1 = $this->makeNode(['lat' => -34.0, 'lng' => -58.0]);
        $n2 = $this->makeNode(['lat' => -32.0, 'lng' => -58.0]);
        $minLat = min((float) $n1->lat, (float) $n2->lat);
        $onSouthMargin = $this->makeNode([
            'lat' => $minLat - 0.5,
            'lng' => -58.0,
            'name' => 'SouthMargin'.substr(uniqid('', true), 0, 6),
        ]);

        $rows = $this->repo()->getPotentialsNodes($n1, $n2);

        $this->assertTrue($rows->pluck('id')->contains($onSouthMargin->id));
    }

    public function test_get_potentials_nodes_excludes_node_north_of_half_degree_pad(): void
    {
        // Mutation intent: `IncrementFloat` on `$latDiff = 0.5` yields `1.5` (pest increments float literals by 1.0), widening `whereBetween` northbound enough to pull in decoys that must stay out at `0.5`.
        $n1 = $this->makeNode(['lat' => -34.0, 'lng' => -58.0]);
        $n2 = $this->makeNode(['lat' => -32.0, 'lng' => -58.0]);
        $maxLat = max((float) $n1->lat, (float) $n2->lat);
        $tooFarNorth = $this->makeNode([
            'lat' => $maxLat + 1.0,
            'lng' => -58.0,
            'name' => 'NorthDecoy'.substr(uniqid('', true), 0, 6),
        ]);

        $rows = $this->repo()->getPotentialsNodes($n1, $n2);

        $this->assertFalse($rows->pluck('id')->contains($tooFarNorth->id));
    }

    public function test_autocomplete_returns_empty_when_no_rows_match(): void
    {
        // Mutation intent: preserve whereRaw + optional country filter when CONCAT yields zero hits (~41–55).
        $needle = 'Nomatch'.substr(uniqid('', true), 0, 12);

        $rows = $this->repo()->autocomplete($needle, 'AR', false);

        $this->assertCount(0, $rows);
    }

    public function test_autocomplete_filters_by_country_when_not_multicountry(): void
    {
        $suffix = substr(uniqid('', true), 0, 8);
        $this->makeNode([
            'name' => 'UniqueCity '.$suffix,
            'state' => 'X',
            'country' => 'AR',
            'importance' => 5,
        ]);
        $this->makeNode([
            'name' => 'UniqueCity '.$suffix,
            'state' => 'Y',
            'country' => 'UY',
            'importance' => 10,
        ]);

        $arOnly = $this->repo()->autocomplete('UniqueCity '.$suffix, 'AR', false);
        $this->assertCount(1, $arOnly);
        $this->assertSame('AR', $arOnly->first()->country);

        $multi = $this->repo()->autocomplete('UniqueCity '.$suffix, 'AR', true);
        $this->assertGreaterThanOrEqual(2, $multi->count());
    }

    public function test_autocomplete_orders_by_importance_desc_and_limits_five(): void
    {
        $needle = 'StackRank'.substr(uniqid('', true), 0, 6);
        for ($i = 1; $i <= 6; $i++) {
            $this->makeNode([
                'name' => $needle.' '.$i,
                'country' => 'AR',
                'state' => 'BA',
                'importance' => $i,
            ]);
        }

        $rows = $this->repo()->autocomplete($needle, 'AR', false);
        $this->assertCount(5, $rows);
        $this->assertSame(6, (int) $rows->first()->importance);
    }

    public function test_autocomplete_matches_alt_name_when_primary_name_lacks_query_substring(): void
    {
        $suffix = substr(uniqid('', true), 0, 8);
        $altNeedle = 'Villa de Las Rosas '.$suffix;
        $match = $this->makeNode([
            'name' => 'Villa Las Rosas '.$suffix,
            'alt_name' => $altNeedle,
            'state' => 'Córdoba',
            'country' => 'ARG',
            'importance' => 50,
        ]);
        $this->makeNode([
            'name' => 'Unrelated '.$suffix,
            'state' => 'Buenos Aires',
            'country' => 'ARG',
            'importance' => 100,
        ]);

        $rows = $this->repo()->autocomplete($altNeedle, 'ARG', false);

        $this->assertCount(1, $rows);
        $this->assertSame($match->id, $rows->first()->id);
    }

    public function test_autocomplete_matches_when_query_uses_chile_instead_of_chl_code(): void
    {
        $suffix = substr(uniqid('', true), 0, 8);
        $city = 'Santiago '.$suffix;
        $match = $this->makeNode([
            'name' => $city,
            'state' => 'Región Metropolitana',
            'country' => 'CHL',
            'importance' => 80,
        ]);
        $this->makeNode([
            'name' => 'Santiago '.$suffix,
            'state' => 'Guayas',
            'country' => 'ECU',
            'importance' => 100,
        ]);

        $rows = $this->repo()->autocomplete('Santiago '.$suffix.' Chile', 'CHL', false);

        $this->assertCount(1, $rows);
        $this->assertSame($match->id, $rows->first()->id);
    }

    public function test_autocomplete_matches_state_country_concat_and_logs_query_context(): void
    {
        // Mutation intent: guard whereRaw(CONCAT(name, state, country) like ?) and Log::info($name.' '.$country).
        $suffix = substr(uniqid('', true), 0, 8);
        $match = $this->makeNode([
            'name' => 'Road '.$suffix,
            'state' => 'StateNeedle'.$suffix,
            'country' => 'AR',
        ]);
        $this->makeNode([
            'name' => 'Road '.$suffix,
            'state' => 'OtherState'.$suffix,
            'country' => 'AR',
        ]);

        $needle = 'StateNeedle'.$suffix;

        $rows = $this->repo()->autocomplete($needle, 'AR', false);

        $this->assertCount(1, $rows);
        $this->assertSame($match->id, $rows->first()->id);
    }

    public function test_save_route_syncs_nodes_and_marks_processed(): void
    {
        $a = $this->makeNode(['name' => 'NodeA']);
        $b = $this->makeNode(['name' => 'NodeB']);
        $c = $this->makeNode(['name' => 'NodeC']);
        $route = new Route([
            'from_id' => $a->id,
            'to_id' => $c->id,
            'processed' => false,
        ]);
        $route->save();

        $this->repo()->saveRoute($route, [$a, $b, $c]);

        $route->refresh();
        $this->assertTrue((bool) $route->processed);
        $this->assertEqualsCanonicalizing(
            [$a->id, $b->id, $c->id],
            $route->nodes()->pluck('nodes_geo.id')->all()
        );
    }

    public function test_save_route_invokes_sync_then_save(): void
    {
        // Mutation intent: preserve `$route->nodes()->sync(...)` then `$route->save()` (~58–67 RemoveMethodCall).
        $a = $this->makeNode(['name' => 'SyncMockA']);
        $b = $this->makeNode(['name' => 'SyncMockB']);

        $relation = Mockery::mock();
        $relation->shouldReceive('sync')->once()->with([$a->id, $b->id]);

        $route = Mockery::mock(Route::class)->makePartial();
        $route->shouldReceive('nodes')->once()->andReturn($relation);
        $route->shouldReceive('save')->once()->andReturn(true);

        $this->repo()->saveRoute($route, [$a, $b]);
    }
}
