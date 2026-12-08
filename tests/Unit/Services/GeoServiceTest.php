<?php

namespace Tests\Unit\Services;

use STS\Services\GeoService;
use Tests\TestCase;

class GeoServiceTest extends TestCase
{
    private GeoService $geo;

    /**
     * Canonical billing polygons — must stay byte-for-byte aligned with {@see GeoService::__construct()}
     * so Infection cannot survive DecrementFloat, IncrementFloat, or RemoveArrayItem
     * on those literals without breaking this contract test.
     *
     * @return list<list<array{0: float, 1: float}>>
     */
    private static function expectedPaidRegionRings(): array
    {
        return [
            [
                [-34.259825, -58.218597],
                [-34.282523, -58.883270],
                [-34.515947, -59.039825],
                [-35.023585, -58.460297],
                [-34.762259, -58.103241],
                [-34.259825, -58.218597],
            ],
            [
                [-32.824045, -60.698163],
                [-32.838470, -60.813519],
                [-32.899602, -60.943295],
                [-33.081596, -60.926816],
                [-33.159807, -60.814206],
                [-33.163256, -60.674130],
                [-33.052825, -60.549161],
                [-33.001012, -60.608212],
                [-32.951474, -60.615079],
                [-32.939950, -60.626065],
                [-32.905367, -60.671384],
                [-32.870771, -60.672757],
                [-32.824045, -60.698163],
            ],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->geo = new GeoService;
    }

    public function test_get_paid_regions_matches_billing_polygon_vertices(): void
    {
        $regions = $this->geo->getPaidRegions();
        $expected = self::expectedPaidRegionRings();

        $this->assertSame(count($expected), count($regions));

        foreach ($expected as $ringIndex => $expectedRing) {
            $this->assertSame(
                count($expectedRing),
                count($regions[$ringIndex]),
                'vertex count for paid region ring '.$ringIndex
            );
            foreach ($expectedRing as $vertexIndex => $expectedVertex) {
                $actualVertex = $regions[$ringIndex][$vertexIndex];
                $this->assertSame(
                    $expectedVertex[0],
                    $actualVertex[0],
                    'lat ring '.$ringIndex.' vertex '.$vertexIndex
                );
                $this->assertSame(
                    $expectedVertex[1],
                    $actualVertex[1],
                    'lng ring '.$ringIndex.' vertex '.$vertexIndex
                );
            }
        }
    }

    public function test_are_points_in_paid_regions_requires_every_point_inside_a_zone(): void
    {
        $inRosario = [-32.95, -60.68];
        $inBuenosAires = [-34.6, -58.45];
        $outside = [0.0, 0.0];

        $this->assertTrue($this->geo->arePointsInPaidRegions([$inRosario, $inBuenosAires]));
        $this->assertFalse($this->geo->arePointsInPaidRegions([$inRosario, $outside]));
    }

    public function test_are_points_in_paid_routes_true_for_configured_region_pair(): void
    {
        $inRosario = [-32.95, -60.68];
        $inBuenosAires = [-34.6, -58.45];

        $this->assertTrue($this->geo->arePointsInPaidRoutes($inRosario, $inBuenosAires));
        $this->assertTrue($this->geo->arePointsInPaidRoutes($inBuenosAires, $inRosario));
        $this->assertFalse($this->geo->arePointsInPaidRoutes($inRosario, [0.0, 0.0]));
    }

    public function test_are_points_in_paid_routes_false_when_only_one_endpoint_is_a_paid_zone(): void
    {
        $inRosario = [-32.95, -60.68];
        $inCordoba = [-31.4, -64.15];

        $this->assertFalse($this->geo->arePointsInPaidRegions([$inRosario, $inCordoba]));
        $this->assertFalse($this->geo->arePointsInPaidRoutes($inRosario, $inCordoba));
        $this->assertFalse($this->geo->doStopsRequireSellado([$inRosario, $inCordoba]));
    }

    public function test_cordoba_and_mar_del_plata_are_not_paid_billing_zones(): void
    {
        $inCordoba = [-31.4, -64.15];
        $inMarDelPlata = [-38.0, -57.6];

        $this->assertFalse($this->geo->isPointInPaidZone($inCordoba));
        $this->assertFalse($this->geo->isPointInPaidZone($inMarDelPlata));
        $this->assertFalse($this->geo->arePointsInPaidRegions([$inCordoba, $inMarDelPlata]));
        $this->assertFalse($this->geo->doStopsRequireSellado([$inCordoba, $inMarDelPlata]));
    }

    public function test_do_stops_require_sellado_requires_two_distinct_stops_in_a_paid_zone(): void
    {
        $inRosario = [-32.95, -60.68];
        $inBuenosAires = [-34.6, -58.45];
        $outside = [0.0, 0.0];

        $this->assertFalse($this->geo->doStopsRequireSellado([]));
        $this->assertFalse($this->geo->doStopsRequireSellado([$outside]));
        $this->assertFalse($this->geo->doStopsRequireSellado([$inRosario]));
        $this->assertFalse($this->geo->doStopsRequireSellado([$inRosario, $outside, $outside]));
        $this->assertTrue($this->geo->doStopsRequireSellado([$inRosario, $inBuenosAires]));
        $this->assertTrue($this->geo->doStopsRequireSellado([$inBuenosAires, $inRosario]));
        $this->assertTrue($this->geo->doStopsRequireSellado([$inRosario, $inBuenosAires, $outside]));
    }

    public function test_do_stops_require_sellado_false_for_pairs_outside_rosario_buenos_aires(): void
    {
        $inRosario = [-32.95, -60.68];
        $inBuenosAires = [-34.6, -58.45];
        $inCordoba = [-31.4, -64.15];
        $inMarDelPlata = [-38.0, -57.6];
        $inFunes = [-32.916, -60.811];

        $this->assertFalse($this->geo->doStopsRequireSellado([$inBuenosAires, $inCordoba]));
        $this->assertFalse($this->geo->doStopsRequireSellado([$inRosario, $inCordoba]));
        $this->assertFalse($this->geo->doStopsRequireSellado([$inBuenosAires, $inMarDelPlata]));
        $this->assertFalse($this->geo->doStopsRequireSellado([$inRosario, $inFunes]));
    }

    public function test_do_stops_require_sellado_false_when_paid_stops_share_the_same_polygon(): void
    {
        $inRosario = [-32.95, -60.68];
        $inFunes = [-32.916, -60.811];
        $inBuenosAires = [-34.6, -58.45];
        $alsoInBuenosAires = [-34.707, -58.392];
        $outside = [0.0, 0.0];

        $this->assertTrue($this->geo->isPointInPaidZone($inRosario));
        $this->assertTrue($this->geo->isPointInPaidZone($inFunes));
        $this->assertTrue($this->geo->isPointInPaidZone($inBuenosAires));
        $this->assertTrue($this->geo->isPointInPaidZone($alsoInBuenosAires));

        $this->assertFalse($this->geo->doStopsRequireSellado([$inRosario, $inFunes]));
        $this->assertFalse($this->geo->doStopsRequireSellado([$inRosario, $inFunes, $outside]));
        $this->assertFalse($this->geo->doStopsRequireSellado([$inBuenosAires, $alsoInBuenosAires]));
    }

    public function test_do_stops_require_sellado_counts_distinct_paid_polygons_not_repeated_stops_in_one(): void
    {
        $inRosario = [-32.95, -60.68];
        $inFunes = [-32.916, -60.811];
        $inSantaFe = [-31.633, -60.700];
        $inBuenosAires = [-34.6, -58.45];

        $this->assertTrue($this->geo->isPointInPaidZone($inRosario));
        $this->assertTrue($this->geo->isPointInPaidZone($inFunes));
        $this->assertFalse($this->geo->isPointInPaidZone($inSantaFe));
        $this->assertTrue($this->geo->isPointInPaidZone($inBuenosAires));

        $this->assertFalse($this->geo->doStopsRequireSellado([$inRosario, $inFunes, $inSantaFe]));
        $this->assertTrue($this->geo->doStopsRequireSellado([$inRosario, $inFunes, $inBuenosAires]));
    }

    /**
     * Costa Atlántica toll polygon — aligned with {@see GeoService::getCostaAtlanticaRegion()}.
     *
     * @return list<array{0: float, 1: float}>
     */
    private static function expectedCostaAtlanticaRing(): array
    {
        return [
            [-38.774986, -58.837985],
            [-38.431856, -59.165297],
            [-36.228709, -57.973536],
            [-35.828869, -56.357778],
            [-38.723572, -56.087942],
            [-38.774986, -58.837985],
        ];
    }

    public function test_get_costa_atlantica_region_matches_polygon_vertices(): void
    {
        $region = $this->geo->getCostaAtlanticaRegion();
        $expected = self::expectedCostaAtlanticaRing();

        $this->assertSame(count($expected), count($region));

        foreach ($expected as $vertexIndex => $expectedVertex) {
            $actualVertex = $region[$vertexIndex];
            $this->assertSame($expectedVertex[0], $actualVertex[0], 'lat vertex '.$vertexIndex);
            $this->assertSame($expectedVertex[1], $actualVertex[1], 'lng vertex '.$vertexIndex);
        }
    }

    public function test_has_exactly_one_stop_in_costa_atlantica_zone_for_coastal_toll_rate(): void
    {
        $sanClementeDelTuyu = [-36.356, -56.723];
        $marDelPlata = [-38.005, -57.542];
        $necochea = [-38.554, -58.734];
        $inRosario = [-32.95, -60.68];
        $outside = [0.0, 0.0];

        $this->assertTrue($this->geo->hasExactlyOneStopInCostaAtlanticaZone([$inRosario, $necochea]));
        $this->assertTrue($this->geo->hasExactlyOneStopInCostaAtlanticaZone([$marDelPlata, $inRosario]));
        $this->assertFalse($this->geo->hasExactlyOneStopInCostaAtlanticaZone([$marDelPlata, $necochea]));
        $this->assertFalse($this->geo->hasExactlyOneStopInCostaAtlanticaZone([$sanClementeDelTuyu, $marDelPlata]));
        $this->assertTrue($this->geo->hasExactlyOneStopInCostaAtlanticaZone([$necochea, $inRosario]));
        $this->assertFalse($this->geo->hasExactlyOneStopInCostaAtlanticaZone([]));
        $this->assertFalse($this->geo->hasExactlyOneStopInCostaAtlanticaZone([$outside]));
        $this->assertFalse($this->geo->hasExactlyOneStopInCostaAtlanticaZone([$inRosario, $outside]));
    }
}
