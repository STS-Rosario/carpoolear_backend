<?php

namespace Tests\Unit\Repository;

use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Mockery;
use STS\Events\Trip\Create as CreateEvent;
use STS\Helpers\SelladoEmptyTripCredit;
use STS\Jobs\CheckTripContributionWithLlm;
use STS\Models\NodeGeo;
use STS\Models\Passenger;
use STS\Models\PaymentAttempt;
use STS\Models\Route;
use STS\Models\RouteCache;
use STS\Models\Trip;
use STS\Models\TripVisibility;
use STS\Models\User;
use STS\Repository\PassengersRepository;
use STS\Repository\TripRepository;
use STS\Services\GeoService;
use STS\Services\MapboxDirectionsRouteService;
use STS\Services\MercadoPagoService;
use Tests\TestCase;

class TripRepositoryTest extends TestCase
{
    private function repo(): TripRepository
    {
        return $this->app->make(TripRepository::class);
    }

    private function makeNode(array $overrides = []): NodeGeo
    {
        $node = new NodeGeo;
        $node->forceFill(array_merge([
            'name' => 'TripN'.substr(uniqid('', true), 0, 6),
            'lat' => -34.5,
            'lng' => -58.5,
            'type' => 'city',
            'state' => 'BA',
            'country' => 'AR',
            'importance' => 1,
        ], $overrides));
        $node->save();

        return $node->fresh();
    }

    private function makeTripRepoPartialForCreate(array $tripInfo, bool $routeNeedsPayment): TripRepository
    {
        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->andReturn($routeNeedsPayment);
        $geoService->shouldReceive('hasExactlyOneStopInCostaAtlanticaZone')->andReturn(false);

        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        /** @var TripRepository $repo */
        $repo = Mockery::mock(
            TripRepository::class,
            [$geoService, $mercadoPagoService, $mapboxService]
        )->makePartial();

        $repo->shouldReceive('getTripInfo')->andReturn($tripInfo);
        $repo->shouldReceive('addPoints')->andReturnNull();
        $repo->shouldReceive('generateTripPath')->andReturnNull();
        $repo->shouldReceive('generateTripFriendVisibility')->andReturnNull();

        return $repo;
    }

    /**
     * @return array{status: 'route', payload: array}|array{status: 'osrm_no_route', payload: array}|array{status: 'osrm_unreachable'}
     */
    private function invokeRequestOsrmForTripInfoCoords(TripRepository $repo, string $coords, string $hashedPoints): array
    {
        $method = new \ReflectionMethod(TripRepository::class, 'requestOsrmForTripInfoCoords');
        $method->setAccessible(true);

        return $method->invoke($repo, $coords, $hashedPoints);
    }

    /**
     * @return array{status: bool, data: array|null, message: string}
     */
    private function invokeStoreTripInfoSuccess(
        TripRepository $repo,
        array $points,
        string $hashedPoints,
        float $distanceInMeters,
        float $duration,
        string $provider
    ): array {
        $method = new \ReflectionMethod(TripRepository::class, 'storeTripInfoSuccess');
        $method->setAccessible(true);

        return $method->invoke($repo, $points, $hashedPoints, $distanceInMeters, $duration, $provider);
    }

    /**
     * @return array{status: bool, data: null, message: string, error_code: string}
     */
    private function invokeRoutingServiceUnavailableResponse(TripRepository $repo): array
    {
        $method = new \ReflectionMethod(TripRepository::class, 'routingServiceUnavailableResponse');
        $method->setAccessible(true);

        return $method->invoke($repo);
    }

    public function test_show_returns_null_for_soft_deleted_trip_when_user_not_admin(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['is_admin' => false])->saveQuietly();
        $trip = Trip::factory()->create(['user_id' => $user->id]);
        $trip->delete();

        $found = $this->repo()->show($user, $trip->id);

        $this->assertNull($found);
    }

    public function test_show_includes_soft_deleted_trip_for_admin(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->saveQuietly();
        $trip = Trip::factory()->create();
        $trip->delete();

        $found = $this->repo()->show($admin, $trip->id);

        $this->assertNotNull($found);
        $this->assertSame($trip->id, $found->id);
        $this->assertNotNull($found->deleted_at);
        $this->assertTrue($found->relationLoaded('user'));
        $this->assertTrue($found->relationLoaded('points'));
        $this->assertTrue($found->relationLoaded('car'));
        $this->assertTrue($found->relationLoaded('passenger'));
        $this->assertTrue($found->relationLoaded('ratings'));
    }

    public function test_show_for_non_admin_eager_loads_user_and_points_only(): void
    {
        // Mutation intent: preserve non-admin show eager-loading of both user and points.
        // Kills: 5282c105ca53e94c, da0260725194a1cd.
        $user = User::factory()->create();
        $user->forceFill(['is_admin' => false])->saveQuietly();
        $trip = Trip::factory()->create(['user_id' => $user->id]);

        $found = $this->repo()->show($user, $trip->id);

        $this->assertNotNull($found);
        $this->assertTrue($found->relationLoaded('user'));
        $this->assertTrue($found->relationLoaded('points'));
    }

    public function test_index_applies_equality_and_operator_criteria(): void
    {
        $u = User::factory()->create();
        Trip::factory()->create(['user_id' => $u->id, 'total_seats' => 3]);
        Trip::factory()->create(['user_id' => $u->id, 'total_seats' => 5]);

        $byUser = $this->repo()->index([['key' => 'user_id', 'value' => $u->id]]);
        $this->assertCount(2, $byUser);

        $largeOnly = $this->repo()->index([
            ['key' => 'user_id', 'value' => $u->id],
            ['key' => 'total_seats', 'op' => '>', 'value' => 4],
        ]);
        $this->assertCount(1, $largeOnly);
        $this->assertSame(5, (int) $largeOnly->first()->total_seats);
    }

    public function test_index_supports_raw_expression_keys_containing_parenthesis(): void
    {
        // Mutation intent: preserve DB::raw branch when criteria key contains '('.
        // Kills: 016f0f4690481e55.
        $u1 = User::factory()->create();
        $u2 = User::factory()->create();
        Trip::factory()->create(['user_id' => $u1->id, 'total_seats' => 1]);
        Trip::factory()->create(['user_id' => $u2->id, 'total_seats' => 4]);

        $rows = $this->repo()->index([
            ['key' => 'YEAR(trip_date)', 'op' => '>', 'value' => 2000],
        ]);

        $this->assertGreaterThanOrEqual(2, $rows->count());
    }

    public function test_index_applies_withs_only_when_requested(): void
    {
        // Mutation intent: preserve withs guard and eager-load call in index().
        // Kills: af11e441e24a3bdf, 3389b1d9a73e51d3.
        $trip = Trip::factory()->create();

        $withoutWiths = $this->repo()->index([['key' => 'id', 'value' => $trip->id]]);
        $this->assertFalse($withoutWiths->first()->relationLoaded('user'));

        $withUser = $this->repo()->index([['key' => 'id', 'value' => $trip->id]], ['user']);
        $this->assertTrue($withUser->first()->relationLoaded('user'));
    }

    public function test_delete_soft_deletes_trip(): void
    {
        $trip = Trip::factory()->create();
        $this->assertTrue($this->repo()->delete($trip));
        $this->assertSoftDeleted('trips', ['id' => $trip->id]);
    }

    public function test_add_points_delete_points_and_generate_trip_path(): void
    {
        $trip = Trip::factory()->create();
        $repo = $this->repo();

        $repo->addPoints($trip, [
            ['lat' => -34.6, 'lng' => -58.4, 'json_address' => ['id' => 501, 'ciudad' => 'Origen']],
            ['lat' => -34.7, 'lng' => -58.5, 'json_address' => ['id' => 502, 'ciudad' => 'Destino']],
        ]);

        $trip->refresh();
        $this->assertCount(2, $trip->points);

        $path = $repo->generateTripPath($trip);
        $this->assertSame('.501.502.', $path);
        $this->assertSame('.501.502.', $trip->fresh()->path);

        $repo->deletePoints($trip);
        $this->assertCount(0, $trip->fresh()->points);
    }

    public function test_add_points_uses_explicit_address_when_provided(): void
    {
        // Mutation intent: preserve `isset($point['address'])` branch so address is taken from payload directly.
        $trip = Trip::factory()->create();
        $repo = $this->repo();

        $repo->addPoints($trip, [[
            'lat' => -10.01,
            'lng' => -20.02,
            'address' => 'Calle explícita 123',
            'json_address' => ['id' => 77, 'ciudad' => 'Ignorada'],
        ]]);

        $saved = $trip->fresh()->points->first();
        $this->assertSame('Calle explícita 123', $saved->address);
    }

    public function test_add_points_reads_ciudad_from_json_encoded_string_json_address(): void
    {
        // Mutation intent: preserve non-array `json_address` branch (`json_decode` + object `ciudad`) in addPoints().
        $trip = Trip::factory()->create();
        $repo = $this->repo();

        $repo->addPoints($trip, [[
            'lat' => -11.11,
            'lng' => -21.21,
            'json_address' => json_encode(['id' => 88, 'ciudad' => 'DesdeJsonString']),
        ]]);

        $saved = $trip->fresh()->points->first();
        $this->assertSame('DesdeJsonString', $saved->address);
        $payload = is_string($saved->json_address)
            ? json_decode($saved->json_address, true, 512, JSON_THROW_ON_ERROR)
            : $saved->json_address;
        $this->assertSame(88, (int) ($payload['id'] ?? 0));
        $this->assertSame('DesdeJsonString', $payload['ciudad'] ?? '');
    }

    public function test_add_points_sets_empty_address_when_json_string_is_invalid(): void
    {
        // Mutation intent: preserve try/catch fallback to empty address when json_decode yields non-object
        // or property access fails (PHP 8 throws Error, not Exception).
        // Kills: f715fdf844c80168 (EmptyStringToNotEmpty on catch assignment).
        $trip = Trip::factory()->create();
        $repo = $this->repo();

        $repo->addPoints($trip, [[
            'lat' => -14.02,
            'lng' => -24.02,
            'json_address' => '{"broken":',
        ]]);

        $saved = $trip->fresh()->points->first();
        $this->assertSame('', $saved->address);
    }

    public function test_add_points_sets_empty_address_when_array_json_address_omits_ciudad(): void
    {
        // Mutation intent: preserve catch when array branch reads missing `ciudad` key (undefined index → Throwable).
        $trip = Trip::factory()->create();
        $repo = $this->repo();

        $repo->addPoints($trip, [[
            'lat' => -15.03,
            'lng' => -25.03,
            'json_address' => ['id' => 42],
        ]]);

        $saved = $trip->fresh()->points->first();
        $this->assertSame('', $saved->address);
    }

    public function test_delete_points_removes_all_rows_for_trip_in_trips_points(): void
    {
        // Mutation intent: preserve `$trip->points()->delete()` mass delete for the trip’s points.
        $trip = Trip::factory()->create();
        $repo = $this->repo();

        $repo->addPoints($trip, [
            ['lat' => -12.0, 'lng' => -22.0, 'json_address' => ['id' => 1, 'ciudad' => 'A']],
            ['lat' => -13.0, 'lng' => -23.0, 'json_address' => ['id' => 2, 'ciudad' => 'B']],
        ]);

        $this->assertSame(2, (int) \DB::table('trips_points')->where('trip_id', $trip->id)->count());

        $repo->deletePoints($trip);

        $this->assertCount(0, $trip->fresh()->points);
        $this->assertSame(0, (int) \DB::table('trips_points')->where('trip_id', $trip->id)->count());
    }

    public function test_generate_trip_path_ignores_zero_or_negative_node_ids(): void
    {
        // Mutation intent: keep strict > 0 node-id filter in generateTripPath().
        // Kills: f1e3920c718877f8, 461b2b2b2014b253, 81ebf36ce14d0d8e.
        $trip = Trip::factory()->create();
        $repo = $this->repo();

        $repo->addPoints($trip, [
            ['lat' => -34.60, 'lng' => -58.40, 'json_address' => ['id' => -5, 'ciudad' => 'Neg']],
            ['lat' => -34.59, 'lng' => -58.39, 'json_address' => ['id' => 0, 'ciudad' => 'Zero']],
            ['lat' => -34.58, 'lng' => -58.38, 'json_address' => ['id' => 2, 'ciudad' => 'Two']],
            ['lat' => -34.57, 'lng' => -58.37, 'json_address' => ['id' => 1, 'ciudad' => 'One']],
        ]);

        $path = $repo->generateTripPath($trip);

        $this->assertSame('.2.1.', $path);
        $this->assertSame('.2.1.', $trip->fresh()->path);
    }

    public function test_simple_price_uses_fuel_config(): void
    {
        Config::set('carpoolear.fuel_price', 2000);

        $price = $this->repo()->simplePrice(5000);

        $this->assertEqualsWithDelta(10000.0, (float) $price, 0.0001);
    }

    public function test_simple_price_returns_zero_for_zero_distance(): void
    {
        // Mutation intent: preserve `distance * fuel_price / 1000` with zero distance boundary.
        Config::set('carpoolear.fuel_price', 999);

        $price = $this->repo()->simplePrice(0);

        $this->assertSame(0.0, (float) $price);
    }

    public function test_get_trip_info_returns_cached_route_data_when_route_cache_row_valid(): void
    {
        // Mutation intent: preserve `if (! $cacheBypass)` cache lookup and early return on RouteCache hit.
        // Kills: 0e3418e2b45fa6dc, 8436b725741c95e3, 0b111388692a64e7.
        Config::set('carpoolear.trip_route_cache_bypass', false);

        $points = [
            ['lat' => -41.123456, 'lng' => -62.987654],
            ['lat' => -41.223456, 'lng' => -62.887654],
        ];

        $routeData = [
            'status' => true,
            'data' => [
                'distance' => 5000.0,
                'duration' => 900.0,
                'recommended_trip_price_cents' => 4321,
            ],
            'message' => 'Route found',
        ];

        RouteCache::query()->create([
            'points' => $points,
            'route_data' => $routeData,
            'expires_at' => now()->addDay(),
        ]);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);

        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        $repo = new TripRepository($geoService, $mercadoPagoService, $mapboxService);

        $result = $repo->getTripInfo($points);

        $this->assertEquals($routeData, $result);
    }

    public function test_get_trip_info_cache_hit_logs_null_expires_and_sparse_route_data_fields(): void
    {
        // Mutation intent: preserve RouteCache validity query, `if ($cachedRoute)` early return, cache HIT
        // `Log::info` payload (null-safe `expires_at`, `??` fields on nested route_data), and no OSRM HTTP.
        // Kills (≈685–702 in 20260428_2310.txt): e.g. a33a8d54aa9eef26, 269d6beb0aa03fa0, 902589d676dfcf05,
        //        be0bcc935d79b59d, c0160af1be00eac3, e8647b8a3ea11433.
        Config::set('carpoolear.trip_route_cache_bypass', false);

        $points = [
            ['lat' => -39.101, 'lng' => -59.201],
            ['lat' => -39.301, 'lng' => -59.401],
        ];
        $hashedPoints = hash('sha256', json_encode($points));

        \DB::table('route_cache')->where('hashed_points', $hashedPoints)->delete();

        $routeData = [
            'status' => false,
            'data' => null,
            'message' => 'Sparse cache row',
        ];

        $row = RouteCache::query()->create([
            'points' => $points,
            'route_data' => $routeData,
            'expires_at' => null,
        ]);
        $row->refresh();

        Http::fake();

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        $repo = new TripRepository($geoService, $mercadoPagoService, $mapboxService);

        $result = $repo->getTripInfo($points);

        $this->assertEquals($routeData, $result);

        Http::assertNothingSent();
    }

    public function test_get_trip_info_cache_hit_logs_iso8601_expires_and_numeric_cached_metrics(): void
    {
        // Mutation intent: preserve `expires_at?->toIso8601String()` and non-null cached_distance_m / cached_duration_s.
        Config::set('carpoolear.trip_route_cache_bypass', false);

        $points = [
            ['lat' => -38.101, 'lng' => -58.201],
            ['lat' => -38.301, 'lng' => -58.401],
        ];
        $hashedPoints = hash('sha256', json_encode($points));

        \DB::table('route_cache')->where('hashed_points', $hashedPoints)->delete();

        $expiresAt = now()->addDays(3)->startOfSecond();
        $routeData = [
            'status' => true,
            'data' => ['distance' => 123.4, 'duration' => 56.7],
            'message' => 'OK',
        ];

        $row = RouteCache::query()->create([
            'points' => $points,
            'route_data' => $routeData,
            'expires_at' => $expiresAt,
        ]);
        $row->refresh();

        Http::fake();

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        $repo = new TripRepository($geoService, $mercadoPagoService, $mapboxService);
        $result = $repo->getTripInfo($points);

        $this->assertEquals($routeData, $result);

        Http::assertNothingSent();
    }

    public function test_get_trip_info_skips_expired_route_cache_and_logs_cache_miss_before_osrm(): void
    {
        // Mutation intent: preserve RouteCache expiry guard (`whereNull` OR `expires_at > now`) so stale rows
        // never hit the early return; flow must reach cache MISS + OSRM + storeTripInfoSuccess.
        Config::set('carpoolear.trip_route_cache_bypass', false);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);
        Config::set('carpoolear.module_max_price_fuel_price', 1300);
        Config::set('carpoolear.module_max_price_kilometer_by_liter', 10);
        Config::set('carpoolear.module_max_price_price_variance_tolls', 0);
        Config::set('carpoolear.module_max_price_price_variance_max_extra', 15);

        $points = [
            ['lat' => -37.505, 'lng' => -57.606],
            ['lat' => -37.606, 'lng' => -57.707],
        ];
        $hashedPoints = hash('sha256', json_encode($points));

        \DB::table('route_cache')->where('hashed_points', $hashedPoints)->delete();

        RouteCache::query()->create([
            'points' => $points,
            'route_data' => [
                'status' => true,
                'data' => ['distance' => 1.0, 'duration' => 1.0],
                'message' => 'stale-expired-row',
            ],
            'expires_at' => now()->subDay(),
        ]);

        $expectedDistance = 88888.0;
        $expectedDuration = 222.0;

        Http::fake([
            '*' => Http::response([
                'code' => 'Ok',
                'routes' => [[
                    'distance' => $expectedDistance,
                    'duration' => $expectedDuration,
                ]],
            ], 200),
        ]);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->andReturn(false);
        $geoService->shouldReceive('hasExactlyOneStopInCostaAtlanticaZone')->andReturn(false);
        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);
        $mapboxService->shouldReceive('isEnabled')->andReturn(false);

        $repo = new TripRepository($geoService, $mercadoPagoService, $mapboxService);

        $result = $repo->getTripInfo($points);

        $this->assertTrue($result['status']);
        $this->assertSame($expectedDistance, (float) $result['data']['distance']);
        $this->assertSame($expectedDuration, (float) $result['data']['duration']);
        $this->assertSame('Route found', $result['message']);

        $this->assertGreaterThanOrEqual(1, count(Http::recorded()));
    }

    public function test_get_trip_info_cache_bypass_ignores_cached_row_and_calls_osrm(): void
    {
        // Mutation intent: preserve cache-bypass else branch and hashed_points logging payload.
        // Kills: f77d59641a69cb82, 9a8cdb4e5cd63213.
        Config::set('carpoolear.trip_route_cache_bypass', true);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);
        Config::set('carpoolear.module_max_price_fuel_price', 1300);
        Config::set('carpoolear.module_max_price_kilometer_by_liter', 10);
        Config::set('carpoolear.module_max_price_price_variance_tolls', 0);
        Config::set('carpoolear.module_max_price_price_variance_max_extra', 15);

        $points = [
            ['lat' => -33.101, 'lng' => -60.201],
            ['lat' => -33.202, 'lng' => -60.302],
        ];

        RouteCache::query()->create([
            'points' => $points,
            'route_data' => [
                'status' => true,
                'data' => ['distance' => 1.0, 'duration' => 1.0],
                'message' => 'cached',
            ],
            'expires_at' => now()->addDay(),
        ]);

        Http::fake([
            '*' => Http::response([
                'code' => 'Ok',
                'routes' => [[
                    'distance' => 12345.0,
                    'duration' => 678.0,
                ]],
            ], 200),
        ]);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->andReturn(false);
        $geoService->shouldReceive('hasExactlyOneStopInCostaAtlanticaZone')->andReturn(false);
        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);
        $mapboxService->shouldReceive('isEnabled')->andReturn(false);

        $repo = new TripRepository($geoService, $mercadoPagoService, $mapboxService);

        $result = $repo->getTripInfo($points);

        $this->assertTrue($result['status']);
        $this->assertSame(12345.0, (float) $result['data']['distance']);
        $this->assertSame(678.0, (float) $result['data']['duration']);
        $this->assertSame('Route found', $result['message']);
    }

    public function test_get_trip_info_logs_request_context_for_long_non_array_input_with_cache_hit(): void
    {
        // Mutation intent: preserve pointsCount ternary/cast and full debug context payload including preview truncation.
        // Kills: 1563863da77829c1, e8acd9d34035f62d, 976b2426fae950ee, 0f03d952d318404e, 00e5848889b379f9,
        //        629c3eabdd90f6e4, 4776f4d8b8e5da4e, 8163c34d58696ce0, f7416879bad499f9, a27c8a6a3e231537,
        //        f91ebeb3882f4f02, 386c3bf9c3745cc5, d08504b5179cd931, e54932e12ac46657, e1f9e3574376ac69,
        //        01452804cdceb277, 249c2e1dde111f8c, b06e80e99f13f1f9, 26b9e34b96b5aa3f, 640a19d6532cb984,
        //        504e4f0fb10d4d2c, 8c763f6d0e3389a7, 0a5fdf2be6214c2e, a079723bb3746a71.
        Config::set('carpoolear.trip_route_cache_bypass', false);

        $points = str_repeat('x', 450);
        $hashedPoints = hash('sha256', json_encode($points));
        $routeData = [
            'status' => true,
            'data' => ['distance' => 77.0, 'duration' => 88.0],
            'message' => 'cached-from-string',
        ];

        \DB::table('route_cache')->insert([
            'points' => json_encode([]),
            'route_data' => json_encode($routeData),
            'expires_at' => now()->addDay(),
            'hashed_points' => $hashedPoints,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        $repo = new TripRepository($geoService, $mercadoPagoService, $mapboxService);

        $result = $repo->getTripInfo($points);

        $this->assertEquals($routeData, $result);
    }

    public function test_get_trip_info_builds_osrm_coords_and_returns_osrm_success_payload(): void
    {
        // Mutation intent: preserve OSRM miss log, coords concat loop and osrm-route success early return path.
        // Kills: 9da9f1812a4bfbc4, bfe5bc3acbce77a9, e3c3b4d9ae2338e3, 3184aa4f26380035, 097f523e9d0f7093,
        //        22d996ef6e87bf03, 5f57d5854dd7bc75, 7c55a80c84bc5322, e0d15319559d5e25, e2ff81a4c1c064d6,
        //        e49aa53b4d20f00f, 0274e8fcd524cd8b, 137bd3e03ec40d42, 14ab95c39ad03b82,
        //        d0aebab113b2de06, 81542e43b09b523e.
        Config::set('carpoolear.trip_route_cache_bypass', true);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);
        Config::set('carpoolear.module_max_price_fuel_price', 1300);
        Config::set('carpoolear.module_max_price_kilometer_by_liter', 10);
        Config::set('carpoolear.module_max_price_price_variance_tolls', 0);
        Config::set('carpoolear.module_max_price_price_variance_max_extra', 15);

        $points = [
            ['lat' => -32.111111, 'lng' => -60.222222],
            ['lat' => -32.333333, 'lng' => -60.444444],
            ['lat' => -32.555555, 'lng' => -60.666666],
        ];
        $expectedCoords = '-60.222222,-32.111111;-60.444444,-32.333333;-60.666666,-32.555555';
        $expectedDistance = 45678.9;
        $expectedDuration = 1234.5;

        Http::fake([
            '*' => Http::response([
                'code' => 'Ok',
                'routes' => [[
                    'distance' => $expectedDistance,
                    'duration' => $expectedDuration,
                ]],
            ], 200),
        ]);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->once()->andReturn(false);
        $geoService->shouldReceive('hasExactlyOneStopInCostaAtlanticaZone')->once()->andReturn(false);
        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);
        $mapboxService->shouldReceive('isEnabled')->andReturn(false);

        $repo = new TripRepository($geoService, $mercadoPagoService, $mapboxService);

        $result = $repo->getTripInfo($points);

        $this->assertTrue($result['status']);
        $this->assertSame($expectedDistance, (float) $result['data']['distance']);
        $this->assertSame($expectedDuration, (float) $result['data']['duration']);
        $this->assertSame('Route found', $result['message']);
        Http::assertSent(function (\Illuminate\Http\Client\Request $request) use ($expectedCoords): bool {
            return str_contains($request->url(), '/route/v1/driving/'.$expectedCoords.'?overview=false&alternatives=true&steps=true');
        });
        $this->assertCount(1, $result['data']['route_options']);
    }

    public function test_get_trip_info_prices_the_route_that_passes_through_vias(): void
    {
        Config::set('carpoolear.trip_route_cache_bypass', true);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);
        Config::set('carpoolear.module_max_price_fuel_price', 1300);
        Config::set('carpoolear.module_max_price_kilometer_by_liter', 10);
        Config::set('carpoolear.module_max_price_price_variance_tolls', 0);
        Config::set('carpoolear.module_max_price_price_variance_max_extra', 15);

        $points = [
            ['lat' => -34.6, 'lng' => -58.4],
            ['lat' => -31.4, 'lng' => -64.2],
        ];
        $vias = [
            ['after_point_index' => 0, 'lat' => -33.0, 'lng' => -60.6],
        ];
        $expectedCoords = '-58.4,-34.6;-60.6,-33;-64.2,-31.4';

        Http::fake([
            '*' => Http::response([
                'code' => 'Ok',
                'routes' => [[
                    'distance' => 180000.0,
                    'duration' => 7200.0,
                ]],
            ], 200),
        ]);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')
            ->once()
            ->with([
                [-34.6, -58.4],
                [-33.0, -60.6],
                [-31.4, -64.2],
            ])
            ->andReturn(false);
        $geoService->shouldReceive('hasExactlyOneStopInCostaAtlanticaZone')->once()->andReturn(false);
        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);
        $mapboxService->shouldReceive('isEnabled')->andReturn(false);

        $repo = new TripRepository($geoService, $mercadoPagoService, $mapboxService);

        $result = $repo->getTripInfo($points, 0, null, $vias);

        $this->assertTrue($result['status']);
        $this->assertSame(180000.0, (float) $result['data']['distance']);
        $this->assertSame(7200.0, (float) $result['data']['duration']);
        Http::assertSent(function (\Illuminate\Http\Client\Request $request) use ($expectedCoords): bool {
            return str_contains($request->url(), '/route/v1/driving/'.$expectedCoords.'?overview=false&alternatives=true&steps=true');
        });
    }

    public function test_get_trip_info_returns_route_options_for_multiple_osrm_routes(): void
    {
        Config::set('carpoolear.trip_route_cache_bypass', true);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);
        Config::set('carpoolear.module_max_price_fuel_price', 1300);
        Config::set('carpoolear.module_max_price_kilometer_by_liter', 10);
        Config::set('carpoolear.module_max_price_price_variance_tolls', 0);
        Config::set('carpoolear.module_max_price_price_variance_max_extra', 15);

        $points = [
            ['lat' => -37.11, 'lng' => -56.85],
            ['lat' => -38.0, 'lng' => -57.55],
        ];

        Http::fake([
            '*' => Http::response([
                'code' => 'Ok',
                'routes' => [
                    ['distance' => 100000.0, 'duration' => 3600.0],
                    ['distance' => 120000.0, 'duration' => 4200.0],
                ],
            ], 200),
        ]);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->andReturn(false);
        $geoService->shouldReceive('hasExactlyOneStopInCostaAtlanticaZone')->andReturn(false);
        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);
        $mapboxService->shouldReceive('isEnabled')->andReturn(false);

        $repo = new TripRepository($geoService, $mercadoPagoService, $mapboxService);

        $result = $repo->getTripInfo($points, 1);

        $this->assertTrue($result['status']);
        $this->assertCount(2, $result['data']['route_options']);
        $this->assertSame(120000.0, (float) $result['data']['distance']);
        $this->assertSame(4200.0, (float) $result['data']['duration']);
        $this->assertSame(1, $result['data']['route_options'][1]['route_index']);
    }

    public function test_get_trip_info_applies_route_index_on_cache_hit_without_new_http(): void
    {
        Config::set('carpoolear.trip_route_cache_bypass', false);

        $points = [
            ['lat' => -37.11, 'lng' => -56.85],
            ['lat' => -38.0, 'lng' => -57.55],
        ];
        $hashedPoints = hash('sha256', json_encode($points));
        $routeData = [
            'status' => true,
            'data' => [
                'distance' => 100000.0,
                'duration' => 3600.0,
                'co2' => 15000.0,
                'route_needs_payment' => false,
                'recommended_trip_price_cents' => 100,
                'maximum_trip_price_cents' => 200,
                'pricing_breakdown' => null,
                'route_options' => [
                    [
                        'route_index' => 0,
                        'distance' => 100000.0,
                        'duration' => 3600.0,
                        'co2' => 15000.0,
                        'route_needs_payment' => false,
                        'recommended_trip_price_cents' => 100,
                        'maximum_trip_price_cents' => 200,
                        'pricing_breakdown' => null,
                    ],
                    [
                        'route_index' => 1,
                        'distance' => 120000.0,
                        'duration' => 4200.0,
                        'co2' => 18000.0,
                        'route_needs_payment' => false,
                        'recommended_trip_price_cents' => 110,
                        'maximum_trip_price_cents' => 220,
                        'pricing_breakdown' => null,
                    ],
                ],
            ],
            'message' => 'Route found',
        ];

        \DB::table('route_cache')->insert([
            'points' => json_encode($points),
            'route_data' => json_encode($routeData),
            'expires_at' => now()->addDay(),
            'hashed_points' => $hashedPoints,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Http::fake(function () {
            $this->fail('OSRM should not be called on cache hit when selecting route index');
        });

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        $repo = new TripRepository($geoService, $mercadoPagoService, $mapboxService);

        $result = $repo->getTripInfo($points, 1);

        $this->assertSame(120000.0, (float) $result['data']['distance']);
        $this->assertSame(110, $result['data']['recommended_trip_price_cents']);
    }

    public function test_get_trip_info_uses_mapbox_fallback_when_osrm_has_no_route(): void
    {
        // Mutation intent: preserve mapbox fallback gate/log/null-check and early return via storeTripInfoSuccess.
        // Kills: 2796ba07e4ff899c, b28740ad124f48d1, c851ab7077b33764, 69aa2299d2e8a744, 690c463c384bb84d,
        //        fda989c9593662e6, 86466b659c77ba3d, f0b108ab86099fb5, e4d3403098efeccc.
        Config::set('carpoolear.trip_route_cache_bypass', true);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);
        Config::set('carpoolear.module_max_price_fuel_price', 1300);
        Config::set('carpoolear.module_max_price_kilometer_by_liter', 10);
        Config::set('carpoolear.module_max_price_price_variance_tolls', 0);
        Config::set('carpoolear.module_max_price_price_variance_max_extra', 15);

        $points = [
            ['lat' => -31.100001, 'lng' => -61.200002],
            ['lat' => -31.300003, 'lng' => -61.400004],
        ];
        $expectedDistance = 23456.7;
        $expectedDuration = 890.1;

        Http::fake([
            '*' => Http::response([
                'code' => 'NoRoute',
                'message' => 'No route found',
                'routes' => [],
            ], 200),
        ]);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->once()->andReturn(false);
        $geoService->shouldReceive('hasExactlyOneStopInCostaAtlanticaZone')->once()->andReturn(false);
        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);
        $mapboxService->shouldReceive('isEnabled')->once()->andReturn(true);
        $mapboxService->shouldReceive('drivingDistanceAndDuration')->once()->with($points)->andReturn([
            'distance' => $expectedDistance,
            'duration' => $expectedDuration,
        ]);

        $repo = new TripRepository($geoService, $mercadoPagoService, $mapboxService);

        $result = $repo->getTripInfo($points);

        $this->assertTrue($result['status']);
        $this->assertSame($expectedDistance, (float) $result['data']['distance']);
        $this->assertSame($expectedDuration, (float) $result['data']['duration']);
        $this->assertSame('Route found', $result['message']);
    }

    public function test_get_trip_info_returns_service_unavailable_when_osrm_unreachable_and_mapbox_disabled(): void
    {
        // Mutation intent: preserve osrm_unreachable guard, warning payload, and early return.
        // Kills: cdde5206d4d0f164, 7e288ac045dd5f87, 06d907bc19d86874, 7bcb0158c95f44a1, 57b3e4498ff0bac9.
        Config::set('carpoolear.trip_route_cache_bypass', false);

        $points = [
            ['lat' => -30.101, 'lng' => -62.201],
            ['lat' => -30.301, 'lng' => -62.401],
        ];
        $hashedPoints = hash('sha256', json_encode($points));

        Http::fake(fn () => throw new \Exception('network down'));

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);
        $mapboxService->shouldReceive('isEnabled')->once()->andReturn(false);

        $repo = new TripRepository($geoService, $mercadoPagoService, $mapboxService);

        $result = $repo->getTripInfo($points);

        $this->assertFalse($result['status']);
        $this->assertNull($result['data']);
        $this->assertSame('routing_service_unavailable', $result['error_code']);
        $this->assertNull(RouteCache::query()->where('hashed_points', $hashedPoints)->first());
    }

    public function test_get_trip_info_returns_not_found_and_caches_fail_response_when_osrm_no_route(): void
    {
        // Mutation intent: preserve no-route payload extraction/logging, fail-response keys, cache write guard, and final return.
        // Kills: db13cb03931665f6, 4cc47adb0ded1625, 15552aeb3d878093, 9188cb912a5be281, e7b00afbc4bb9ab5,
        //        35a723d86c7d9376, aa533d56f6cc8a53, d542d1791f5a8c7b, 5b6bb0d6f3a36824, 457e70cf0c157238,
        //        285eb582a566b4ed, aae7e5e2ed38919d, c6671c30c3dafa0c, c84eefdde872a417, 5e089672117921a5,
        //        1063db96223433cd, 39072298f6adf7ed, fff5a713866a13a8.
        Config::set('carpoolear.trip_route_cache_bypass', false);

        $points = [
            ['lat' => -29.101, 'lng' => -63.201],
            ['lat' => -29.301, 'lng' => -63.401],
        ];
        $hashedPoints = hash('sha256', json_encode($points));

        Http::fake([
            '*' => Http::response([
                'code' => 'NoRoute',
                'message' => 'No route found',
                'routes' => [],
            ], 200),
        ]);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);
        $mapboxService->shouldReceive('isEnabled')->once()->andReturn(false);

        $repo = new TripRepository($geoService, $mercadoPagoService, $mapboxService);

        $result = $repo->getTripInfo($points);

        $this->assertFalse($result['status']);
        $this->assertNull($result['data']);
        $this->assertSame('Route not found', $result['message']);

        $cacheRow = RouteCache::query()->where('hashed_points', $hashedPoints)->first();
        $this->assertNotNull($cacheRow);
        $this->assertSame('Route not found', $cacheRow->route_data['message']);
        $this->assertFalse($cacheRow->route_data['status']);
        $this->assertNull($cacheRow->route_data['data']);
    }

    public function test_get_trip_by_trip_passenger_returns_passenger_by_primary_key(): void
    {
        $trip = Trip::factory()->create();
        $passengerUser = User::factory()->create();
        $p = Passenger::factory()->aceptado()->create([
            'trip_id' => $trip->id,
            'user_id' => $passengerUser->id,
        ]);

        $found = $this->repo()->getTripByTripPassenger($p->id);

        $this->assertNotNull($found);
        $this->assertSame($p->id, $found->id);
        $this->assertSame($trip->id, $found->trip_id);
    }

    public function test_get_trip_by_trip_passenger_returns_null_when_id_not_found(): void
    {
        // Mutation intent: preserve Passenger::where('id', ...)->first() null path for unknown ids.
        $missingId = 999999001;
        $this->assertNull(Passenger::query()->where('id', $missingId)->first());

        $found = $this->repo()->getTripByTripPassenger($missingId);

        $this->assertNull($found);
    }

    public function test_sellado_viaje_reflects_trip_count_and_threshold(): void
    {
        Config::set('carpoolear.module_trip_creation_payment_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_trips_threshold', 2);

        $user = User::factory()->create();
        Trip::factory()->count(1)->create(['user_id' => $user->id]);

        $info = $this->repo()->selladoViaje($user);
        $this->assertTrue($info['trip_creation_payment_enabled']);
        $this->assertSame(2, $info['free_trips_amount']);
        $this->assertSame(1, $info['trips_created_by_user_amount']);
        $this->assertFalse($info['user_over_free_limit']);

        Trip::factory()->create(['user_id' => $user->id]);
        $info2 = $this->repo()->selladoViaje($user);
        $this->assertTrue($info2['user_over_free_limit']);
    }

    public function test_sellado_viaje_reflects_payment_module_disabled(): void
    {
        // Mutation intent: preserve config passthrough for `module_trip_creation_payment_enabled` when false.
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);
        Config::set('carpoolear.module_trip_creation_payment_trips_threshold', 5);

        $user = User::factory()->create();
        Trip::factory()->count(10)->create(['user_id' => $user->id]);

        $info = $this->repo()->selladoViaje($user);

        $this->assertFalse($info['trip_creation_payment_enabled']);
        $this->assertSame(5, $info['free_trips_amount']);
        $this->assertSame(10, $info['trips_created_by_user_amount']);
        $this->assertTrue($info['user_over_free_limit']);
    }

    public function test_sellado_viaje_flags_complimentary_after_empty_paid_trip(): void
    {
        Config::set('carpoolear.module_trip_creation_payment_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_trips_threshold', 2);

        $user = User::factory()->create();
        Trip::factory()->create([
            'user_id' => $user->id,
            'is_passenger' => false,
            'needs_sellado' => true,
            'state' => Trip::STATE_READY,
            'trip_date' => Carbon::now()->subDay(),
        ]);

        $info = $this->repo()->selladoViaje($user);

        $this->assertTrue($info['has_complimentary_sellado']);
    }

    public function test_sellado_viaje_does_not_flag_complimentary_without_empty_paid_trip(): void
    {
        Config::set('carpoolear.module_trip_creation_payment_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_trips_threshold', 2);

        $user = User::factory()->create();
        Trip::factory()->create(['user_id' => $user->id]);

        $info = $this->repo()->selladoViaje($user);

        $this->assertFalse($info['has_complimentary_sellado']);
    }

    public function test_sellado_viaje_flags_club_member_exempt_for_active_members(): void
    {
        Config::set('carpoolear.module_trip_creation_payment_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_trips_threshold', 2);

        $member = User::factory()->create(['monthly_donate' => true]);
        $nonMember = User::factory()->create(['monthly_donate' => false]);

        $this->assertTrue($this->repo()->selladoViaje($member)['club_member_exempt']);
        $this->assertFalse($this->repo()->selladoViaje($nonMember)['club_member_exempt']);
    }

    public function test_build_trip_info_metrics_omits_sellado_for_club_member(): void
    {
        Config::set('carpoolear.module_trip_creation_payment_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_amount_cents', 1800);
        Config::set('carpoolear.module_max_price_fuel_price', 1000);
        Config::set('carpoolear.module_max_price_kilometer_by_liter', 10);
        Config::set('carpoolear.module_max_price_price_variance_max_extra', 15);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->andReturn(true);
        $geoService->shouldReceive('hasExactlyOneStopInCostaAtlanticaZone')->andReturn(false);

        $repo = new TripRepository(
            $geoService,
            Mockery::mock(MercadoPagoService::class),
            Mockery::mock(MapboxDirectionsRouteService::class)
        );

        $member = User::factory()->create(['monthly_donate' => true]);
        $points = [
            ['lat' => -34.6, 'lng' => -58.4],
            ['lat' => -32.9, 'lng' => -60.7],
        ];

        $method = new \ReflectionMethod(TripRepository::class, 'buildTripInfoMetricsForRoute');
        $method->setAccessible(true);
        $metrics = $method->invoke($repo, 100000.0, 3600.0, $points, $member);

        $this->assertFalse($metrics['pricing_breakdown']['includes_sellado']);
        $this->assertSame(0, $metrics['pricing_breakdown']['sellado_cents']);
    }

    public function test_sellado_viaje_counts_canceled_driver_trips_only_when_they_had_passengers(): void
    {
        Config::set('carpoolear.module_trip_creation_payment_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_trips_threshold', 2);

        $user = User::factory()->create();
        $rider = User::factory()->create();

        $emptyCanceled = Trip::factory()->create([
            'user_id' => $user->id,
            'is_passenger' => false,
        ]);
        $emptyCanceled->delete();

        $canceledWithPassenger = Trip::factory()->create([
            'user_id' => $user->id,
            'is_passenger' => false,
        ]);
        Passenger::factory()->aceptado()->create([
            'trip_id' => $canceledWithPassenger->id,
            'user_id' => $rider->id,
        ]);
        $canceledWithPassenger->delete();

        Trip::factory()->create([
            'user_id' => $user->id,
            'is_passenger' => true,
        ])->delete();

        $info = $this->repo()->selladoViaje($user);

        $this->assertSame(1, $info['trips_created_by_user_amount']);
        $this->assertFalse($info['user_over_free_limit']);
    }

    public function test_sellado_viaje_does_not_count_passenger_trips_toward_free_limit(): void
    {
        Config::set('carpoolear.module_trip_creation_payment_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_trips_threshold', 2);

        $user = User::factory()->create();
        Trip::factory()->count(2)->create([
            'user_id' => $user->id,
            'is_passenger' => true,
        ]);

        $info = $this->repo()->selladoViaje($user);

        $this->assertSame(0, $info['trips_created_by_user_amount']);
        $this->assertFalse($info['user_over_free_limit']);
    }

    public function test_get_recent_trips_filters_by_created_at_window(): void
    {
        $user = User::factory()->create();
        $recent = Trip::factory()->create(['user_id' => $user->id]);
        $old = Trip::factory()->create(['user_id' => $user->id]);
        $old->forceFill(['created_at' => Carbon::now()->subDays(3)])->saveQuietly();

        $rows = $this->repo()->getRecentTrips($user->id, 48);

        $this->assertCount(1, $rows);
        $this->assertSame($recent->id, $rows->first()->id);
    }

    public function test_find_duplicate_trip_matches_user_route_datetime_and_passenger_flag(): void
    {
        $user = User::factory()->create();
        $trip = Trip::factory()->create([
            'user_id' => $user->id,
            'from_town' => 'Rosario',
            'to_town' => 'Buenos Aires',
            'trip_date' => Carbon::parse('2028-06-01 09:30:00'),
            'is_passenger' => 0,
        ]);

        $match = $this->repo()->findDuplicateTrip(
            $user->id,
            'Rosario',
            'Buenos Aires',
            '2028-06-01 09:30:00',
            0
        );
        $differentTime = $this->repo()->findDuplicateTrip(
            $user->id,
            'Rosario',
            'Buenos Aires',
            '2028-06-01 10:30:00',
            0
        );

        $this->assertNotNull($match);
        $this->assertSame($trip->id, $match->id);
        $this->assertNull($differentTime);
    }

    public function test_hide_trips_and_unhide_trips_for_sentinel_soft_delete(): void
    {
        $user = User::factory()->create();
        $future = Trip::factory()->create([
            'user_id' => $user->id,
            'trip_date' => Carbon::now()->addWeek(),
            'weekly_schedule' => 0,
        ]);

        $this->repo()->hideTrips($user);

        $future->refresh();
        $this->assertNotNull($future->deleted_at);

        $this->repo()->unhideTrips($user);

        $future->refresh();
        $this->assertNull($future->deleted_at);
    }

    public function test_unhide_trips_does_not_restore_when_trip_date_is_before_now(): void
    {
        // Mutation intent: preserve `where('trip_date', '>=', Carbon::Now())` in unhideTrips (sentinel hide alone is not enough).
        $user = User::factory()->create();
        $pastSentinel = Trip::factory()->create([
            'user_id' => $user->id,
            'trip_date' => Carbon::now()->subMonth(),
            'weekly_schedule' => 0,
        ]);
        $pastSentinel->forceFill(['deleted_at' => '2000-01-01 00:00:00'])->saveQuietly();

        $affected = $this->repo()->unhideTrips($user);

        $this->assertSame(0, (int) $affected);
        $pastSentinel->refresh();
        $this->assertNotNull($pastSentinel->deleted_at);
    }

    public function test_unhide_trips_does_not_restore_regular_soft_delete_without_sentinel_timestamp(): void
    {
        // Mutation intent: preserve exact `where('deleted_at', '2000-01-01 00:00:00')` match for hideTrips sentinel pattern.
        $user = User::factory()->create();
        $trip = Trip::factory()->create([
            'user_id' => $user->id,
            'trip_date' => Carbon::now()->addWeek(),
            'weekly_schedule' => 0,
        ]);
        $trip->delete();

        $affected = $this->repo()->unhideTrips($user);

        $this->assertSame(0, (int) $affected);
        $this->assertSoftDeleted('trips', ['id' => $trip->id]);
    }

    public function test_unhide_trips_returns_number_of_restored_sentinel_hidden_trips(): void
    {
        // Mutation intent: preserve chained query + update return value when multiple rows match unhide criteria.
        $user = User::factory()->create();
        Trip::factory()->create([
            'user_id' => $user->id,
            'trip_date' => Carbon::now()->addDays(3),
            'weekly_schedule' => 0,
        ]);
        Trip::factory()->create([
            'user_id' => $user->id,
            'trip_date' => Carbon::now()->addDays(5),
            'weekly_schedule' => 0,
        ]);

        $this->repo()->hideTrips($user);

        $affected = $this->repo()->unhideTrips($user);

        $this->assertSame(2, (int) $affected);
        $this->assertSame(0, (int) Trip::onlyTrashed()->where('user_id', $user->id)->count());
    }

    public function test_hide_trips_only_soft_deletes_active_scope_trips_via_filter_active_trips(): void
    {
        // Mutation intent: preserve `filterActiveTrips` inside hideTrips so past non-weekly trips are not mass-updated.
        // Kills: e64f2d875a0b1026 (RemoveMethodCall on filterActiveTrips).
        $user = User::factory()->create();
        $future = Trip::factory()->create([
            'user_id' => $user->id,
            'trip_date' => Carbon::now()->addWeek(),
            'weekly_schedule' => 0,
        ]);
        $pastNonWeekly = Trip::factory()->create([
            'user_id' => $user->id,
            'trip_date' => Carbon::now()->subMonth(),
            'weekly_schedule' => 0,
        ]);
        $pastWeekly = Trip::factory()->create([
            'user_id' => $user->id,
            'trip_date' => Carbon::now()->subMonth(),
            'weekly_schedule' => 1,
        ]);

        $affected = $this->repo()->hideTrips($user);

        $this->assertSame(2, (int) $affected);

        $future->refresh();
        $pastNonWeekly->refresh();
        $pastWeekly->refresh();

        $this->assertNotNull($future->deleted_at);
        $this->assertStringStartsWith('2000-01-01', (string) $future->deleted_at);
        $this->assertNull($pastNonWeekly->deleted_at);
        $this->assertNotNull($pastWeekly->deleted_at);
        $this->assertStringStartsWith('2000-01-01', (string) $pastWeekly->deleted_at);
    }

    public function test_share_trip_true_when_other_is_accepted_passenger_on_active_driver_trip(): void
    {
        $driver = User::factory()->create();
        $other = User::factory()->create();
        $trip = Trip::factory()->create([
            'user_id' => $driver->id,
            'trip_date' => Carbon::now()->addDay(),
            'weekly_schedule' => 0,
        ]);
        Passenger::factory()->aceptado()->create([
            'trip_id' => $trip->id,
            'user_id' => $other->id,
        ]);

        $this->assertTrue($this->repo()->shareTrip($driver, $other));
        $this->assertFalse($this->repo()->shareTrip($driver, User::factory()->create()));
    }

    public function test_share_trip_returns_false_when_only_match_is_expired_non_weekly_trip(): void
    {
        // Mutation intent: preserve `filterActiveTrips` in shareTrip so inactive one-off trips never match.
        // Kills: 697e7b3ac4ecb099 (RemoveMethodCall on filterActiveTrips); lines ~642–645 cluster in 20260428_2310.txt.
        $driver = User::factory()->create();
        $other = User::factory()->create();
        $pastTrip = Trip::factory()->create([
            'user_id' => $driver->id,
            'trip_date' => Carbon::now()->subMonth(),
            'weekly_schedule' => 0,
        ]);
        Passenger::factory()->aceptado()->create([
            'trip_id' => $pastTrip->id,
            'user_id' => $other->id,
        ]);

        $this->assertFalse($this->repo()->shareTrip($driver, $other));
    }

    public function test_share_trip_returns_true_for_weekly_schedule_trip_even_when_trip_date_is_past(): void
    {
        // Mutation intent: preserve `trip_date >= now OR weekly_schedule > 0` branch so recurring trips stay shareable.
        $driver = User::factory()->create();
        $other = User::factory()->create();
        $weeklyTrip = Trip::factory()->create([
            'user_id' => $driver->id,
            'trip_date' => Carbon::now()->subWeek(),
            'weekly_schedule' => 1,
        ]);
        Passenger::factory()->aceptado()->create([
            'trip_id' => $weeklyTrip->id,
            'user_id' => $other->id,
        ]);

        $this->assertTrue($this->repo()->shareTrip($driver, $other));
    }

    public function test_get_trips_driver_returns_future_trips_for_user(): void
    {
        $user = User::factory()->create();
        $active = Trip::factory()->create([
            'user_id' => $user->id,
            'trip_date' => Carbon::now()->addDay(),
            'weekly_schedule' => 0,
        ]);
        $later = Trip::factory()->create([
            'user_id' => $user->id,
            'trip_date' => Carbon::now()->addDays(2),
            'weekly_schedule' => 0,
        ]);
        Trip::factory()->create([
            'user_id' => $user->id,
            'trip_date' => Carbon::now()->subDay(),
            'weekly_schedule' => 0,
        ]);
        Trip::factory()->create([
            'user_id' => User::factory()->create()->id,
            'trip_date' => Carbon::now()->addDay(),
            'weekly_schedule' => 0,
        ]);

        $trips = $this->repo()->getTrips($user, $user->id, true);

        $this->assertCount(2, $trips);
        $this->assertSame($active->id, $trips->first()->id);
        $this->assertSame($later->id, $trips->last()->id);
        $this->assertTrue($trips->first()->relationLoaded('user'));
        $this->assertTrue($trips->first()->relationLoaded('points'));
        $this->assertTrue($trips->first()->relationLoaded('passengerAccepted'));
        $this->assertTrue($trips->first()->relationLoaded('car'));
        $this->assertTrue($trips->first()->passengerAccepted->every(
            fn ($p) => $p->relationLoaded('user')
        ));
    }

    public function test_get_trips_passenger_returns_trips_where_user_accepted(): void
    {
        $driver = User::factory()->create();
        $passenger = User::factory()->create();
        $trip = Trip::factory()->create([
            'user_id' => $driver->id,
            'trip_date' => Carbon::now()->addDay(),
        ]);
        $laterAccepted = Trip::factory()->create([
            'user_id' => $driver->id,
            'trip_date' => Carbon::now()->addDays(2),
        ]);
        $deletedAccepted = Trip::factory()->create([
            'user_id' => $driver->id,
            'trip_date' => Carbon::now()->addDays(3),
        ]);
        $deletedAccepted->delete();
        $requestedNotAccepted = Trip::factory()->create([
            'user_id' => $driver->id,
            'trip_date' => Carbon::now()->addDays(4),
        ]);
        $otherPassengerTrip = Trip::factory()->create([
            'user_id' => $driver->id,
            'trip_date' => Carbon::now()->addDays(5),
        ]);

        Passenger::factory()->aceptado()->create([
            'trip_id' => $trip->id,
            'user_id' => $passenger->id,
        ]);
        Passenger::factory()->aceptado()->create([
            'trip_id' => $laterAccepted->id,
            'user_id' => $passenger->id,
        ]);
        Passenger::factory()->aceptado()->create([
            'trip_id' => $deletedAccepted->id,
            'user_id' => $passenger->id,
        ]);
        Passenger::factory()->create([
            'trip_id' => $requestedNotAccepted->id,
            'user_id' => $passenger->id,
            'request_state' => Passenger::STATE_PENDING,
        ]);
        Passenger::factory()->aceptado()->create([
            'trip_id' => $otherPassengerTrip->id,
            'user_id' => User::factory()->create()->id,
        ]);

        $trips = $this->repo()->getTrips($passenger, $passenger->id, false);

        $this->assertCount(2, $trips);
        $this->assertSame($trip->id, $trips->first()->id);
        $this->assertSame($laterAccepted->id, $trips->last()->id);
        $this->assertTrue($trips->first()->relationLoaded('user'));
        $this->assertTrue($trips->first()->relationLoaded('points'));
        $this->assertTrue($trips->first()->relationLoaded('passengerAccepted'));
        $this->assertTrue($trips->first()->relationLoaded('car'));
        $this->assertTrue($trips->first()->passengerAccepted->every(
            fn ($p) => $p->relationLoaded('user')
        ));
    }

    public function test_get_ongoing_trip_returns_driver_trip_within_window(): void
    {
        Trip::query()->forceDelete();
        Passenger::query()->delete();
        Carbon::setTestNow(Carbon::parse('2026-06-02 15:30:00'));
        try {
            $user = User::factory()->create();
            $ongoing = Trip::factory()->create([
                'user_id' => $user->id,
                'trip_date' => Carbon::parse('2026-06-02 16:00:00'),
                'estimated_time' => '01:00',
                'weekly_schedule' => 0,
            ]);
            Trip::factory()->create([
                'user_id' => $user->id,
                'trip_date' => Carbon::parse('2026-06-10 10:00:00'),
                'estimated_time' => '01:00',
                'weekly_schedule' => 0,
            ]);

            $result = $this->repo()->getOngoingTrip($user);

            $this->assertNotNull($result);
            $this->assertSame($ongoing->id, $result->id);
            $this->assertTrue($result->relationLoaded('user'));
            $this->assertTrue($result->relationLoaded('points'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_get_ongoing_trip_returns_passenger_trip_within_window(): void
    {
        Trip::query()->forceDelete();
        Passenger::query()->delete();
        Carbon::setTestNow(Carbon::parse('2026-06-03 10:00:00'));
        try {
            $driver = User::factory()->create();
            $passenger = User::factory()->create();
            $trip = Trip::factory()->create([
                'user_id' => $driver->id,
                'trip_date' => Carbon::parse('2026-06-03 09:30:00'),
                'estimated_time' => '01:00',
                'weekly_schedule' => 0,
            ]);
            Passenger::factory()->aceptado()->create([
                'trip_id' => $trip->id,
                'user_id' => $passenger->id,
            ]);

            $result = $this->repo()->getOngoingTrip($passenger);

            $this->assertNotNull($result);
            $this->assertSame($trip->id, $result->id);
            $this->assertSame($driver->id, $result->user_id);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_get_ongoing_trip_returns_null_when_outside_window(): void
    {
        Trip::query()->forceDelete();
        Passenger::query()->delete();
        Carbon::setTestNow(Carbon::parse('2026-06-02 14:00:00'));
        try {
            $user = User::factory()->create();
            Trip::factory()->create([
                'user_id' => $user->id,
                'trip_date' => Carbon::parse('2026-06-02 16:00:00'),
                'estimated_time' => '01:00',
                'weekly_schedule' => 0,
            ]);

            $this->assertNull($this->repo()->getOngoingTrip($user));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_get_old_trips_excludes_weekly_schedule_and_past_only(): void
    {
        $user = User::factory()->create();
        $past = Trip::factory()->create([
            'user_id' => $user->id,
            'trip_date' => Carbon::now()->subWeek(),
            'weekly_schedule' => 0,
        ]);
        $olderPast = Trip::factory()->create([
            'user_id' => $user->id,
            'trip_date' => Carbon::now()->subWeeks(2),
            'weekly_schedule' => 0,
        ]);
        Trip::factory()->create([
            'user_id' => $user->id,
            'trip_date' => Carbon::now()->subWeek(),
            'weekly_schedule' => Trip::DAY_MONDAY,
        ]);
        Trip::factory()->create([
            'user_id' => $user->id,
            'trip_date' => Carbon::now()->addWeek(),
            'weekly_schedule' => 0,
        ]);

        $trips = $this->repo()->getOldTrips($user, $user->id, true);

        $this->assertCount(2, $trips);
        $this->assertSame($olderPast->id, $trips->first()->id);
        $this->assertSame($past->id, $trips->last()->id);
        $this->assertTrue($trips->first()->relationLoaded('user'));
        $this->assertTrue($trips->first()->relationLoaded('points'));
        $this->assertTrue($trips->first()->relationLoaded('passengerAccepted'));
        $this->assertTrue($trips->first()->relationLoaded('car'));
        $this->assertTrue($trips->first()->passengerAccepted->every(
            fn ($p) => $p->relationLoaded('user')
        ));
    }

    public function test_get_old_trips_passenger_excludes_soft_deleted_trip_even_when_accepted(): void
    {
        // Mutation intent: passenger branch must keep `whereNull('trips.deleted_at')` on the join query.
        // Kills: `Line 389: RemoveMethodCall` (getOldTrips soft-delete guard; line ref before edits may shift).
        $driver = User::factory()->create();
        $passenger = User::factory()->create();
        $past = Trip::factory()->create([
            'user_id' => $driver->id,
            'trip_date' => Carbon::now()->subDay(),
            'weekly_schedule' => 0,
        ]);
        Passenger::factory()->aceptado()->create([
            'trip_id' => $past->id,
            'user_id' => $passenger->id,
        ]);
        $past->delete();

        $rows = $this->repo()->getOldTrips($passenger, $passenger->id, false);

        $this->assertFalse($rows->pluck('id')->contains($past->id));
    }

    public function test_get_old_trips_passenger_filters_by_target_user_id_not_authenticated_user(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $profileUser = User::factory()->create();
        $driver = User::factory()->create();

        $profilePastTrip = Trip::factory()->create([
            'user_id' => $driver->id,
            'trip_date' => Carbon::now()->subDay(),
            'weekly_schedule' => 0,
        ]);
        Passenger::factory()->aceptado()->create([
            'trip_id' => $profilePastTrip->id,
            'user_id' => $profileUser->id,
        ]);

        $adminPastTrip = Trip::factory()->create([
            'user_id' => $driver->id,
            'trip_date' => Carbon::now()->subDays(2),
            'weekly_schedule' => 0,
        ]);
        Passenger::factory()->aceptado()->create([
            'trip_id' => $adminPastTrip->id,
            'user_id' => $admin->id,
        ]);

        $rows = $this->repo()->getOldTrips($admin, $profileUser->id, false);

        $ids = $rows->pluck('id');
        $this->assertTrue($ids->contains($profilePastTrip->id));
        $this->assertFalse($ids->contains($adminPastTrip->id));
    }

    public function test_get_trips_passenger_filters_by_target_user_id_not_authenticated_user(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $profileUser = User::factory()->create();
        $driver = User::factory()->create();

        $profileUpcomingTrip = Trip::factory()->create([
            'user_id' => $driver->id,
            'trip_date' => Carbon::now()->addDay(),
            'weekly_schedule' => 0,
        ]);
        Passenger::factory()->aceptado()->create([
            'trip_id' => $profileUpcomingTrip->id,
            'user_id' => $profileUser->id,
        ]);

        $adminUpcomingTrip = Trip::factory()->create([
            'user_id' => $driver->id,
            'trip_date' => Carbon::now()->addDays(2),
            'weekly_schedule' => 0,
        ]);
        Passenger::factory()->aceptado()->create([
            'trip_id' => $adminUpcomingTrip->id,
            'user_id' => $admin->id,
        ]);

        $rows = $this->repo()->getTrips($admin, $profileUser->id, false);

        $ids = $rows->pluck('id');
        $this->assertTrue($ids->contains($profileUpcomingTrip->id));
        $this->assertFalse($ids->contains($adminUpcomingTrip->id));
    }

    public function test_search_filters_by_user_id_and_paginates(): void
    {
        $owner = User::factory()->create();
        $viewer = User::factory()->create();
        $visible = Trip::factory()->create([
            'user_id' => $owner->id,
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'trip_date' => Carbon::now()->addDay(),
        ]);
        Trip::factory()->create([
            'user_id' => User::factory()->create()->id,
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'trip_date' => Carbon::now()->addDay(),
        ]);

        $page = $this->repo()->search($viewer, [
            'user_id' => $owner->id,
            'page' => 1,
            'page_size' => 5,
        ]);

        $ids = collect($page->items())->pluck('id');
        $this->assertTrue($ids->contains($visible->id));
        $this->assertSame(1, $ids->count());
    }

    public function test_search_applies_is_passenger_filter_and_keeps_routes_eager_loaded(): void
    {
        // Mutation intent: preserve base routes eager load and is_passenger filter in search().
        // Kills: 41b3ff3a3b90d001, 812d135b57a68dc6.
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->saveQuietly();

        $match = Trip::factory()->create([
            'is_passenger' => 1,
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
            'trip_date' => Carbon::now()->addDay(),
        ]);
        Trip::factory()->create([
            'is_passenger' => 0,
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
            'trip_date' => Carbon::now()->addDay(),
        ]);

        $page = $this->repo()->search($admin, [
            'is_passenger' => 'true',
            'page' => 1,
            'page_size' => 10,
        ]);

        $items = collect($page->items());
        $this->assertSame(1, $items->count());
        $this->assertSame($match->id, $items->first()->id);
        $this->assertTrue($items->first()->relationLoaded('routes'));
    }

    public function test_search_with_admin_flag_controls_trashed_and_supports_single_date_bounds(): void
    {
        // Mutation intent: preserve admin-withTrashed gate and from/to date OR-branch handling.
        // Kills: adb8efe4d6d7b5c5, fe67f74c929986cf, 45c5a98301e1e6bc, e38c3f8f43a330bb, 8415cdc00871d360.
        // Fixed dates: freeze late evening UTC so date-only filters stay stable in CI.
        // to_date is inclusive through end of that calendar day.
        $tz = 'UTC';
        $prevTz = date_default_timezone_get();
        Config::set('app.timezone', $tz);
        date_default_timezone_set($tz);
        Carbon::setTestNow(Carbon::parse('2024-06-14 23:55:00', $tz));

        try {
            $admin = User::factory()->create();
            $admin->forceFill(['is_admin' => true])->saveQuietly();

            $fromDate = '2024-06-14';
            $toDate = '2024-06-15';

            $trashed = Trip::factory()->create([
                'friendship_type_id' => Trip::PRIVACY_PUBLIC,
                'state' => Trip::STATE_READY,
                'needs_sellado' => 0,
                'trip_date' => '2024-06-14 23:00:00',
            ]);
            $trashed->delete();

            $future = Trip::factory()->create([
                'friendship_type_id' => Trip::PRIVACY_PUBLIC,
                'state' => Trip::STATE_READY,
                'needs_sellado' => 0,
                'trip_date' => '2024-06-16 10:00:00',
            ]);
            $old = Trip::factory()->create([
                'friendship_type_id' => Trip::PRIVACY_PUBLIC,
                'state' => Trip::STATE_READY,
                'needs_sellado' => 0,
                'trip_date' => '2024-06-10 10:00:00',
            ]);

            $withoutAdminFlag = $this->repo()->search($admin, [
                'from_date' => $fromDate,
                'page' => 1,
                'page_size' => 20,
            ]);
            $withoutIds = collect($withoutAdminFlag->items())->pluck('id');
            $this->assertFalse($withoutIds->contains($trashed->id));
            $this->assertTrue($withoutIds->contains($future->id));

            $withAdminFlag = $this->repo()->search($admin, [
                'is_admin' => 'true',
                'from_date' => $fromDate,
                'to_date' => $toDate,
                'page' => 1,
                'page_size' => 20,
            ]);
            $withIds = collect($withAdminFlag->items())->pluck('id');
            $this->assertTrue($withIds->contains($trashed->id));
            $this->assertFalse($withIds->contains($future->id));
            $this->assertFalse($withIds->contains($old->id));
        } finally {
            Carbon::setTestNow();
            date_default_timezone_set($prevTz);
        }
    }

    public function test_search_applies_from_to_and_strict_date_ordering_paths(): void
    {
        // Mutation intent: preserve from/to date inner guards, where clauses and orderBy calls (including strict date path).
        // Kills: f72a863783d0d92e, 6fdd97778d011e84, a36ebef18814d78d, 444bd49df625259c,
        //        b80f5f470cf3e9c3, 656042282cff9c7f.
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->saveQuietly();

        $older = Trip::factory()->create([
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
            'trip_date' => Carbon::now()->subDays(5),
        ]);
        $withinEarly = Trip::factory()->create([
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
            'trip_date' => Carbon::now()->subDays(1),
        ]);
        $withinLate = Trip::factory()->create([
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
            'trip_date' => Carbon::now()->addHours(2),
        ]);
        $future = Trip::factory()->create([
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
            'trip_date' => Carbon::now()->addDays(3),
        ]);

        $fromOnly = $this->repo()->search($admin, [
            'from_date' => Carbon::now()->subDays(2)->format('Y-m-d'),
            'page' => 1,
            'page_size' => 50,
        ]);
        $fromIds = collect($fromOnly->items())->pluck('id');
        $this->assertFalse($fromIds->contains($older->id));
        $this->assertTrue($fromIds->contains($withinEarly->id));
        $this->assertTrue($fromIds->contains($future->id));

        $toOnly = $this->repo()->search($admin, [
            'to_date' => Carbon::now()->addDay()->format('Y-m-d'),
            'page' => 1,
            'page_size' => 50,
        ]);
        $toIds = collect($toOnly->items())->pluck('id');
        $this->assertTrue($toIds->contains($older->id));
        $this->assertTrue($toIds->contains($withinLate->id));
        $this->assertFalse($toIds->contains($future->id));

        $strictDate = Carbon::now()->subDays(1)->format('Y-m-d');
        $strictEarly = Trip::factory()->create([
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
            'trip_date' => Carbon::parse($strictDate.' 08:00:00'),
        ]);
        $strictLate = Trip::factory()->create([
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
            'trip_date' => Carbon::parse($strictDate.' 19:00:00'),
        ]);

        $strictPage = $this->repo()->search($admin, [
            'date' => $strictDate,
            'strict' => true,
            'page' => 1,
            'page_size' => 50,
        ]);
        $strictItems = collect($strictPage->items())->values();
        $strictIds = $strictItems->pluck('id');
        $this->assertTrue($strictIds->contains($strictEarly->id));
        $this->assertTrue($strictIds->contains($strictLate->id));
        $this->assertTrue($strictItems->search(fn ($t) => $t->id === $strictEarly->id) <
            $strictItems->search(fn ($t) => $t->id === $strictLate->id));
    }

    public function test_search_ignores_empty_from_and_to_date_and_supports_open_ended_bounds(): void
    {
        $tz = 'America/Argentina/Buenos_Aires';
        $prevTz = date_default_timezone_get();
        Config::set('app.timezone', $tz);
        date_default_timezone_set($tz);
        Carbon::setTestNow(Carbon::parse('2026-08-06 12:00:00', $tz));

        try {
            $admin = User::factory()->create();
            $admin->forceFill(['is_admin' => true])->saveQuietly();

            $past = Trip::factory()->create([
                'friendship_type_id' => Trip::PRIVACY_PUBLIC,
                'state' => Trip::STATE_READY,
                'needs_sellado' => 0,
                'trip_date' => Carbon::parse('2026-08-01 10:00:00', $tz),
            ]);
            $mid = Trip::factory()->create([
                'friendship_type_id' => Trip::PRIVACY_PUBLIC,
                'state' => Trip::STATE_READY,
                'needs_sellado' => 0,
                'trip_date' => Carbon::parse('2026-08-10 10:00:00', $tz),
            ]);
            $future = Trip::factory()->create([
                'friendship_type_id' => Trip::PRIVACY_PUBLIC,
                'state' => Trip::STATE_READY,
                'needs_sellado' => 0,
                'trip_date' => Carbon::parse('2026-08-20 10:00:00', $tz),
            ]);

            $emptyRange = $this->repo()->search($admin, [
                'from_date' => '',
                'to_date' => '',
                'page' => 1,
                'page_size' => 50,
            ]);
            $this->assertNotNull($emptyRange);

            $fromOnly = $this->repo()->search($admin, [
                'from_date' => '2026-08-05',
                'to_date' => '',
                'page' => 1,
                'page_size' => 50,
            ]);
            $fromIds = collect($fromOnly->items())->pluck('id');
            $this->assertFalse($fromIds->contains($past->id));
            $this->assertTrue($fromIds->contains($mid->id));
            $this->assertTrue($fromIds->contains($future->id));

            $toOnly = $this->repo()->search($admin, [
                'from_date' => '',
                'to_date' => '2026-08-15',
                'page' => 1,
                'page_size' => 50,
            ]);
            $toIds = collect($toOnly->items())->pluck('id');
            $this->assertTrue($toIds->contains($past->id));
            $this->assertTrue($toIds->contains($mid->id));
            $this->assertFalse($toIds->contains($future->id));
        } finally {
            Carbon::setTestNow();
            date_default_timezone_set($prevTz);
        }
    }

    public function test_search_fuzzy_date_includes_boundary_trips_at_plus_minus_three_days(): void
    {
        // Mutation intent: non-strict `date` search must use `subDays(3)` / `addDays(3)` for the regular window.
        // Kills: `453e4cf88b31d174`, `25d5fb2d4ca2a73a`, `beda51e61eb62f1b`, `8de0b608ffdb3ff8`.
        $tz = 'America/Argentina/Buenos_Aires';
        $prevTz = date_default_timezone_get();
        Config::set('app.timezone', $tz);
        date_default_timezone_set($tz);
        Carbon::setTestNow(Carbon::parse('2026-01-10 12:00:00', $tz));

        try {
            $admin = User::factory()->create();
            $admin->forceFill(['is_admin' => true])->saveQuietly();
            $owner = User::factory()->create();

            $center = Carbon::parse('2026-06-09', $tz)->startOfDay();
            $dateStr = $center->format('Y-m-d');

            $onLower = Trip::factory()->create([
                'user_id' => $owner->id,
                'friendship_type_id' => Trip::PRIVACY_PUBLIC,
                'state' => Trip::STATE_READY,
                'needs_sellado' => 0,
                'weekly_schedule' => 0,
                'trip_date' => $center->copy()->subDays(3)->setTime(12, 0, 0),
            ]);
            $outsideLower = Trip::factory()->create([
                'user_id' => $owner->id,
                'friendship_type_id' => Trip::PRIVACY_PUBLIC,
                'state' => Trip::STATE_READY,
                'needs_sellado' => 0,
                'weekly_schedule' => 0,
                'trip_date' => $center->copy()->subDays(4)->setTime(12, 0, 0),
            ]);
            // `to` is start of day at center+3; inclusive upper bound must be <= that instant (not noon next day).
            $onUpper = Trip::factory()->create([
                'user_id' => $owner->id,
                'friendship_type_id' => Trip::PRIVACY_PUBLIC,
                'state' => Trip::STATE_READY,
                'needs_sellado' => 0,
                'weekly_schedule' => 0,
                'trip_date' => $center->copy()->addDays(3)->startOfDay(),
            ]);
            $outsideUpper = Trip::factory()->create([
                'user_id' => $owner->id,
                'friendship_type_id' => Trip::PRIVACY_PUBLIC,
                'state' => Trip::STATE_READY,
                'needs_sellado' => 0,
                'weekly_schedule' => 0,
                'trip_date' => $center->copy()->addDays(4)->setTime(12, 0, 0),
            ]);

            $page = $this->repo()->search($admin, [
                'user_id' => $owner->id,
                'date' => $dateStr,
                'page' => 1,
                'page_size' => 50,
            ]);
            $ids = collect($page->items())->pluck('id');

            $this->assertTrue($ids->contains($onLower->id));
            $this->assertTrue($ids->contains($onUpper->id));
            $this->assertFalse($ids->contains($outsideLower->id));
            $this->assertFalse($ids->contains($outsideUpper->id));
        } finally {
            Carbon::setTestNow();
            date_default_timezone_set($prevTz);
        }
    }

    public function test_search_fuzzy_date_clamps_lower_window_to_now_so_recent_past_trips_are_excluded(): void
    {
        // Mutation intent: when `date_search - 3 days` is not after `now`, `$from` must be raised to `Carbon::now(...)`.
        // Kills: `0db1229a8b85bd1d`.
        $tz = 'America/Argentina/Buenos_Aires';
        Config::set('app.timezone', $tz);
        Carbon::setTestNow(Carbon::parse('2026-06-15 15:00:00', $tz));

        try {
            $admin = User::factory()->create();
            $admin->forceFill(['is_admin' => true])->saveQuietly();
            $owner = User::factory()->create();

            $dateStr = '2026-06-16';

            $tripInsideNominalSpanBeforeNow = Trip::factory()->create([
                'user_id' => $owner->id,
                'friendship_type_id' => Trip::PRIVACY_PUBLIC,
                'state' => Trip::STATE_READY,
                'needs_sellado' => 0,
                'weekly_schedule' => 0,
                'trip_date' => Carbon::parse('2026-06-14 10:00:00', $tz),
            ]);

            $page = $this->repo()->search($admin, [
                'user_id' => $owner->id,
                'date' => $dateStr,
                'page' => 1,
                'page_size' => 50,
            ]);
            $ids = collect($page->items())->pluck('id');

            $this->assertFalse($ids->contains($tripInsideNominalSpanBeforeNow->id));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_search_fuzzy_date_weekly_or_matches_search_weekday_bit_not_other_days(): void
    {
        // Mutation intent: `pow(2, dayOfWeekIso - 1)` and `(weekly_schedule & ?) > 0` gate weekly rows outside the date span.
        // Kills: `9de469727caf77c9`, `13bca791d6f8c362`, `943b947555f3efbb`, `15e92769177f49d3`, `f6abc70b49d464ad`,
        //        `8426cc232cb4572d`, `4a896c355b323e83`, `f74f670bea1dfc0d`, `ba94c1bb9f1f45e0`,
        //        `4b79fddd09df6ade`, `d4107cd8d2d1121b`.
        $tz = 'America/Argentina/Buenos_Aires';
        Config::set('app.timezone', $tz);
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->saveQuietly();
        $owner = User::factory()->create();

        $wednesday = Carbon::parse('2026-07-08', $tz)->startOfDay();
        $this->assertSame(3, $wednesday->dayOfWeekIso);
        $dateStr = $wednesday->format('Y-m-d');

        $farOutside = Carbon::parse('2026-07-28 09:00:00', $tz);

        $wednesdayOnly = Trip::factory()->create([
            'user_id' => $owner->id,
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
            'weekly_schedule' => Trip::DAY_WEDNESDAY,
            'trip_date' => $farOutside,
        ]);
        $mondayOnly = Trip::factory()->create([
            'user_id' => $owner->id,
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
            'weekly_schedule' => Trip::DAY_MONDAY,
            'trip_date' => $farOutside->copy()->addHour(),
        ]);

        $page = $this->repo()->search($admin, [
            'user_id' => $owner->id,
            'date' => $dateStr,
            'page' => 1,
            'page_size' => 50,
        ]);
        $ids = collect($page->items())->pluck('id');

        $this->assertTrue($ids->contains($wednesdayOnly->id));
        $this->assertFalse($ids->contains($mondayOnly->id));
    }

    public function test_search_fuzzy_date_orders_exact_calendar_match_before_adjacent_day(): void
    {
        // Mutation intent: preserve the relevance `orderBy(DB::Raw("IF(ABS(DATEDIFF(..."))` then `orderBy('trip_date')`.
        // Kills: `168aabcaf2296c6c`, `c233631798837356`, `962413601e70898c`, `3dbfb6643272bfda`, `71e56250960ce44e`,
        //        `9aaf6ee49dcc4ce7`, `ebbacfa376e614e5`, `8ca8062d7fa8d804`.
        $tz = 'America/Argentina/Buenos_Aires';
        $prevTz = date_default_timezone_get();
        Config::set('app.timezone', $tz);
        date_default_timezone_set($tz);
        Carbon::setTestNow(Carbon::parse('2026-01-10 12:00:00', $tz));

        try {
            $admin = User::factory()->create();
            $admin->forceFill(['is_admin' => true])->saveQuietly();
            $owner = User::factory()->create();

            $center = Carbon::parse('2026-06-11', $tz)->startOfDay();
            $dateStr = $center->format('Y-m-d');

            $sameDayEarly = Trip::factory()->create([
                'user_id' => $owner->id,
                'friendship_type_id' => Trip::PRIVACY_PUBLIC,
                'state' => Trip::STATE_READY,
                'needs_sellado' => 0,
                'weekly_schedule' => 0,
                'trip_date' => $center->copy()->setTime(7, 0, 0),
            ]);
            $sameDayLate = Trip::factory()->create([
                'user_id' => $owner->id,
                'friendship_type_id' => Trip::PRIVACY_PUBLIC,
                'state' => Trip::STATE_READY,
                'needs_sellado' => 0,
                'weekly_schedule' => 0,
                'trip_date' => $center->copy()->setTime(18, 0, 0),
            ]);
            $nextDay = Trip::factory()->create([
                'user_id' => $owner->id,
                'friendship_type_id' => Trip::PRIVACY_PUBLIC,
                'state' => Trip::STATE_READY,
                'needs_sellado' => 0,
                'weekly_schedule' => 0,
                'trip_date' => $center->copy()->addDay()->setTime(8, 0, 0),
            ]);

            $page = $this->repo()->search($admin, [
                'user_id' => $owner->id,
                'date' => $dateStr,
                'page' => 1,
                'page_size' => 50,
            ]);
            $items = collect($page->items())->values();
            $subset = $items->filter(
                fn ($t) => in_array($t->id, [$sameDayEarly->id, $sameDayLate->id, $nextDay->id], true)
            )->values();

            $this->assertCount(3, $subset);
            $this->assertSame(
                [$sameDayEarly->id, $sameDayLate->id, $nextDay->id],
                $subset->pluck('id')->all()
            );
        } finally {
            Carbon::setTestNow();
            date_default_timezone_set($prevTz);
        }
    }

    public function test_search_weekly_schedule_uses_bitwise_filter_and_orders_by_trip_date(): void
    {
        // Mutation intent: preserve weekly-schedule bitwise whereRaw and ordering branch in search().
        // Kills: 48d9371fc12ff975, 766b751ecf371bed, c03ae62dc7ac4fa3.
        $earlyMatch = Trip::factory()->create([
            'weekly_schedule' => Trip::DAY_MONDAY | Trip::DAY_WEDNESDAY,
            'trip_date' => Carbon::now()->subDays(2),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);
        $lateMatch = Trip::factory()->create([
            'weekly_schedule' => Trip::DAY_MONDAY,
            'trip_date' => Carbon::now()->addDays(2),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);
        Trip::factory()->create([
            'weekly_schedule' => Trip::DAY_FRIDAY,
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);

        $page = $this->repo()->search(null, [
            'weekly_schedule' => (string) Trip::DAY_MONDAY,
            'page' => 1,
            'page_size' => 20,
        ]);

        $items = collect($page->items())->values();
        $ids = $items->pluck('id');
        $this->assertTrue($ids->contains($earlyMatch->id));
        $this->assertTrue($ids->contains($lateMatch->id));
        $this->assertSame(2, $ids->count());
        $this->assertSame($earlyMatch->id, $items->first()->id);
        $this->assertSame($lateMatch->id, $items->last()->id);
    }

    public function test_search_default_branch_filters_active_unless_history_and_orders_by_trip_date(): void
    {
        // Mutation intent: preserve default history guard, filterActiveTrips call and date ordering in search().
        // Kills: e730140a0b60256a, 6ccb38ae02344061, be6f1f4ef1b631d6, e3727bfc495d0726.
        $future = Trip::factory()->create([
            'trip_date' => Carbon::now()->addDay(),
            'weekly_schedule' => 0,
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);
        $weeklyPast = Trip::factory()->create([
            'trip_date' => Carbon::now()->subDays(3),
            'weekly_schedule' => Trip::DAY_MONDAY,
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);
        $pastNonWeekly = Trip::factory()->create([
            'trip_date' => Carbon::now()->subDays(2),
            'weekly_schedule' => 0,
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);

        $defaultPage = $this->repo()->search(null, ['page' => 1, 'page_size' => 20]);
        $defaultItems = collect($defaultPage->items())->values();
        $defaultIds = $defaultItems->pluck('id');
        $this->assertTrue($defaultIds->contains($future->id));
        $this->assertTrue($defaultIds->contains($weeklyPast->id));
        $this->assertFalse($defaultIds->contains($pastNonWeekly->id));
        $this->assertSame($weeklyPast->id, $defaultItems->first()->id);
        $this->assertSame($future->id, $defaultItems->last()->id);

        $historyPage = $this->repo()->search(null, ['history' => true, 'page' => 1, 'page_size' => 20]);
        $historyIds = collect($historyPage->items())->pluck('id');
        $this->assertTrue($historyIds->contains($pastNonWeekly->id));
    }

    public function test_search_with_null_user_hides_unpaid_sellado_trips(): void
    {
        $restricted = Trip::factory()->create([
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_AWAITING_PAYMENT,
            'needs_sellado' => 1,
        ]);
        $visible = Trip::factory()->create([
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);

        $page = $this->repo()->search(null, ['page' => 1, 'page_size' => 20]);
        $ids = collect($page->items())->pluck('id');

        $this->assertFalse($ids->contains($restricted->id));
        $this->assertTrue($ids->contains($visible->id));
    }

    public function test_search_admin_hides_other_users_unpaid_sellado_trips(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->saveQuietly();
        $owner = User::factory()->create();

        $otherUnpaid = Trip::factory()->create([
            'user_id' => $owner->id,
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_AWAITING_PAYMENT,
            'needs_sellado' => 1,
        ]);
        $otherReady = Trip::factory()->create([
            'user_id' => $owner->id,
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);

        $page = $this->repo()->search($admin, ['is_admin' => 'true', 'page' => 1, 'page_size' => 20]);
        $ids = collect($page->items())->pluck('id');

        $this->assertFalse($ids->contains($otherUnpaid->id));
        $this->assertTrue($ids->contains($otherReady->id));
    }

    public function test_search_user_scope_keeps_owner_unpaid_trip_and_hides_other_unpaid_trip(): void
    {
        // Mutation intent: preserve unpaid-sellado owner visibility where-clause and owner predicate.
        // Kills: 4474a4cffd3d8291, 503862ec6c4c74f2.
        $viewer = User::factory()->create();
        $other = User::factory()->create();

        $ownRestricted = Trip::factory()->create([
            'user_id' => $viewer->id,
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_AWAITING_PAYMENT,
            'needs_sellado' => 1,
        ]);
        $otherRestricted = Trip::factory()->create([
            'user_id' => $other->id,
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_AWAITING_PAYMENT,
            'needs_sellado' => 1,
        ]);

        $page = $this->repo()->search($viewer, ['page' => 1, 'page_size' => 20]);
        $ids = collect($page->items())->pluck('id');

        $this->assertTrue($ids->contains($ownRestricted->id));
        $this->assertFalse($ids->contains($otherRestricted->id));
    }

    public function test_search_non_admin_applies_privacy_visibility_filter_but_admin_bypasses_it(): void
    {
        // Mutation intent: preserve non-admin gate and nested privacy filter block in search().
        // Kills: 4a586973694e66f8, e0723334fdd539f6, e8e8ec49e4a53995, 73e03ed3b8f621e0, a75ddf8beaf6a200.
        $viewer = User::factory()->create();
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->saveQuietly();

        $publicTrip = Trip::factory()->create([
            'user_id' => $owner->id,
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);
        $privateHidden = Trip::factory()->create([
            'user_id' => $owner->id,
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_FRIENDS,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);
        $privateVisible = Trip::factory()->create([
            'user_id' => $owner->id,
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_FOF,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);
        TripVisibility::query()->create([
            'user_id' => $viewer->id,
            'trip_id' => $privateVisible->id,
        ]);

        $viewerPage = $this->repo()->search($viewer, ['page' => 1, 'page_size' => 30]);
        $viewerIds = collect($viewerPage->items())->pluck('id');
        $this->assertTrue($viewerIds->contains($publicTrip->id));
        $this->assertTrue($viewerIds->contains($privateVisible->id));
        $this->assertFalse($viewerIds->contains($privateHidden->id));

        $adminPage = $this->repo()->search($admin, ['is_admin' => 'true', 'page' => 1, 'page_size' => 30]);
        $adminIds = collect($adminPage->items())->pluck('id');
        $this->assertTrue($adminIds->contains($privateHidden->id));
    }

    public function test_search_non_admin_applies_state_and_owner_visibility_subclauses(): void
    {
        // Mutation intent: preserve non-admin nested where clauses for state/public-owner visibility.
        // Kills: 92a2e80bb1a380af, 94aeb181cd5cc635, e92743782077c92f, 4150b4f8c0e25d3c.
        $viewer = User::factory()->create();
        $other = User::factory()->create();

        $ownAwaiting = Trip::factory()->create([
            'user_id' => $viewer->id,
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_FRIENDS,
            'state' => Trip::STATE_AWAITING_PAYMENT,
            'needs_sellado' => 1,
        ]);
        $otherAwaiting = Trip::factory()->create([
            'user_id' => $other->id,
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_AWAITING_PAYMENT,
            'needs_sellado' => 1,
        ]);
        $otherReadyPublic = Trip::factory()->create([
            'user_id' => $other->id,
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);

        $page = $this->repo()->search($viewer, ['page' => 1, 'page_size' => 30]);
        $ids = collect($page->items())->pluck('id');

        $this->assertTrue($ids->contains($ownAwaiting->id));
        $this->assertTrue($ids->contains($otherReadyPublic->id));
        $this->assertFalse($ids->contains($otherAwaiting->id));
    }

    public function test_search_with_origin_and_destination_ids_filters_by_path_patterns(): void
    {
        // Mutation intent: preserve origin+destination branch and both path LIKE patterns.
        // Kills: d98c00d01c671152, 34e9ab946097227e, 5debf278b16d4de1, 7a81862f468ba059, 86ba949ffb10ff4b.
        $direct = Trip::factory()->create([
            'path' => '.10.20.',
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);
        $withStops = Trip::factory()->create([
            'path' => '.10.15.18.20.',
            'trip_date' => Carbon::now()->addDays(2),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);
        Trip::factory()->create([
            'path' => '.20.10.',
            'trip_date' => Carbon::now()->addDays(3),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);

        $page = $this->repo()->search(null, [
            'origin_id' => '10',
            'destination_id' => '20',
            'page' => 1,
            'page_size' => 30,
        ]);
        $ids = collect($page->items())->pluck('id');

        $this->assertTrue($ids->contains($direct->id));
        $this->assertTrue($ids->contains($withStops->id));
        $this->assertSame(2, $ids->count());
    }

    public function test_search_with_origin_or_destination_id_filters_using_routes_relation(): void
    {
        // Mutation intent: preserve origin-only and destination-only route whereHas filters.
        // Kills: 43bb9e39680b0bca, 9e993977d9bc3a2f, acd6de4470f85e62, 09303e1e4d50988f.
        $originTarget = 301;
        $destinationTarget = 909;

        $routeOriginMatch = Route::query()->create(['from_id' => $originTarget, 'to_id' => 700]);
        $routeOriginMiss = Route::query()->create(['from_id' => 123, 'to_id' => 700]);
        $routeDestinationMatch = Route::query()->create(['from_id' => 800, 'to_id' => $destinationTarget]);
        $routeDestinationMiss = Route::query()->create(['from_id' => 800, 'to_id' => 404]);

        $originMatchTrip = Trip::factory()->create([
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);
        $originMissTrip = Trip::factory()->create([
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);
        $destinationMatchTrip = Trip::factory()->create([
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);
        $destinationMissTrip = Trip::factory()->create([
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);

        $originMatchTrip->routes()->sync([$routeOriginMatch->id]);
        $originMissTrip->routes()->sync([$routeOriginMiss->id]);
        $destinationMatchTrip->routes()->sync([$routeDestinationMatch->id]);
        $destinationMissTrip->routes()->sync([$routeDestinationMiss->id]);

        $originPage = $this->repo()->search(null, [
            'origin_id' => (string) $originTarget,
            'page' => 1,
            'page_size' => 30,
        ]);
        $originIds = collect($originPage->items())->pluck('id');
        $this->assertTrue($originIds->contains($originMatchTrip->id));
        $this->assertFalse($originIds->contains($originMissTrip->id));

        $destinationPage = $this->repo()->search(null, [
            'destination_id' => (string) $destinationTarget,
            'page' => 1,
            'page_size' => 30,
        ]);
        $destinationIds = collect($destinationPage->items())->pluck('id');
        $this->assertTrue($destinationIds->contains($destinationMatchTrip->id));
        $this->assertFalse($destinationIds->contains($destinationMissTrip->id));
    }

    public function test_search_eager_loads_full_relation_bundle_on_results(): void
    {
        // Mutation intent: preserve final search eager-load bundle before pagination.
        // Kills: 118c42b7eff9cc5c, 25abd04f763b5a85, 2f94cd00d41ddd88, 10d289a5ac31750f,
        //        e770bddfccf0a6de, 3518385e3e63f800, c9ab669d96c569d8, b353ad2c4f16d77d.
        $owner = User::factory()->create();
        $trip = Trip::factory()->create([
            'user_id' => $owner->id,
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);

        $page = $this->repo()->search(null, [
            'user_id' => $owner->id,
            'page' => 1,
            'page_size' => 10,
        ]);
        $item = collect($page->items())->firstWhere('id', $trip->id);

        $this->assertNotNull($item);
        $this->assertTrue($item->relationLoaded('user'));
        $this->assertTrue($item->relationLoaded('points'));
        $this->assertTrue($item->relationLoaded('passenger'));
        $this->assertTrue($item->relationLoaded('passengerAccepted'));
        $this->assertTrue($item->relationLoaded('car'));
        $this->assertTrue($item->relationLoaded('ratings'));
        $this->assertTrue($item->user->relationLoaded('accounts'));
    }

    public function test_search_eager_loads_passenger_accepted_user_to_avoid_n_plus_one(): void
    {
        // Mutation intent: preserve passengerAccepted.user eager load in search() results
        // so TripTransformer doesn't trigger a lazy-loaded query per accepted passenger.
        $owner = User::factory()->create();
        $passengerUser = User::factory()->create();
        $trip = Trip::factory()->create([
            'user_id' => $owner->id,
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);
        Passenger::query()->create([
            'user_id' => $passengerUser->id,
            'trip_id' => $trip->id,
            'passenger_type' => Passenger::TYPE_PASAJERO,
            'request_state' => Passenger::STATE_ACCEPTED,
            'canceled_state' => null,
        ]);

        $page = $this->repo()->search(null, [
            'user_id' => $owner->id,
            'page' => 1,
            'page_size' => 10,
        ]);
        $item = collect($page->items())->firstWhere('id', $trip->id);

        $this->assertNotNull($item);
        $this->assertTrue($item->relationLoaded('passengerAccepted'));
        $this->assertCount(1, $item->passengerAccepted);
        $this->assertTrue($item->passengerAccepted->first()->relationLoaded('user'));
    }

    public function test_search_origin_geo_filter_requires_both_coords_and_uses_default_radius(): void
    {
        // Mutation intent: preserve origin_lat+origin_lng guard and whereLocation origin filter call.
        // Kills: 437c5d733842c7e5, ec24c222f23d095b.
        $owner = User::factory()->create();
        $baseLat = 0.0;
        $baseLng = 0.0;
        $deltaFor1000_5m = (1000.5 / 6371000.0) * (180.0 / M_PI);

        $insideDefault = Trip::factory()->create([
            'user_id' => $owner->id,
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);
        $insideDefault->points()->create([
            'address' => 'origin-near',
            'json_address' => ['id' => 1, 'ciudad' => 'Near'],
            'lat' => $baseLat,
            'lng' => $baseLng,
        ]);
        $insideDefault->points()->create([
            'address' => 'destination',
            'json_address' => ['id' => 2, 'ciudad' => 'Dest'],
            'lat' => 1.0,
            'lng' => 1.0,
        ]);

        $outsideDefault = Trip::factory()->create([
            'user_id' => $owner->id,
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);
        $outsideDefault->points()->create([
            'address' => 'origin-1000.5m',
            'json_address' => ['id' => 3, 'ciudad' => 'Edge'],
            'lat' => $deltaFor1000_5m,
            'lng' => $baseLng,
        ]);
        $outsideDefault->points()->create([
            'address' => 'destination',
            'json_address' => ['id' => 4, 'ciudad' => 'Dest'],
            'lat' => 1.0,
            'lng' => 1.0,
        ]);

        $withBothCoords = $this->repo()->search(null, [
            'user_id' => $owner->id,
            'origin_lat' => $baseLat,
            'origin_lng' => $baseLng,
            'page' => 1,
            'page_size' => 30,
        ]);
        $withBothIds = collect($withBothCoords->items())->pluck('id');
        $this->assertTrue($withBothIds->contains($insideDefault->id));
        $this->assertFalse($withBothIds->contains($outsideDefault->id));

        $withMissingLng = $this->repo()->search(null, [
            'user_id' => $owner->id,
            'origin_lat' => $baseLat,
            'page' => 1,
            'page_size' => 30,
        ]);
        $withMissingLngIds = collect($withMissingLng->items())->pluck('id');
        $this->assertTrue($withMissingLngIds->contains($insideDefault->id));
        $this->assertTrue($withMissingLngIds->contains($outsideDefault->id));
    }

    public function test_search_geo_filters_use_custom_radius_for_origin_and_destination(): void
    {
        // Mutation intent: preserve origin/destination radio override and whereLocation calls.
        // Kills: 60ea7ce4b478ef76, 4b04e2ea570750c1, c3690705b6358360, e2221c4cb194b0fe.
        $owner = User::factory()->create();
        $baseLat = 0.0;
        $baseLng = 0.0;
        $deltaFor3000m = (3000.0 / 6371000.0) * (180.0 / M_PI);

        $originNear = Trip::factory()->create([
            'user_id' => $owner->id,
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);
        $originNear->points()->create([
            'address' => 'origin-near',
            'json_address' => ['id' => 10, 'ciudad' => 'Near'],
            'lat' => $baseLat,
            'lng' => $baseLng,
        ]);
        $originNear->points()->create([
            'address' => 'destination',
            'json_address' => ['id' => 11, 'ciudad' => 'Dest'],
            'lat' => 5.0,
            'lng' => 5.0,
        ]);

        $originFar = Trip::factory()->create([
            'user_id' => $owner->id,
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);
        $originFar->points()->create([
            'address' => 'origin-far',
            'json_address' => ['id' => 12, 'ciudad' => 'Far'],
            'lat' => $deltaFor3000m,
            'lng' => $baseLng,
        ]);
        $originFar->points()->create([
            'address' => 'destination',
            'json_address' => ['id' => 13, 'ciudad' => 'Dest'],
            'lat' => 5.0,
            'lng' => 5.0,
        ]);

        $originDefault = $this->repo()->search(null, [
            'user_id' => $owner->id,
            'origin_lat' => $baseLat,
            'origin_lng' => $baseLng,
            'page' => 1,
            'page_size' => 30,
        ]);
        $originDefaultIds = collect($originDefault->items())->pluck('id');
        $this->assertFalse($originDefaultIds->contains($originFar->id));

        $originWide = $this->repo()->search(null, [
            'user_id' => $owner->id,
            'origin_lat' => $baseLat,
            'origin_lng' => $baseLng,
            'origin_radio' => 5000,
            'page' => 1,
            'page_size' => 30,
        ]);
        $originWideIds = collect($originWide->items())->pluck('id');
        $this->assertTrue($originWideIds->contains($originFar->id));

        $destinationNear = Trip::factory()->create([
            'user_id' => $owner->id,
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);
        $destinationNear->points()->create([
            'address' => 'origin',
            'json_address' => ['id' => 14, 'ciudad' => 'Origin'],
            'lat' => -5.0,
            'lng' => -5.0,
        ]);
        $destinationNear->points()->create([
            'address' => 'destination-near',
            'json_address' => ['id' => 15, 'ciudad' => 'DestNear'],
            'lat' => $baseLat,
            'lng' => $baseLng,
        ]);

        $destinationFar = Trip::factory()->create([
            'user_id' => $owner->id,
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);
        $destinationFar->points()->create([
            'address' => 'origin',
            'json_address' => ['id' => 16, 'ciudad' => 'Origin'],
            'lat' => -5.0,
            'lng' => -5.0,
        ]);
        $destinationFar->points()->create([
            'address' => 'destination-far',
            'json_address' => ['id' => 17, 'ciudad' => 'DestFar'],
            'lat' => $deltaFor3000m,
            'lng' => $baseLng,
        ]);

        $destinationDefault = $this->repo()->search(null, [
            'user_id' => $owner->id,
            'destination_lat' => $baseLat,
            'destination_lng' => $baseLng,
            'page' => 1,
            'page_size' => 30,
        ]);
        $destinationDefaultIds = collect($destinationDefault->items())->pluck('id');
        $this->assertTrue($destinationDefaultIds->contains($destinationNear->id));
        $this->assertFalse($destinationDefaultIds->contains($destinationFar->id));

        $destinationWide = $this->repo()->search(null, [
            'user_id' => $owner->id,
            'destination_lat' => $baseLat,
            'destination_lng' => $baseLng,
            'destination_radio' => 5000,
            'page' => 1,
            'page_size' => 30,
        ]);
        $destinationWideIds = collect($destinationWide->items())->pluck('id');
        $this->assertTrue($destinationWideIds->contains($destinationFar->id));

        $destinationMissingLng = $this->repo()->search(null, [
            'user_id' => $owner->id,
            'destination_lat' => $baseLat,
            'page' => 1,
            'page_size' => 30,
        ]);
        $destinationMissingLngIds = collect($destinationMissingLng->items())->pluck('id');
        $this->assertTrue($destinationMissingLngIds->contains($destinationNear->id));
        $this->assertTrue($destinationMissingLngIds->contains($destinationFar->id));
    }

    public function test_where_location_origin_filters_using_first_point_only(): void
    {
        // Mutation intent: preserve whereLocation whereHas + origin min-point selector + distance raw clause.
        // Kills: 5756b28e7b58afd3, 24c2b1265c4701e0, 3893054afa515eff, 615998a13b0f52b3, cea9620ede65aaa8.
        $owner = User::factory()->create();
        $baseLat = 0.0;
        $baseLng = 0.0;
        $deltaFor3000m = (3000.0 / 6371000.0) * (180.0 / M_PI);

        $originNearFirst = Trip::factory()->create([
            'user_id' => $owner->id,
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);
        $originNearFirst->points()->create([
            'address' => 'first-near',
            'json_address' => ['id' => 20, 'ciudad' => 'Near'],
            'lat' => $baseLat,
            'lng' => $baseLng,
        ]);
        $originNearFirst->points()->create([
            'address' => 'second-far',
            'json_address' => ['id' => 21, 'ciudad' => 'Far'],
            'lat' => $deltaFor3000m,
            'lng' => $baseLng,
        ]);

        $originFarFirst = Trip::factory()->create([
            'user_id' => $owner->id,
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);
        $originFarFirst->points()->create([
            'address' => 'first-far',
            'json_address' => ['id' => 22, 'ciudad' => 'Far'],
            'lat' => $deltaFor3000m,
            'lng' => $baseLng,
        ]);
        $originFarFirst->points()->create([
            'address' => 'second-near',
            'json_address' => ['id' => 23, 'ciudad' => 'Near'],
            'lat' => $baseLat,
            'lng' => $baseLng,
        ]);

        $query = Trip::query()->whereIn('id', [$originNearFirst->id, $originFarFirst->id]);
        $method = new \ReflectionMethod(TripRepository::class, 'whereLocation');
        $method->setAccessible(true);
        $method->invoke($this->repo(), $query, $baseLat, $baseLng, 'origin', 1000.0);

        $ids = $query->pluck('id');
        $this->assertTrue($ids->contains($originNearFirst->id));
        $this->assertFalse($ids->contains($originFarFirst->id));
    }

    public function test_where_location_destination_filters_using_last_point_only(): void
    {
        // Mutation intent: preserve destination max-point selector branch in whereLocation.
        // Kills: e0ff1b10b2e2196c, ee58a9bd230d3983.
        $owner = User::factory()->create();
        $baseLat = 0.0;
        $baseLng = 0.0;
        $deltaFor3000m = (3000.0 / 6371000.0) * (180.0 / M_PI);

        $destinationNearLast = Trip::factory()->create([
            'user_id' => $owner->id,
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);
        $destinationNearLast->points()->create([
            'address' => 'first-far',
            'json_address' => ['id' => 24, 'ciudad' => 'Far'],
            'lat' => $deltaFor3000m,
            'lng' => $baseLng,
        ]);
        $destinationNearLast->points()->create([
            'address' => 'last-near',
            'json_address' => ['id' => 25, 'ciudad' => 'Near'],
            'lat' => $baseLat,
            'lng' => $baseLng,
        ]);

        $destinationFarLast = Trip::factory()->create([
            'user_id' => $owner->id,
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);
        $destinationFarLast->points()->create([
            'address' => 'first-near',
            'json_address' => ['id' => 26, 'ciudad' => 'Near'],
            'lat' => $baseLat,
            'lng' => $baseLng,
        ]);
        $destinationFarLast->points()->create([
            'address' => 'last-far',
            'json_address' => ['id' => 27, 'ciudad' => 'Far'],
            'lat' => $deltaFor3000m,
            'lng' => $baseLng,
        ]);

        $query = Trip::query()->whereIn('id', [$destinationNearLast->id, $destinationFarLast->id]);
        $method = new \ReflectionMethod(TripRepository::class, 'whereLocation');
        $method->setAccessible(true);
        $method->invoke($this->repo(), $query, $baseLat, $baseLng, 'destination', 1000.0);

        $ids = $query->pluck('id');
        $this->assertTrue($ids->contains($destinationNearLast->id));
        $this->assertFalse($ids->contains($destinationFarLast->id));
    }

    public function test_where_location_default_distance_keeps_1000m_boundary_behavior(): void
    {
        // Mutation intent: preserve default distance parameter (1000.0) and resulting distance threshold.
        // Kills: a1d5890d79807969, 5cb6dc93314238e7.
        $owner = User::factory()->create();
        $baseLat = 0.0;
        $baseLng = 0.0;
        $deltaFor999_5m = (999.5 / 6371000.0) * (180.0 / M_PI);
        $deltaFor1000_5m = (1000.5 / 6371000.0) * (180.0 / M_PI);

        $near = Trip::factory()->create([
            'user_id' => $owner->id,
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);
        $near->points()->create([
            'address' => 'near',
            'json_address' => ['id' => 30, 'ciudad' => 'Near'],
            'lat' => $deltaFor999_5m,
            'lng' => $baseLng,
        ]);

        $far = Trip::factory()->create([
            'user_id' => $owner->id,
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);
        $far->points()->create([
            'address' => 'far',
            'json_address' => ['id' => 31, 'ciudad' => 'Far'],
            'lat' => $deltaFor1000_5m,
            'lng' => $baseLng,
        ]);

        $query = Trip::query()->whereIn('id', [$near->id, $far->id]);
        $method = new \ReflectionMethod(TripRepository::class, 'whereLocation');
        $method->setAccessible(true);
        $method->invoke($this->repo(), $query, $baseLat, $baseLng, 'origin');

        $ids = $query->pluck('id');
        $this->assertTrue($ids->contains($near->id));
        $this->assertFalse($ids->contains($far->id));
    }

    public function test_where_location_enforces_minimum_radius_of_1000_even_if_lower_is_passed(): void
    {
        // Mutation intent: preserve max($distance, 1000.0) and cos(distance/1000/6371) expression.
        // Kills: f4095bba926c6437, 4331f3683f0507a0, 468df71dbde57f7a, e0d241320e3c07b1,
        //        bf1febad9ce7477e, 9c8d7d9c44d50c6e, ea40d19b1507a512, 717fd9c6370fabda, 99f4e9993a3b4be2.
        $owner = User::factory()->create();
        $baseLat = 0.0;
        $baseLng = 0.0;
        $deltaFor999_5m = (999.5 / 6371000.0) * (180.0 / M_PI);
        $deltaFor1000_5m = (1000.5 / 6371000.0) * (180.0 / M_PI);

        $near = Trip::factory()->create([
            'user_id' => $owner->id,
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);
        $near->points()->create([
            'address' => 'near',
            'json_address' => ['id' => 32, 'ciudad' => 'Near'],
            'lat' => $deltaFor999_5m,
            'lng' => $baseLng,
        ]);

        $far = Trip::factory()->create([
            'user_id' => $owner->id,
            'trip_date' => Carbon::now()->addDay(),
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
        ]);
        $far->points()->create([
            'address' => 'far',
            'json_address' => ['id' => 33, 'ciudad' => 'Far'],
            'lat' => $deltaFor1000_5m,
            'lng' => $baseLng,
        ]);

        $query = Trip::query()->whereIn('id', [$near->id, $far->id]);
        $method = new \ReflectionMethod(TripRepository::class, 'whereLocation');
        $method->setAccessible(true);
        $method->invoke($this->repo(), $query, $baseLat, $baseLng, 'origin', 200.0);

        $ids = $query->pluck('id');
        $this->assertTrue($ids->contains($near->id));
        $this->assertFalse($ids->contains($far->id));
    }

    public function test_get_potential_node_private_bbox_logic_uses_lat_lng_ranges(): void
    {
        // Mutation intent: keep +/- delta math and bbox comparator setup in getPotentialNode().
        // Kills: 47a4022bfb577c5a, a50255ec77726d09, 33b99591f429010d, 7ab8d1032746dbfa,
        //        c971ded4c0583849, dd8743ead8f87fde, 14701d7b0afa6c43, 9e6cb9312e8e70ea,
        //        e0900113fa619282, fce18506ce2a3b67, 2f31f58e34bc7f68, bbdfa6dd5309dc76,
        //        b687fb0c758f9ff7, 1294a7e0b757765f, 13bffdc93611a1bd, 2561f9ba60928e7c,
        //        aa1ba96b77874b63, bb988e6606ef287b, 64854536d7731d76, 926f5eb76fa1c5d2,
        //        ee8770e106619a2a, 86a3522102bd856b, 4abda33c3ccae2f5, 0280f49e5e9aa5f6,
        //        168a1c682d274fec, 9332ef5aa60d7c7b, 726f02044afec66a, 74f70ee8c58fdc8d.
        $point = ['lat' => -34.60, 'lng' => -58.40];
        $inside = $this->makeNode(['lat' => -34.58, 'lng' => -58.33, 'name' => 'TripInside']);
        $outsideLat = $this->makeNode(['lat' => -34.80, 'lng' => -58.33, 'name' => 'TripOutsideLat']);
        $outsideLng = $this->makeNode(['lat' => -34.58, 'lng' => -58.15, 'name' => 'TripOutsideLng']);

        $method = new \ReflectionMethod(TripRepository::class, 'getPotentialNode');
        $method->setAccessible(true);

        $found = $method->invoke($this->repo(), $point);

        $this->assertNotNull($found);
        $this->assertSame($inside->id, $found->id);
        $this->assertNotSame($outsideLat->id, $found->id);
        $this->assertNotSame($outsideLng->id, $found->id);

        $dLat = 0.05;
        $dLng = 0.1;
        $this->assertGreaterThanOrEqual($point['lat'] - $dLat, (float) $found->lat);
        $this->assertLessThanOrEqual($point['lat'] + $dLat, (float) $found->lat);
        $this->assertGreaterThanOrEqual($point['lng'] - $dLng, (float) $found->lng);
        $this->assertLessThanOrEqual($point['lng'] + $dLng, (float) $found->lng);
    }

    public function test_get_potential_node_lng_bound_excludes_same_lat_outside_longitude_window(): void
    {
        // Mutation intent: both lat and lng windows must apply (second `whereBetween`); lat-only match must not win.
        $point = ['lat' => 10.0, 'lng' => 20.0];
        $inside = $this->makeNode(['lat' => 10.02, 'lng' => 20.05, 'name' => 'LngIn'.substr(uniqid('', true), 0, 6)]);
        $this->makeNode(['lat' => 10.02, 'lng' => 20.25, 'name' => 'LngOut'.substr(uniqid('', true), 0, 6)]);

        $method = new \ReflectionMethod(TripRepository::class, 'getPotentialNode');
        $method->setAccessible(true);
        $found = $method->invoke($this->repo(), $point);

        $this->assertNotNull($found);
        $this->assertSame($inside->id, $found->id);
    }

    public function test_generate_trip_friend_visibility_fof_and_friends_only_branches_insert_rows(): void
    {
        // Mutation intent: keep privacy branching and SQL insert calls in generateTripFriendVisibility().
        // Kills: 5656ee9b01173343, 85d71c45fe613abd, 18c59a50fd2ffaeb, 7bfc0ab3a97dea41,
        //        7242bbee8560e5a1, 853a1c66244b9770, 37e68b0071fa371b, 53c27d17ceefefc7,
        //        92a7cb8cf0ce32c2, 7409a27f9aff2ae1, 53d5810f9a02f52f, 3aab526f6920f8c0.
        $driver = User::factory()->create();
        $friend = User::factory()->create();
        $friendOfFriend = User::factory()->create();
        $stranger = User::factory()->create();

        $driver->allFriends()->attach($friend->id, ['state' => User::FRIEND_ACCEPTED]);
        $friend->allFriends()->attach($friendOfFriend->id, ['state' => User::FRIEND_ACCEPTED]);
        $driver->allFriends()->attach($stranger->id, ['state' => User::FRIEND_REQUEST]);

        $fofTrip = Trip::factory()->create([
            'user_id' => $driver->id,
            'friendship_type_id' => Trip::PRIVACY_FOF,
            'trip_date' => Carbon::now()->addDay(),
        ]);
        $friendsTrip = Trip::factory()->create([
            'user_id' => $driver->id,
            'friendship_type_id' => Trip::PRIVACY_FRIENDS,
            'trip_date' => Carbon::now()->addDay(),
        ]);

        $repo = $this->repo();
        $repo->generateTripFriendVisibility($fofTrip);
        $repo->generateTripFriendVisibility($friendsTrip);

        $this->assertDatabaseHas('user_visibility_trip', ['user_id' => $friend->id, 'trip_id' => $fofTrip->id]);
        $this->assertDatabaseHas('user_visibility_trip', ['user_id' => $friendOfFriend->id, 'trip_id' => $fofTrip->id]);
        $this->assertDatabaseHas('user_visibility_trip', ['user_id' => $friend->id, 'trip_id' => $friendsTrip->id]);
        $this->assertDatabaseMissing('user_visibility_trip', ['user_id' => $friendOfFriend->id, 'trip_id' => $friendsTrip->id]);
        $this->assertDatabaseMissing('user_visibility_trip', ['user_id' => $stranger->id, 'trip_id' => $fofTrip->id]);
    }

    public function test_create_caps_seat_price_at_maximum_when_module_enabled(): void
    {
        // Mutation intent: keep max-price guard, cap math and assignment in create().
        // Kills: a7a74d3095388168, b06e7346ab0b7439, 4be0f43c62497887, 0213b9ad10d10530,
        //        5554cc2241bfb082, 022258a4506e3501, a83b5da5b120f035, 6938af9e22ede182,
        //        05e9c3d11001b524, a740b8f320284c77, 9d95fa6e7a3a63ff, da58e72d61dacac0,
        //        4ac785b2268a41f5, 4a534627977977e3, 071ba109676bd985.
        Config::set('carpoolear.module_max_price_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);

        $tripInfo = [
            'status' => true,
            'data' => [
                'maximum_trip_price_cents' => 1000,
                'recommended_trip_price_cents' => 700,
            ],
        ];
        $repo = $this->makeTripRepoPartialForCreate($tripInfo, false);
        $user = User::factory()->create();

        $trip = $repo->create([
            'user_id' => $user->id,
            'is_passenger' => 0,
            'from_town' => 'A',
            'to_town' => 'B',
            'trip_date' => Carbon::now()->addHour(),
            'total_seats' => 1,
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'estimated_time' => '01:00',
            'distance' => 10,
            'co2' => 1,
            'description' => 'test',
            'mail_send' => false,
            'seat_price_cents' => 900,
            'points' => [
                ['lat' => -34.6, 'lng' => -58.4, 'json_address' => ['id' => 501, 'ciudad' => 'Origen']],
            ],
        ]);

        $trip->refresh();
        $this->assertSame(140, (int) $trip->seat_price_cents);
        $this->assertSame(700, (int) $trip->recommended_trip_price_cents);
    }

    public function test_create_caps_seat_price_using_rear_max_two_passengers_divisor(): void
    {
        Config::set('carpoolear.module_max_price_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);

        $repo = $this->makeTripRepoPartialForCreate([
            'status' => true,
            'data' => [
                'maximum_trip_price_cents' => 335,
                'recommended_trip_price_cents' => 300,
            ],
        ], false);
        $user = User::factory()->create();

        $trip = $repo->create([
            'user_id' => $user->id,
            'is_passenger' => 0,
            'from_town' => 'A',
            'to_town' => 'B',
            'trip_date' => Carbon::now()->addHour(),
            'total_seats' => 2,
            'rear_max_two_passengers' => true,
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'estimated_time' => '01:00',
            'distance' => 10,
            'co2' => 1,
            'description' => 'test',
            'mail_send' => false,
            'seat_price_cents' => 400,
            'points' => [
                ['lat' => -34.6, 'lng' => -58.4, 'json_address' => ['id' => 601, 'ciudad' => 'Origen']],
            ],
        ]);

        $trip->refresh();
        $this->assertSame(75, (int) $trip->seat_price_cents);
    }

    public function test_create_caps_seat_price_using_round_not_floor_when_maximum_divisor_five(): void
    {
        // Mutation intent: `round(recommended / comfort occupants)` must stay `round` (300/5 → 60, not floor 59).
        // Kills: `Line 115: RoundToFloor`, `Line 115: RoundToCeil` (create cap).
        Config::set('carpoolear.module_max_price_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);

        $repo = $this->makeTripRepoPartialForCreate([
            'status' => true,
            'data' => [
                'maximum_trip_price_cents' => 335,
                'recommended_trip_price_cents' => 300,
            ],
        ], false);
        $user = User::factory()->create();

        $trip = $repo->create([
            'user_id' => $user->id,
            'is_passenger' => 0,
            'from_town' => 'A',
            'to_town' => 'B',
            'trip_date' => Carbon::now()->addHour(),
            'total_seats' => 2,
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'estimated_time' => '01:00',
            'distance' => 10,
            'co2' => 1,
            'description' => 'test',
            'mail_send' => false,
            'seat_price_cents' => 400,
            'points' => [
                ['lat' => -34.6, 'lng' => -58.4, 'json_address' => ['id' => 601, 'ciudad' => 'Origen']],
            ],
        ]);

        $trip->refresh();
        $this->assertSame(60, (int) $trip->seat_price_cents);
    }

    public function test_create_does_not_lower_seat_price_when_it_equals_computed_maximum(): void
    {
        // Mutation intent: cap uses strict `>` so equality must not rewrite (`Line 116: GreaterToGreaterOrEqual`).
        Config::set('carpoolear.module_max_price_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);

        $repo = $this->makeTripRepoPartialForCreate([
            'status' => true,
            'data' => [
                'maximum_trip_price_cents' => 1000,
                'recommended_trip_price_cents' => 700,
            ],
        ], false);
        $user = User::factory()->create();

        $trip = $repo->create([
            'user_id' => $user->id,
            'is_passenger' => 0,
            'from_town' => 'A',
            'to_town' => 'B',
            'trip_date' => Carbon::now()->addHour(),
            'total_seats' => 1,
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'estimated_time' => '01:00',
            'distance' => 10,
            'co2' => 1,
            'description' => 'test',
            'mail_send' => false,
            'seat_price_cents' => 140,
            'points' => [
                ['lat' => -34.6, 'lng' => -58.4, 'json_address' => ['id' => 602, 'ciudad' => 'Origen']],
            ],
        ]);

        $trip->refresh();
        $this->assertSame(140, (int) $trip->seat_price_cents);
    }

    public function test_create_keeps_seat_price_when_cap_not_required_or_module_disabled(): void
    {
        // Mutation intent: preserve branches that skip cap assignment when not applicable.
        // Kills: c420b4523347fb9b, 054956c69594930e, 3bc7a0ac2cd873e1, 4bc087b221ea14d1,
        //        330f86c4e850f0f9, d3a6deda630c0225, 1301ca6a05995d26, 9b0a406f82a305f3,
        //        989e733cfc9ee959, ebad617f35c5726b, e416ada5cc106318, 85d42995c6d515f4.
        Config::set('carpoolear.module_max_price_enabled', false);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);

        $tripInfo = [
            'status' => true,
            'data' => [
                'maximum_trip_price_cents' => 1000,
                'recommended_trip_price_cents' => 650,
            ],
        ];
        $repo = $this->makeTripRepoPartialForCreate($tripInfo, false);
        $user = User::factory()->create();

        $trip = $repo->create([
            'user_id' => $user->id,
            'is_passenger' => 0,
            'from_town' => 'A',
            'to_town' => 'B',
            'trip_date' => Carbon::now()->addHour(),
            'total_seats' => 1,
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'estimated_time' => '01:00',
            'distance' => 10,
            'co2' => 1,
            'description' => 'test',
            'mail_send' => false,
            'seat_price_cents' => 900,
            'points' => [
                ['lat' => -34.6, 'lng' => -58.4, 'json_address' => ['id' => 501, 'ciudad' => 'Origen']],
            ],
        ]);

        $trip->refresh();
        $this->assertSame(900, (int) $trip->seat_price_cents);
        $this->assertSame(650, (int) $trip->recommended_trip_price_cents);
    }

    public function test_create_does_not_charge_un_litro_on_the_last_free_trip(): void
    {
        Config::set('carpoolear.module_max_price_enabled', false);
        Config::set('carpoolear.module_trip_creation_payment_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_trips_threshold', 2);
        Config::set('carpoolear.module_trip_creation_payment_amount_cents', 1800);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->andReturn(true);

        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mercadoPagoService->shouldReceive('createPaymentPreferenceForSellado')->never();

        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        /** @var TripRepository $repo */
        $repo = Mockery::mock(
            TripRepository::class,
            [$geoService, $mercadoPagoService, $mapboxService]
        )->makePartial();
        $repo->shouldReceive('getTripInfo')->andReturn([
            'status' => true,
            'data' => [
                'maximum_trip_price_cents' => 1000,
                'recommended_trip_price_cents' => 700,
            ],
        ]);
        $repo->shouldReceive('addPoints')->andReturnNull();
        $repo->shouldReceive('generateTripPath')->andReturnNull();
        $repo->shouldReceive('generateTripFriendVisibility')->andReturnNull();

        $user = User::factory()->create();
        Trip::factory()->create(['user_id' => $user->id]);

        $trip = $repo->create([
            'user_id' => $user->id,
            'is_passenger' => 0,
            'from_town' => 'A',
            'to_town' => 'B',
            'trip_date' => Carbon::now()->addHour(),
            'total_seats' => 1,
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'estimated_time' => '01:00',
            'distance' => 10,
            'co2' => 1,
            'description' => 'test',
            'mail_send' => false,
            'seat_price_cents' => 900,
            'points' => [
                ['lat' => -34.6, 'lng' => -58.4, 'json_address' => ['id' => 501, 'ciudad' => 'Origen']],
                ['lat' => -34.5, 'lng' => -58.3, 'json_address' => ['id' => 502, 'ciudad' => 'Destino']],
            ],
        ]);

        $this->assertNull($trip->payment_url ?? null);
        $trip->refresh();
        $this->assertNotSame(Trip::STATE_AWAITING_PAYMENT, $trip->state);
        $this->assertNull($trip->payment_id);
        $this->assertFalse((bool) $trip->needs_sellado);
    }

    public function test_create_charges_un_litro_after_the_free_trip_quota_is_used(): void
    {
        Config::set('carpoolear.module_max_price_enabled', false);
        Config::set('carpoolear.module_trip_creation_payment_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_trips_threshold', 2);
        Config::set('carpoolear.module_trip_creation_payment_amount_cents', 1800);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->andReturn(true);

        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mercadoPagoService->shouldReceive('createPaymentPreferenceForSellado')
            ->once()
            ->andReturn((object) [
                'id' => 'pref_after_quota',
                'init_point' => 'https://pay.test/pref_after_quota',
            ]);

        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        /** @var TripRepository $repo */
        $repo = Mockery::mock(
            TripRepository::class,
            [$geoService, $mercadoPagoService, $mapboxService]
        )->makePartial();
        $repo->shouldReceive('getTripInfo')->andReturn([
            'status' => true,
            'data' => [
                'maximum_trip_price_cents' => 1000,
                'recommended_trip_price_cents' => 700,
            ],
        ]);
        $repo->shouldReceive('addPoints')->andReturnNull();
        $repo->shouldReceive('generateTripPath')->andReturnNull();
        $repo->shouldReceive('generateTripFriendVisibility')->andReturnNull();

        $user = User::factory()->create();
        Trip::factory()->count(2)->create(['user_id' => $user->id]);

        $trip = $repo->create([
            'user_id' => $user->id,
            'is_passenger' => 0,
            'from_town' => 'A',
            'to_town' => 'B',
            'trip_date' => Carbon::now()->addHour(),
            'total_seats' => 1,
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'estimated_time' => '01:00',
            'distance' => 10,
            'co2' => 1,
            'description' => 'test',
            'mail_send' => false,
            'seat_price_cents' => 900,
            'points' => [
                ['lat' => -34.6, 'lng' => -58.4, 'json_address' => ['id' => 501, 'ciudad' => 'Origen']],
                ['lat' => -34.5, 'lng' => -58.3, 'json_address' => ['id' => 502, 'ciudad' => 'Destino']],
            ],
        ]);

        $this->assertSame('https://pay.test/pref_after_quota', $trip->payment_url);
        $trip->refresh();
        $this->assertSame(Trip::STATE_AWAITING_PAYMENT, $trip->state);
        $this->assertTrue((bool) $trip->needs_sellado);
    }

    public function test_create_does_not_charge_un_litro_for_active_club_member_over_quota(): void
    {
        Config::set('carpoolear.module_max_price_enabled', false);
        Config::set('carpoolear.module_trip_creation_payment_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_trips_threshold', 2);
        Config::set('carpoolear.module_trip_creation_payment_amount_cents', 1800);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->andReturn(true);

        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mercadoPagoService->shouldReceive('createPaymentPreferenceForSellado')->never();

        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        /** @var TripRepository $repo */
        $repo = Mockery::mock(
            TripRepository::class,
            [$geoService, $mercadoPagoService, $mapboxService]
        )->makePartial();
        $repo->shouldReceive('getTripInfo')->andReturn([
            'status' => true,
            'data' => [
                'maximum_trip_price_cents' => 1000,
                'recommended_trip_price_cents' => 700,
            ],
        ]);
        $repo->shouldReceive('addPoints')->andReturnNull();
        $repo->shouldReceive('generateTripPath')->andReturnNull();
        $repo->shouldReceive('generateTripFriendVisibility')->andReturnNull();

        $user = User::factory()->create(['monthly_donate' => true]);
        Trip::factory()->count(2)->create(['user_id' => $user->id]);

        $trip = $repo->create([
            'user_id' => $user->id,
            'is_passenger' => 0,
            'from_town' => 'A',
            'to_town' => 'B',
            'trip_date' => Carbon::now()->addHour(),
            'total_seats' => 1,
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'estimated_time' => '01:00',
            'distance' => 10,
            'co2' => 1,
            'description' => 'test',
            'mail_send' => false,
            'seat_price_cents' => 900,
            'points' => [
                ['lat' => -34.6, 'lng' => -58.4, 'json_address' => ['id' => 501, 'ciudad' => 'Origen']],
                ['lat' => -34.5, 'lng' => -58.3, 'json_address' => ['id' => 502, 'ciudad' => 'Destino']],
            ],
        ]);

        $this->assertNull($trip->payment_url ?? null);
        $trip->refresh();
        $this->assertNotSame(Trip::STATE_AWAITING_PAYMENT, $trip->state);
        $this->assertNull($trip->payment_id);
        $this->assertFalse((bool) $trip->needs_sellado);
    }

    public function test_create_sets_awaiting_payment_and_preference_when_route_requires_sellado(): void
    {
        // Mutation intent: keep route payment requirement pipeline and awaiting-payment state transition.
        // Kills: 97d4c2cdee6ca23d, e53a5df21a05bb4e, 360811401013af7d, 4123fa9d994e5a5b,
        //        1a6d2f2a81d01d31, 2b10aa7ab3776cd5, 41ad6e0ea218715e, ebbc4167c595fae9, d25ccf133496e175.
        Config::set('carpoolear.module_max_price_enabled', false);
        Config::set('carpoolear.module_trip_creation_payment_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_trips_threshold', 1);
        Config::set('carpoolear.module_trip_creation_payment_amount_cents', 1800);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->andReturn(true);

        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mercadoPagoService->shouldReceive('createPaymentPreferenceForSellado')
            ->once()
            ->andReturn((object) [
                'id' => 'pref_123',
                'init_point' => 'https://pay.test/pref_123',
            ]);

        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        /** @var TripRepository $repo */
        $repo = Mockery::mock(
            TripRepository::class,
            [$geoService, $mercadoPagoService, $mapboxService]
        )->makePartial();
        $repo->shouldReceive('getTripInfo')->andReturn([
            'status' => true,
            'data' => [
                'maximum_trip_price_cents' => 1000,
                'recommended_trip_price_cents' => 700,
            ],
        ]);
        $repo->shouldReceive('addPoints')->andReturnNull();
        $repo->shouldReceive('generateTripPath')->andReturnNull();
        $repo->shouldReceive('generateTripFriendVisibility')->andReturnNull();

        $user = User::factory()->create();
        // Force threshold branch by creating an existing trip.
        Trip::factory()->create(['user_id' => $user->id]);

        $trip = $repo->create([
            'user_id' => $user->id,
            'is_passenger' => 0,
            'from_town' => 'A',
            'to_town' => 'B',
            'trip_date' => Carbon::now()->addHour(),
            'total_seats' => 1,
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'estimated_time' => '01:00',
            'distance' => 10,
            'co2' => 1,
            'description' => 'test',
            'mail_send' => false,
            'seat_price_cents' => 900,
            'points' => [
                ['lat' => -34.6, 'lng' => -58.4, 'json_address' => ['id' => 501, 'ciudad' => 'Origen']],
                ['lat' => -34.5, 'lng' => -58.3, 'json_address' => ['id' => 502, 'ciudad' => 'Destino']],
            ],
        ]);

        $this->assertSame('https://pay.test/pref_123', $trip->payment_url);

        $trip->refresh();
        $this->assertSame(Trip::STATE_AWAITING_PAYMENT, $trip->state);
        $this->assertSame('pref_123', $trip->payment_id);
        $this->assertTrue((bool) $trip->needs_sellado);
    }

    public function test_create_counts_canceled_driver_trip_with_passengers_toward_sellado_threshold(): void
    {
        Config::set('carpoolear.module_max_price_enabled', false);
        Config::set('carpoolear.module_trip_creation_payment_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_trips_threshold', 2);
        Config::set('carpoolear.module_trip_creation_payment_amount_cents', 1800);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->andReturn(true);

        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mercadoPagoService->shouldReceive('createPaymentPreferenceForSellado')
            ->once()
            ->andReturn((object) [
                'id' => 'pref_canceled_with_pax',
                'init_point' => 'https://pay.test/pref_canceled_with_pax',
            ]);

        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        /** @var TripRepository $repo */
        $repo = Mockery::mock(
            TripRepository::class,
            [$geoService, $mercadoPagoService, $mapboxService]
        )->makePartial();
        $repo->shouldReceive('getTripInfo')->andReturn([
            'status' => true,
            'data' => [
                'maximum_trip_price_cents' => 1000,
                'recommended_trip_price_cents' => 700,
            ],
        ]);
        $repo->shouldReceive('addPoints')->andReturnNull();
        $repo->shouldReceive('generateTripPath')->andReturnNull();
        $repo->shouldReceive('generateTripFriendVisibility')->andReturnNull();

        $user = User::factory()->create();
        $rider = User::factory()->create();
        Trip::factory()->create(['user_id' => $user->id]);
        $prior = Trip::factory()->create([
            'user_id' => $user->id,
            'is_passenger' => false,
        ]);
        Passenger::factory()->aceptado()->create([
            'trip_id' => $prior->id,
            'user_id' => $rider->id,
        ]);
        $prior->delete();

        $trip = $repo->create([
            'user_id' => $user->id,
            'is_passenger' => 0,
            'from_town' => 'A',
            'to_town' => 'B',
            'trip_date' => Carbon::now()->addHour(),
            'total_seats' => 1,
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'estimated_time' => '01:00',
            'distance' => 10,
            'co2' => 1,
            'description' => 'test',
            'mail_send' => false,
            'seat_price_cents' => 900,
            'points' => [
                ['lat' => -34.6, 'lng' => -58.4, 'json_address' => ['id' => 501, 'ciudad' => 'Origen']],
                ['lat' => -34.5, 'lng' => -58.3, 'json_address' => ['id' => 502, 'ciudad' => 'Destino']],
            ],
        ]);

        $trip->refresh();
        $this->assertSame(Trip::STATE_AWAITING_PAYMENT, $trip->state);
        $this->assertTrue((bool) $trip->needs_sellado);
        $this->assertSame('pref_canceled_with_pax', $trip->payment_id);
    }

    public function test_create_skips_sellado_charge_when_user_has_empty_trip_credit(): void
    {
        Config::set('carpoolear.module_max_price_enabled', false);
        Config::set('carpoolear.module_trip_creation_payment_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_trips_threshold', 1);
        Config::set('carpoolear.module_trip_creation_payment_amount_cents', 1800);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->andReturn(true);

        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mercadoPagoService->shouldReceive('createPaymentPreferenceForSellado')->never();

        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        /** @var TripRepository $repo */
        $repo = Mockery::mock(
            TripRepository::class,
            [$geoService, $mercadoPagoService, $mapboxService]
        )->makePartial();
        $repo->shouldReceive('getTripInfo')->andReturn([
            'status' => true,
            'data' => [
                'maximum_trip_price_cents' => 1000,
                'recommended_trip_price_cents' => 700,
            ],
        ]);
        $repo->shouldReceive('addPoints')->andReturnNull();
        $repo->shouldReceive('generateTripPath')->andReturnNull();
        $repo->shouldReceive('generateTripFriendVisibility')->andReturnNull();

        $user = User::factory()->create();
        $emptyPaidTrip = Trip::factory()->create([
            'user_id' => $user->id,
            'is_passenger' => false,
            'needs_sellado' => true,
            'state' => Trip::STATE_READY,
            'trip_date' => Carbon::now()->subDay(),
        ]);

        $trip = $repo->create([
            'user_id' => $user->id,
            'is_passenger' => 0,
            'from_town' => 'A',
            'to_town' => 'B',
            'trip_date' => Carbon::now()->addHour(),
            'total_seats' => 1,
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'estimated_time' => '01:00',
            'distance' => 10,
            'co2' => 1,
            'description' => 'test',
            'mail_send' => false,
            'seat_price_cents' => 900,
            'points' => [
                ['lat' => -34.6, 'lng' => -58.4, 'json_address' => ['id' => 501, 'ciudad' => 'Origen']],
                ['lat' => -34.5, 'lng' => -58.3, 'json_address' => ['id' => 502, 'ciudad' => 'Destino']],
            ],
        ]);

        $this->assertNull($trip->payment_url ?? null);
        $trip->refresh();
        $this->assertNotSame(Trip::STATE_AWAITING_PAYMENT, $trip->state);
        $this->assertNull($trip->payment_id);
        $this->assertFalse((bool) $trip->needs_sellado);
        $this->assertNotNull($trip->sellado_empty_trip_credit_applied_at);
        $this->assertFalse(SelladoEmptyTripCredit::userHasUnusedCredit($user->id));
        $this->assertNotNull($emptyPaidTrip->fresh()->sellado_empty_trip_credit_redeemed_at);
        $this->assertFalse($this->repo()->selladoViaje($user)['has_complimentary_sellado']);
    }

    public function test_create_does_not_redeem_empty_trip_credit_when_route_does_not_need_sellado(): void
    {
        Config::set('carpoolear.module_max_price_enabled', false);
        Config::set('carpoolear.module_trip_creation_payment_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_trips_threshold', 1);

        $repo = $this->makeTripRepoPartialForCreate([
            'status' => true,
            'data' => [
                'maximum_trip_price_cents' => 1000,
                'recommended_trip_price_cents' => 700,
            ],
        ], false);

        $user = User::factory()->create();
        $emptyPaidTrip = Trip::factory()->create([
            'user_id' => $user->id,
            'is_passenger' => false,
            'needs_sellado' => true,
            'state' => Trip::STATE_READY,
            'trip_date' => Carbon::now()->subDay(),
        ]);

        $trip = $repo->create([
            'user_id' => $user->id,
            'is_passenger' => 0,
            'from_town' => 'A',
            'to_town' => 'B',
            'trip_date' => Carbon::now()->addHour(),
            'total_seats' => 1,
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'estimated_time' => '01:00',
            'distance' => 10,
            'co2' => 1,
            'description' => 'test',
            'mail_send' => false,
            'seat_price_cents' => 900,
            'points' => [
                ['lat' => -34.6, 'lng' => -58.4, 'json_address' => ['id' => 501, 'ciudad' => 'Origen']],
                ['lat' => -34.5, 'lng' => -58.3, 'json_address' => ['id' => 502, 'ciudad' => 'Destino']],
            ],
        ]);

        $trip->refresh();
        $this->assertNull($trip->sellado_empty_trip_credit_applied_at);
        $this->assertNull($emptyPaidTrip->fresh()->sellado_empty_trip_credit_redeemed_at);
        $this->assertTrue(SelladoEmptyTripCredit::userHasUnusedCredit($user->id));
    }

    public function test_create_charges_sellado_on_the_next_trip_after_empty_trip_credit_is_used(): void
    {
        Config::set('carpoolear.module_max_price_enabled', false);
        Config::set('carpoolear.module_trip_creation_payment_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_trips_threshold', 1);
        Config::set('carpoolear.module_trip_creation_payment_amount_cents', 1800);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->andReturn(true);

        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mercadoPagoService->shouldReceive('createPaymentPreferenceForSellado')
            ->once()
            ->andReturn((object) [
                'id' => 'pref_after_credit',
                'init_point' => 'https://pay.test/pref_after_credit',
            ]);

        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        /** @var TripRepository $repo */
        $repo = Mockery::mock(
            TripRepository::class,
            [$geoService, $mercadoPagoService, $mapboxService]
        )->makePartial();
        $repo->shouldReceive('getTripInfo')->andReturn([
            'status' => true,
            'data' => [
                'maximum_trip_price_cents' => 1000,
                'recommended_trip_price_cents' => 700,
            ],
        ]);
        $repo->shouldReceive('addPoints')->andReturnNull();
        $repo->shouldReceive('generateTripPath')->andReturnNull();
        $repo->shouldReceive('generateTripFriendVisibility')->andReturnNull();

        $user = User::factory()->create();
        Trip::factory()->create([
            'user_id' => $user->id,
            'is_passenger' => false,
            'needs_sellado' => true,
            'state' => Trip::STATE_READY,
            'trip_date' => Carbon::now()->subDay(),
        ]);

        $createPayload = [
            'user_id' => $user->id,
            'is_passenger' => 0,
            'from_town' => 'A',
            'to_town' => 'B',
            'trip_date' => Carbon::now()->addHour(),
            'total_seats' => 1,
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'estimated_time' => '01:00',
            'distance' => 10,
            'co2' => 1,
            'description' => 'test',
            'mail_send' => false,
            'seat_price_cents' => 900,
            'points' => [
                ['lat' => -34.6, 'lng' => -58.4, 'json_address' => ['id' => 501, 'ciudad' => 'Origen']],
                ['lat' => -34.5, 'lng' => -58.3, 'json_address' => ['id' => 502, 'ciudad' => 'Destino']],
            ],
        ];

        $first = $repo->create($createPayload);
        $second = $repo->create($createPayload);

        $this->assertNull($first->payment_url ?? null);
        $this->assertSame('https://pay.test/pref_after_credit', $second->payment_url);
        $second->refresh();
        $this->assertSame(Trip::STATE_AWAITING_PAYMENT, $second->state);
        $this->assertTrue((bool) $second->needs_sellado);
        $this->assertFalse(SelladoEmptyTripCredit::userHasUnusedCredit($user->id));
    }

    public function test_create_charges_sellado_after_a_passenger_is_accepted_on_a_complimentary_trip(): void
    {
        Config::set('carpoolear.module_max_price_enabled', false);
        Config::set('carpoolear.module_trip_creation_payment_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_trips_threshold', 1);
        Config::set('carpoolear.module_trip_creation_payment_amount_cents', 1800);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->andReturn(true);

        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mercadoPagoService->shouldReceive('createPaymentPreferenceForSellado')
            ->once()
            ->andReturn((object) [
                'id' => 'pref_after_passenger',
                'init_point' => 'https://pay.test/pref_after_passenger',
            ]);

        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        /** @var TripRepository $repo */
        $repo = Mockery::mock(
            TripRepository::class,
            [$geoService, $mercadoPagoService, $mapboxService]
        )->makePartial();
        $repo->shouldReceive('getTripInfo')->andReturn([
            'status' => true,
            'data' => [
                'maximum_trip_price_cents' => 1000,
                'recommended_trip_price_cents' => 700,
            ],
        ]);
        $repo->shouldReceive('addPoints')->andReturnNull();
        $repo->shouldReceive('generateTripPath')->andReturnNull();
        $repo->shouldReceive('generateTripFriendVisibility')->andReturnNull();

        $user = User::factory()->create();
        Trip::factory()->create([
            'user_id' => $user->id,
            'is_passenger' => false,
            'needs_sellado' => true,
            'state' => Trip::STATE_READY,
            'trip_date' => Carbon::now()->subDay(),
        ]);

        $createPayload = [
            'user_id' => $user->id,
            'is_passenger' => 0,
            'from_town' => 'A',
            'to_town' => 'B',
            'trip_date' => Carbon::now()->addHour(),
            'total_seats' => 1,
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'estimated_time' => '01:00',
            'distance' => 10,
            'co2' => 1,
            'description' => 'test',
            'mail_send' => false,
            'seat_price_cents' => 900,
            'points' => [
                ['lat' => -34.6, 'lng' => -58.4, 'json_address' => ['id' => 501, 'ciudad' => 'Origen']],
                ['lat' => -34.5, 'lng' => -58.3, 'json_address' => ['id' => 502, 'ciudad' => 'Destino']],
            ],
        ];

        $complimentary = $repo->create($createPayload);
        $this->assertNull($complimentary->payment_url ?? null);

        $passenger = User::factory()->create();
        Passenger::factory()->create([
            'trip_id' => $complimentary->id,
            'user_id' => $passenger->id,
            'request_state' => Passenger::STATE_PENDING,
            'passenger_type' => Passenger::TYPE_PASAJERO,
        ]);
        (new PassengersRepository)->acceptRequest(
            $complimentary->id,
            $passenger->id,
            $user,
            []
        );

        $charged = $repo->create($createPayload);
        $this->assertSame('https://pay.test/pref_after_passenger', $charged->payment_url);
        $charged->refresh();
        $this->assertSame(Trip::STATE_AWAITING_PAYMENT, $charged->state);
        $this->assertTrue((bool) $charged->needs_sellado);
    }

    public function test_create_creates_and_syncs_routes_from_points_json_address_ids(): void
    {
        // Mutation intent: keep route-loop iteration and endpoint extraction from points in create().
        // Kills: 0080679657fc2dd9, e0b1a2010fa804e9, 26405b9a722298d8, 0e7b59bfbe29fe09,
        //        ab3144e108c0e760, 74b84d645bbeaaa3, 79ecceb2aeec68e0, e478c1e7b52a8b76,
        //        a62aa6e9192c3220, d7148f2bcf5c0dd0, a54deebcf1014a06, 490aec5db92a5b6e,
        //        e705f32825014ed3, f07be5a076a1191f, cbefb735437de83c.
        Config::set('carpoolear.module_max_price_enabled', false);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);

        $repo = $this->makeTripRepoPartialForCreate([
            'status' => true,
            'data' => [
                'maximum_trip_price_cents' => 1000,
                'recommended_trip_price_cents' => 650,
            ],
        ], false);

        $from = $this->makeNode(['name' => 'RouteFrom', 'lat' => -34.60, 'lng' => -58.40]);
        $to = $this->makeNode(['name' => 'RouteTo', 'lat' => -34.50, 'lng' => -58.30]);
        $user = User::factory()->create();

        $trip = $repo->create([
            'user_id' => $user->id,
            'is_passenger' => 0,
            'from_town' => 'A',
            'to_town' => 'B',
            'trip_date' => Carbon::now()->addHour(),
            'total_seats' => 2,
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'estimated_time' => '01:00',
            'distance' => 10,
            'co2' => 1,
            'description' => 'test',
            'mail_send' => false,
            'points' => [
                ['lat' => -34.6, 'lng' => -58.4, 'json_address' => ['id' => $from->id, 'ciudad' => 'Origen']],
                ['lat' => -34.5, 'lng' => -58.3, 'json_address' => ['id' => $to->id, 'ciudad' => 'Destino']],
            ],
        ]);

        $trip->refresh();
        $this->assertCount(1, $trip->routes);
        $this->assertSame($from->id, (int) $trip->routes->first()->from_id);
        $this->assertSame($to->id, (int) $trip->routes->first()->to_id);

        $createdRoute = Route::query()->where('from_id', $from->id)->where('to_id', $to->id)->first();
        $this->assertNotNull($createdRoute);
        $this->assertFalse((bool) $createdRoute->processed);
        $this->assertCount(2, $createdRoute->nodes);
        $this->assertTrue($createdRoute->nodes->pluck('id')->contains($from->id));
        $this->assertTrue($createdRoute->nodes->pluck('id')->contains($to->id));
    }

    public function test_create_reuses_processed_route_without_dispatching_create_event(): void
    {
        // Mutation intent: preserve existing-route branch and trip_routes sync without Create event.
        // Create is owned by TripsManager to avoid duplicate subscription notifications.
        // Kills: c3ab61b50d2e29e6, 4e2796064a396e48, 2de3deecc5bf329b, 52810aad74f43a6a, 7afd019bd08af694.
        Event::fake();
        Config::set('carpoolear.module_max_price_enabled', false);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);

        $repo = $this->makeTripRepoPartialForCreate([
            'status' => true,
            'data' => [
                'maximum_trip_price_cents' => 1000,
                'recommended_trip_price_cents' => 650,
            ],
        ], false);

        $from = $this->makeNode(['name' => 'ExistingRouteFrom', 'lat' => -34.41, 'lng' => -58.21]);
        $to = $this->makeNode(['name' => 'ExistingRouteTo', 'lat' => -34.42, 'lng' => -58.22]);
        $existingRoute = new Route;
        $existingRoute->from_id = $from->id;
        $existingRoute->to_id = $to->id;
        $existingRoute->processed = true;
        $existingRoute->save();
        $existingRoute->nodes()->sync([$from->id, $to->id]);

        $user = User::factory()->create();
        $trip = $repo->create([
            'user_id' => $user->id,
            'is_passenger' => 0,
            'from_town' => 'A',
            'to_town' => 'B',
            'trip_date' => Carbon::now()->addHour(),
            'total_seats' => 2,
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'estimated_time' => '01:00',
            'distance' => 10,
            'co2' => 1,
            'description' => 'test',
            'mail_send' => false,
            'points' => [
                ['lat' => -34.41, 'lng' => -58.21, 'json_address' => ['id' => $from->id, 'ciudad' => 'Origen']],
                ['lat' => -34.42, 'lng' => -58.22, 'json_address' => ['id' => $to->id, 'ciudad' => 'Destino']],
            ],
        ]);

        Event::assertNotDispatched(CreateEvent::class);
        $this->assertSame(1, Route::query()->where('from_id', $from->id)->where('to_id', $to->id)->count());

        $trip->refresh();
        $this->assertCount(1, $trip->routes);
        $this->assertSame($existingRoute->id, (int) $trip->routes->first()->id);
    }

    public function test_create_route_loop_uses_previous_point_for_origin_and_accepts_node_id_one(): void
    {
        // Mutation intent: preserve strict > 0 checks for both origin and destination ids.
        // Kills: c309cdbc3f4a1d6b, 9ebb4531e7d1c291, 72b0034215a62708,
        //        654b282c1061f652, d93487fbf87ab0b8, f8bfa1bb6d26b1d1, 8f105c8052bfe1e9,
        //        a2036bb2730c0857, 0ffcd91ecaffadb6.
        Config::set('carpoolear.module_max_price_enabled', false);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->andReturn(false);
        $geoService->shouldReceive('hasExactlyOneStopInCostaAtlanticaZone')->andReturn(false);
        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        /** @var TripRepository $repo */
        $repo = Mockery::mock(
            TripRepository::class,
            [$geoService, $mercadoPagoService, $mapboxService]
        )->makePartial();
        $repo->shouldReceive('getTripInfo')->andReturn([
            'status' => true,
            'data' => [
                'maximum_trip_price_cents' => 1000,
                'recommended_trip_price_cents' => 500,
            ],
        ]);
        $repo->shouldReceive('generateTripFriendVisibility')->once()->andReturnNull();

        $user = User::factory()->create();
        $trip = $repo->create([
            'user_id' => $user->id,
            'is_passenger' => 0,
            'from_town' => 'A',
            'to_town' => 'B',
            'trip_date' => Carbon::now()->addHour(),
            'total_seats' => 1,
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'estimated_time' => '01:00',
            'distance' => 10,
            'co2' => 1,
            'description' => 'test',
            'mail_send' => false,
            'points' => [
                ['lat' => 11.0, 'lng' => -58.4, 'json_address' => ['id' => 1, 'ciudad' => 'OrigenUno']],
                ['lat' => 22.0, 'lng' => -58.3, 'json_address' => ['id' => 2, 'ciudad' => 'DestinoDos']],
            ],
        ]);

        $trip->refresh();
        $this->assertCount(1, $trip->routes);
        $this->assertSame(1, (int) $trip->routes->first()->from_id);
        $this->assertSame(2, (int) $trip->routes->first()->to_id);
    }

    public function test_create_route_loop_uses_previous_point_when_resolving_potential_nodes(): void
    {
        // Mutation intent: preserve getPotentialNode($points[$i-1]) for origin resolution.
        // Kills: 7941bcae741806f0.
        Config::set('carpoolear.module_max_price_enabled', false);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);

        $repo = $this->makeTripRepoPartialForCreate([
            'status' => true,
            'data' => [
                'maximum_trip_price_cents' => 1000,
                'recommended_trip_price_cents' => 500,
            ],
        ], false);

        $originNode = $this->makeNode(['lat' => 11.0, 'lng' => -58.4]);
        $destinationNode = $this->makeNode(['lat' => 22.0, 'lng' => -58.3]);

        $user = User::factory()->create();
        $trip = $repo->create([
            'user_id' => $user->id,
            'is_passenger' => 0,
            'from_town' => 'A',
            'to_town' => 'B',
            'trip_date' => Carbon::now()->addHour(),
            'total_seats' => 1,
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'estimated_time' => '01:00',
            'distance' => 10,
            'co2' => 1,
            'description' => 'test',
            'mail_send' => false,
            'points' => [
                ['lat' => 11.0, 'lng' => -58.4, 'json_address' => ['ciudad' => 'OrigenSinId']],
                ['lat' => 22.0, 'lng' => -58.3, 'json_address' => ['ciudad' => 'DestinoSinId']],
            ],
        ]);

        $trip->refresh();
        $this->assertCount(1, $trip->routes);
        $this->assertSame((int) $originNode->id, (int) $trip->routes->first()->from_id);
        $this->assertSame((int) $destinationNode->id, (int) $trip->routes->first()->to_id);
    }

    public function test_create_skips_route_sync_when_any_potential_node_id_is_non_positive(): void
    {
        // Mutation intent: preserve routeIds sync guard and always-call friend visibility at end of create().
        // Kills: 5a014e97c5e72b29, 7afd019bd08af694, 85adb24d944efdf5.
        Config::set('carpoolear.module_max_price_enabled', false);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->andReturn(false);
        $geoService->shouldReceive('hasExactlyOneStopInCostaAtlanticaZone')->andReturn(false);
        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        /** @var TripRepository $repo */
        $repo = Mockery::mock(
            TripRepository::class,
            [$geoService, $mercadoPagoService, $mapboxService]
        )->makePartial();
        $repo->shouldReceive('getTripInfo')->andReturn([
            'status' => true,
            'data' => [
                'maximum_trip_price_cents' => 1000,
                'recommended_trip_price_cents' => 500,
            ],
        ]);
        $repo->shouldReceive('generateTripFriendVisibility')->once()->andReturnNull();

        $user = User::factory()->create();
        $trip = $repo->create([
            'user_id' => $user->id,
            'is_passenger' => 0,
            'from_town' => 'A',
            'to_town' => 'B',
            'trip_date' => Carbon::now()->addHour(),
            'total_seats' => 1,
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'estimated_time' => '01:00',
            'distance' => 10,
            'co2' => 1,
            'description' => 'test',
            'mail_send' => false,
            'points' => [
                ['lat' => 33.0, 'lng' => -58.4, 'json_address' => ['id' => 0, 'ciudad' => 'OrigenCero']],
                ['lat' => 44.0, 'lng' => -58.3, 'json_address' => ['id' => 2, 'ciudad' => 'DestinoDos']],
            ],
        ]);

        $this->assertCount(0, $trip->fresh()->routes);
    }

    public function test_update_preserves_false_old_route_payment_flag_when_stored_points_are_single_stop(): void
    {
        // Mutation intent: keep `$oldRouteNeedsPayment = false` when oldPoints exist but count < 2 (never overwritten).
        // Kills: 244dbf47a10aaaf2.
        Config::set('carpoolear.module_trip_creation_payment_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_trips_threshold', 1);
        Config::set('carpoolear.module_trip_creation_payment_amount_cents', 1800);
        Config::set('carpoolear.module_max_price_enabled', false);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->once()->andReturn(true);

        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mercadoPagoService->shouldReceive('createPaymentPreferenceForSellado')->never();

        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        /** @var TripRepository $repo */
        $repo = Mockery::mock(
            TripRepository::class,
            [$geoService, $mercadoPagoService, $mapboxService]
        )->makePartial();
        $repo->shouldReceive('getTripInfo')->andReturn(['status' => false]);

        $user = User::factory()->create();
        Trip::factory()->create(['user_id' => $user->id]);
        $trip = Trip::factory()->create([
            'user_id' => $user->id,
            'state' => Trip::STATE_READY,
            'payment_id' => 'existing_pref',
            'needs_sellado' => false,
        ]);

        $repo->addPoints($trip, [
            ['lat' => -34.60, 'lng' => -58.40, 'json_address' => ['id' => 1401, 'ciudad' => 'Only']],
        ]);

        $updated = $repo->update($trip, [
            'points' => [
                ['lat' => -34.50, 'lng' => -58.30, 'json_address' => ['id' => 1402, 'ciudad' => 'NewA']],
                ['lat' => -34.49, 'lng' => -58.29, 'json_address' => ['id' => 1403, 'ciudad' => 'NewB']],
            ],
        ]);

        $updated->refresh();
        $this->assertSame(Trip::STATE_AWAITING_PAYMENT, $updated->state);
        $this->assertSame('existing_pref', $updated->payment_id);
        $this->assertTrue((bool) $updated->needs_sellado);
    }

    public function test_update_consults_old_route_sellado_when_points_payload_present_and_two_or_more_stored_stops(): void
    {
        // Mutation intent: preserve `if ($points)` block that loads prior points before updating.
        // Kills: bd13423c0006dea7.
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);
        Config::set('carpoolear.module_max_price_enabled', false);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->twice()->andReturn(false, false);

        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        /** @var TripRepository $repo */
        $repo = Mockery::mock(
            TripRepository::class,
            [$geoService, $mercadoPagoService, $mapboxService]
        )->makePartial();
        $repo->shouldReceive('getTripInfo')->andReturn(['status' => false]);

        $trip = Trip::factory()->create(['state' => Trip::STATE_READY]);
        $repo->addPoints($trip, [
            ['lat' => -34.60, 'lng' => -58.40, 'json_address' => ['id' => 1501, 'ciudad' => 'OldA']],
            ['lat' => -34.59, 'lng' => -58.39, 'json_address' => ['id' => 1502, 'ciudad' => 'OldB']],
        ]);

        $repo->update($trip, [
            'points' => [
                ['lat' => -34.55, 'lng' => -58.35, 'json_address' => ['id' => 1503, 'ciudad' => 'NewA']],
                ['lat' => -34.54, 'lng' => -58.34, 'json_address' => ['id' => 1504, 'ciudad' => 'NewB']],
            ],
        ]);
    }

    public function test_update_skips_new_payment_when_old_route_already_required_sellado(): void
    {
        // Mutation intent: preserve old-points count guard and lat/lng mapping for old-route sellado check.
        // Kills: b06214e1744b47ae, 778fc72ecde2c4b5, e86bce3766a81131, 4cd0f45423a259c2,
        //        1a556c3e6c5d37a6, 852234564b8b2945, 8c6e8823c8e66b93.
        Config::set('carpoolear.module_trip_creation_payment_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_trips_threshold', 1);
        Config::set('carpoolear.module_trip_creation_payment_amount_cents', 1800);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->twice()->andReturn(true, true);

        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mercadoPagoService->shouldReceive('createPaymentPreferenceForSellado')->never();

        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        /** @var TripRepository $repo */
        $repo = Mockery::mock(
            TripRepository::class,
            [$geoService, $mercadoPagoService, $mapboxService]
        )->makePartial();
        $repo->shouldReceive('getTripInfo')->andReturn(['status' => false]);

        $user = User::factory()->create();
        Trip::factory()->create(['user_id' => $user->id]); // force threshold
        $trip = Trip::factory()->create([
            'user_id' => $user->id,
            'state' => Trip::STATE_READY,
            'needs_sellado' => false,
        ]);

        $repo->addPoints($trip, [
            ['lat' => -34.60, 'lng' => -58.40, 'json_address' => ['id' => 701, 'ciudad' => 'OldA']],
            ['lat' => -34.59, 'lng' => -58.39, 'json_address' => ['id' => 702, 'ciudad' => 'OldB']],
        ]);

        $updated = $repo->update($trip, [
            'points' => [
                ['lat' => -34.61, 'lng' => -58.41, 'json_address' => ['id' => 703, 'ciudad' => 'NewA']],
                ['lat' => -34.58, 'lng' => -58.38, 'json_address' => ['id' => 704, 'ciudad' => 'NewB']],
            ],
        ]);

        $updated->refresh();
        $this->assertSame(Trip::STATE_READY, $updated->state);
        $this->assertFalse((bool) $updated->needs_sellado);
        $this->assertNull($updated->payment_id);
    }

    public function test_update_caps_price_with_payload_total_seats_and_rounding_rules(): void
    {
        // Mutation intent: preserve update cap guards/coalesce and max-seat rounding/comparison behavior.
        // Kills: 829b7c5c1cd18c62, 973452f72b559beb, d4c9e20293c2c15c, 36118027b79c2e79,
        //        13792bbf188a3fc8, e99dba43208657df, ac0c7cb7c8c84488, a8347453eee474e0,
        //        013110593ed7a715, 67c5f5cedbe5f96e, c7aac5f5db44cfc4, 1669a15c00663974,
        //        1103c83ab827cb26, 0f09716a552e0cc8, a03e507eb14a99f0, 27d3cb8394955dee.
        Config::set('carpoolear.module_max_price_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->andReturn(false);

        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        /** @var TripRepository $repo */
        $repo = Mockery::mock(
            TripRepository::class,
            [$geoService, $mercadoPagoService, $mapboxService]
        )->makePartial();
        $repo->shouldReceive('getTripInfo')->andReturn(
            ['status' => true, 'data' => ['maximum_trip_price_cents' => 1003, 'recommended_trip_price_cents' => 1003]],
            ['status' => true, 'data' => ['maximum_trip_price_cents' => 1001, 'recommended_trip_price_cents' => 1001]],
            ['status' => true, 'data' => ['maximum_trip_price_cents' => 1003, 'recommended_trip_price_cents' => 1003]],
        );

        $trip = Trip::factory()->create([
            'total_seats' => 1,
            'seat_price_cents' => 900,
            'state' => Trip::STATE_READY,
        ]);
        $repo->addPoints($trip, [
            ['lat' => -34.60, 'lng' => -58.40, 'json_address' => ['id' => 801, 'ciudad' => 'A']],
            ['lat' => -34.59, 'lng' => -58.39, 'json_address' => ['id' => 802, 'ciudad' => 'B']],
        ]);

        // recommended 1003 / 4 rear-comfort occupants = 250.75 -> round = 251.
        $updated1 = $repo->update($trip, [
            'total_seats' => 3,
            'rear_max_two_passengers' => true,
            'seat_price_cents' => 900,
            'points' => [
                ['lat' => -34.61, 'lng' => -58.41, 'json_address' => ['id' => 803, 'ciudad' => 'C']],
                ['lat' => -34.58, 'lng' => -58.38, 'json_address' => ['id' => 804, 'ciudad' => 'D']],
            ],
        ]);
        $updated1->refresh();
        $this->assertSame(251, (int) $updated1->seat_price_cents);

        // recommended 1001 / 4 = 250.25 -> round = 250 (different from ceil=251).
        $updated2 = $repo->update($trip->fresh(), [
            'total_seats' => 3,
            'rear_max_two_passengers' => true,
            'seat_price_cents' => 900,
            'points' => [
                ['lat' => -34.62, 'lng' => -58.42, 'json_address' => ['id' => 805, 'ciudad' => 'E']],
                ['lat' => -34.57, 'lng' => -58.37, 'json_address' => ['id' => 806, 'ciudad' => 'F']],
            ],
        ]);
        $updated2->refresh();
        $this->assertSame(250, (int) $updated2->seat_price_cents);

        // Below cap should remain unchanged (protects `>` branch against <= mutation).
        $updated3 = $repo->update($trip->fresh(), [
            'total_seats' => 3,
            'rear_max_two_passengers' => true,
            'seat_price_cents' => 240,
            'points' => [
                ['lat' => -34.63, 'lng' => -58.43, 'json_address' => ['id' => 807, 'ciudad' => 'G']],
                ['lat' => -34.56, 'lng' => -58.36, 'json_address' => ['id' => 808, 'ciudad' => 'H']],
            ],
        ]);
        $updated3->refresh();
        $this->assertSame(240, (int) $updated3->seat_price_cents);
    }

    public function test_update_caps_seat_price_when_rear_comfort_changes_without_resending_points(): void
    {
        Config::set('carpoolear.module_max_price_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->andReturn(false);

        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        /** @var TripRepository $repo */
        $repo = Mockery::mock(
            TripRepository::class,
            [$geoService, $mercadoPagoService, $mapboxService]
        )->makePartial();

        $trip = Trip::factory()->create([
            'total_seats' => 4,
            'rear_max_two_passengers' => true,
            'seat_price_cents' => 1_500_000,
            'recommended_trip_price_cents' => 6_200_000,
            'maximum_trip_price_cents' => 7_658_177,
            'state' => Trip::STATE_READY,
        ]);

        $updated = $repo->update($trip, [
            'total_seats' => 5,
            'rear_max_two_passengers' => false,
            'seat_price_cents' => 1_500_000,
        ]);

        $updated->refresh();
        $this->assertSame(1_240_000, (int) $updated->seat_price_cents);
    }

    public function test_update_does_not_lower_seat_price_when_it_equals_computed_maximum(): void
    {
        // Mutation intent: update cap branch must keep strict `>` (`Line 226: GreaterToGreaterOrEqual` cluster).
        Config::set('carpoolear.module_max_price_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->andReturn(false);

        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        /** @var TripRepository $repo */
        $repo = Mockery::mock(
            TripRepository::class,
            [$geoService, $mercadoPagoService, $mapboxService]
        )->makePartial();
        $repo->shouldReceive('getTripInfo')->andReturn([
            'status' => true,
            'data' => ['maximum_trip_price_cents' => 1000, 'recommended_trip_price_cents' => 700],
        ]);

        $trip = Trip::factory()->create([
            'total_seats' => 1,
            'rear_max_two_passengers' => false,
            'seat_price_cents' => 140,
            'state' => Trip::STATE_READY,
        ]);
        $repo->addPoints($trip, [
            ['lat' => -34.60, 'lng' => -58.40, 'json_address' => ['id' => 811, 'ciudad' => 'A']],
            ['lat' => -34.59, 'lng' => -58.39, 'json_address' => ['id' => 812, 'ciudad' => 'B']],
        ]);

        $updated = $repo->update($trip, [
            'total_seats' => 1,
            'seat_price_cents' => 140,
            'points' => [
                ['lat' => -34.61, 'lng' => -58.41, 'json_address' => ['id' => 813, 'ciudad' => 'C']],
                ['lat' => -34.58, 'lng' => -58.38, 'json_address' => ['id' => 814, 'ciudad' => 'D']],
            ],
        ]);

        $updated->refresh();
        $this->assertSame(140, (int) $updated->seat_price_cents);
    }

    public function test_update_replaces_points_persists_recommended_price_and_maps_payment_coords(): void
    {
        // Mutation intent: preserve recommended-price save, point replacement/path regeneration and lat/lng payment mapping.
        // Kills: 504111811d143a35, adb294f1bb793f6c, 9a5ded833c49409e, efaf1746ee6762ca,
        //        99996c05fe1ad1cc, 8e05f298d0ad73bd, d95e5bc6b1d33820, 48013067c3ce547d.
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);
        Config::set('carpoolear.module_max_price_enabled', false);

        $oldPointsForSellado = null;
        $newPointsForSellado = null;

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')
            ->twice()
            ->andReturnUsing(function (array $points) use (&$oldPointsForSellado, &$newPointsForSellado) {
                if ($oldPointsForSellado === null) {
                    $oldPointsForSellado = $points;
                } else {
                    $newPointsForSellado = $points;
                }

                return false;
            });

        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        /** @var TripRepository $repo */
        $repo = Mockery::mock(
            TripRepository::class,
            [$geoService, $mercadoPagoService, $mapboxService]
        )->makePartial();
        $repo->shouldReceive('getTripInfo')->andReturn([
            'status' => true,
            'data' => [
                'recommended_trip_price_cents' => 654,
            ],
        ]);

        $trip = Trip::factory()->create([
            'recommended_trip_price_cents' => 100,
            'state' => Trip::STATE_READY,
        ]);
        $repo->addPoints($trip, [
            ['lat' => -34.60, 'lng' => -58.40, 'json_address' => ['id' => 901, 'ciudad' => 'OldA']],
            ['lat' => -34.59, 'lng' => -58.39, 'json_address' => ['id' => 902, 'ciudad' => 'OldB']],
        ]);

        $updated = $repo->update($trip, [
            'points' => [
                ['lat' => -34.55, 'lng' => -58.35, 'json_address' => ['id' => 903, 'ciudad' => 'NewA']],
                ['lat' => -34.54, 'lng' => -58.34, 'json_address' => ['id' => 904, 'ciudad' => 'NewB']],
            ],
        ]);

        $updated->refresh();
        $this->assertSame(654, (int) $updated->recommended_trip_price_cents);
        $this->assertSame('.903.904.', $updated->path);
        $this->assertCount(2, $updated->points);
        $this->assertSame([903, 904], $updated->points->pluck('json_address.id')->values()->all());

        $this->assertSame([[-34.6, -58.4], [-34.59, -58.39]], $oldPointsForSellado);
        $this->assertSame([[-34.55, -58.35], [-34.54, -58.34]], $newPointsForSellado);
    }

    public function test_update_does_not_charge_sellado_for_active_club_member_on_non_paid_to_paid_transition(): void
    {
        Config::set('carpoolear.module_trip_creation_payment_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_trips_threshold', 2);
        Config::set('carpoolear.module_trip_creation_payment_amount_cents', 1800);
        Config::set('carpoolear.module_max_price_enabled', false);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->twice()->andReturn(false, true);

        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mercadoPagoService->shouldReceive('createPaymentPreferenceForSellado')->never();

        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        /** @var TripRepository $repo */
        $repo = Mockery::mock(
            TripRepository::class,
            [$geoService, $mercadoPagoService, $mapboxService]
        )->makePartial();
        $repo->shouldReceive('getTripInfo')->andReturn(['status' => false]);

        $user = User::factory()->create(['monthly_donate' => true]);
        $trip = Trip::factory()->create([
            'user_id' => $user->id,
            'state' => Trip::STATE_READY,
            'payment_id' => null,
            'needs_sellado' => false,
        ]);
        Trip::factory()->count(2)->create(['user_id' => $user->id]);

        $repo->addPoints($trip, [
            ['lat' => -34.60, 'lng' => -58.40, 'json_address' => ['id' => 1001, 'ciudad' => 'OldA']],
            ['lat' => -34.59, 'lng' => -58.39, 'json_address' => ['id' => 1002, 'ciudad' => 'OldB']],
        ]);

        $updated = $repo->update($trip, [
            'points' => [
                ['lat' => -34.50, 'lng' => -58.30, 'json_address' => ['id' => 1003, 'ciudad' => 'NewA']],
                ['lat' => -34.49, 'lng' => -58.29, 'json_address' => ['id' => 1004, 'ciudad' => 'NewB']],
            ],
        ]);

        $updated->refresh();
        $this->assertNotSame(Trip::STATE_AWAITING_PAYMENT, $updated->state);
        $this->assertNull($updated->payment_id);
        $this->assertFalse((bool) $updated->needs_sellado);
    }

    public function test_update_triggers_new_sellado_payment_on_non_paid_to_paid_transition(): void
    {
        // Mutation intent: preserve strict gate condition for non-paid->paid transition and threshold boundary.
        // Kills: 961cc23104e94a97, 879b7f380fb694b8, 447b75ab63a85945, 189953df07063235,
        //        c29223e821b10dea, ba5bfa4ac32943cd.
        Config::set('carpoolear.module_trip_creation_payment_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_trips_threshold', 2);
        Config::set('carpoolear.module_trip_creation_payment_amount_cents', 1800);
        Config::set('carpoolear.module_max_price_enabled', false);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->twice()->andReturn(false, true);

        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mercadoPagoService->shouldReceive('createPaymentPreferenceForSellado')->never();

        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        /** @var TripRepository $repo */
        $repo = Mockery::mock(
            TripRepository::class,
            [$geoService, $mercadoPagoService, $mapboxService]
        )->makePartial();
        $repo->shouldReceive('getTripInfo')->andReturn(['status' => false]);

        $user = User::factory()->create();
        $trip = Trip::factory()->create([
            'user_id' => $user->id,
            'state' => Trip::STATE_READY,
            'payment_id' => 'existing_pref',
            'needs_sellado' => false,
        ]);
        Trip::factory()->count(2)->create(['user_id' => $user->id]);

        $repo->addPoints($trip, [
            ['lat' => -34.60, 'lng' => -58.40, 'json_address' => ['id' => 1001, 'ciudad' => 'OldA']],
            ['lat' => -34.59, 'lng' => -58.39, 'json_address' => ['id' => 1002, 'ciudad' => 'OldB']],
        ]);

        $updated = $repo->update($trip, [
            'points' => [
                ['lat' => -34.50, 'lng' => -58.30, 'json_address' => ['id' => 1003, 'ciudad' => 'NewA']],
                ['lat' => -34.49, 'lng' => -58.29, 'json_address' => ['id' => 1004, 'ciudad' => 'NewB']],
            ],
        ]);

        $updated->refresh();
        $this->assertSame(Trip::STATE_AWAITING_PAYMENT, $updated->state);
        $this->assertSame('existing_pref', $updated->payment_id);
        $this->assertTrue((bool) $updated->needs_sellado);
    }

    public function test_update_creates_sellado_preference_and_ephemeral_payment_url_without_payment_url_column(): void
    {
        if (Schema::hasColumn('trips', 'payment_url')) {
            Schema::table('trips', function (Blueprint $table): void {
                $table->dropColumn('payment_url');
            });
        }
        $this->assertFalse(Schema::hasColumn('trips', 'payment_url'));

        Config::set('carpoolear.module_trip_creation_payment_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_trips_threshold', 2);
        Config::set('carpoolear.module_trip_creation_payment_amount_cents', 1800);
        Config::set('carpoolear.module_max_price_enabled', false);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->twice()->andReturn(false, true);

        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mercadoPagoService->shouldReceive('createPaymentPreferenceForSellado')
            ->once()
            ->andReturn((object) [
                'id' => 'pref_new_456',
                'init_point' => 'https://pay.test/pref_new_456',
            ]);

        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        /** @var TripRepository $repo */
        $repo = Mockery::mock(
            TripRepository::class,
            [$geoService, $mercadoPagoService, $mapboxService]
        )->makePartial();
        $repo->shouldReceive('getTripInfo')->andReturn(['status' => false]);

        $user = User::factory()->create();
        $trip = Trip::factory()->create([
            'user_id' => $user->id,
            'state' => Trip::STATE_READY,
            'payment_id' => null,
            'needs_sellado' => false,
        ]);
        Trip::factory()->count(2)->create(['user_id' => $user->id]);

        $repo->addPoints($trip, [
            ['lat' => -34.60, 'lng' => -58.40, 'json_address' => ['id' => 1201, 'ciudad' => 'OldA']],
            ['lat' => -34.59, 'lng' => -58.39, 'json_address' => ['id' => 1202, 'ciudad' => 'OldB']],
        ]);

        $updated = $repo->update($trip, [
            'points' => [
                ['lat' => -34.50, 'lng' => -58.30, 'json_address' => ['id' => 1203, 'ciudad' => 'NewA']],
                ['lat' => -34.49, 'lng' => -58.29, 'json_address' => ['id' => 1204, 'ciudad' => 'NewB']],
            ],
        ]);

        $this->assertSame('https://pay.test/pref_new_456', $updated->payment_url);

        $updated->refresh();
        $this->assertSame(Trip::STATE_AWAITING_PAYMENT, $updated->state);
        $this->assertSame('pref_new_456', $updated->payment_id);
        $this->assertTrue((bool) $updated->needs_sellado);
    }

    public function test_update_does_not_trigger_sellado_when_module_disabled_even_if_route_changes_to_paid(): void
    {
        // Mutation intent: prevent relaxed boolean OR gates in update sellado trigger condition.
        // Kills: 36c540d16cc674f5, 681e7bcd48bf7b7f, b50e9041e39aac2e, 77b52754499d420c, 59c98589c9da49eb.
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);
        Config::set('carpoolear.module_trip_creation_payment_trips_threshold', 2);
        Config::set('carpoolear.module_trip_creation_payment_amount_cents', 1800);
        Config::set('carpoolear.module_max_price_enabled', false);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->twice()->andReturn(false, true);

        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mercadoPagoService->shouldReceive('createPaymentPreferenceForSellado')->never();

        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        /** @var TripRepository $repo */
        $repo = Mockery::mock(
            TripRepository::class,
            [$geoService, $mercadoPagoService, $mapboxService]
        )->makePartial();
        $repo->shouldReceive('getTripInfo')->andReturn(['status' => false]);

        $user = User::factory()->create();
        $trip = Trip::factory()->create([
            'user_id' => $user->id,
            'state' => Trip::STATE_READY,
            'payment_id' => null,
            'needs_sellado' => false,
        ]);
        Trip::factory()->create(['user_id' => $user->id]); // count == threshold boundary (2)

        $repo->addPoints($trip, [
            ['lat' => -34.60, 'lng' => -58.40, 'json_address' => ['id' => 1101, 'ciudad' => 'OldA']],
            ['lat' => -34.59, 'lng' => -58.39, 'json_address' => ['id' => 1102, 'ciudad' => 'OldB']],
        ]);

        $updated = $repo->update($trip, [
            'points' => [
                ['lat' => -34.50, 'lng' => -58.30, 'json_address' => ['id' => 1103, 'ciudad' => 'NewA']],
                ['lat' => -34.49, 'lng' => -58.29, 'json_address' => ['id' => 1104, 'ciudad' => 'NewB']],
            ],
        ]);

        $updated->refresh();
        $this->assertSame(Trip::STATE_READY, $updated->state);
        $this->assertNull($updated->payment_id);
        $this->assertFalse((bool) $updated->needs_sellado);
    }

    public function test_update_marks_sellado_needed_without_new_preference_when_completed_payment_exists(): void
    {
        // Mutation intent: preserve selladoAlreadyPaid branch in update (set needs_sellado + persist).
        // Kills: a38f3aa02684a67a, 8f0f4900b81196c4, 3922f273b08381d3.
        Config::set('carpoolear.module_trip_creation_payment_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_trips_threshold', 1);
        Config::set('carpoolear.module_trip_creation_payment_amount_cents', 1800);
        Config::set('carpoolear.module_max_price_enabled', false);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->twice()->andReturn(false, true);

        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mercadoPagoService->shouldReceive('createPaymentPreferenceForSellado')->never();

        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        /** @var TripRepository $repo */
        $repo = Mockery::mock(
            TripRepository::class,
            [$geoService, $mercadoPagoService, $mapboxService]
        )->makePartial();
        $repo->shouldReceive('getTripInfo')->andReturn(['status' => false]);

        $user = User::factory()->create();
        $trip = Trip::factory()->create([
            'user_id' => $user->id,
            'state' => Trip::STATE_READY,
            'payment_id' => 'paid_pref_1',
            'needs_sellado' => false,
        ]);
        Trip::factory()->create(['user_id' => $user->id]); // satisfy threshold
        PaymentAttempt::query()->create([
            'trip_id' => $trip->id,
            'user_id' => $user->id,
            'payment_id' => 'paid_pref_1',
            'payment_status' => PaymentAttempt::STATUS_COMPLETED,
            'amount_cents' => 1800,
        ]);

        $repo->addPoints($trip, [
            ['lat' => -34.60, 'lng' => -58.40, 'json_address' => ['id' => 1201, 'ciudad' => 'OldA']],
            ['lat' => -34.59, 'lng' => -58.39, 'json_address' => ['id' => 1202, 'ciudad' => 'OldB']],
        ]);

        $updated = $repo->update($trip, [
            'points' => [
                ['lat' => -34.50, 'lng' => -58.30, 'json_address' => ['id' => 1203, 'ciudad' => 'NewA']],
                ['lat' => -34.49, 'lng' => -58.29, 'json_address' => ['id' => 1204, 'ciudad' => 'NewB']],
            ],
        ]);

        $updated->refresh();
        $this->assertSame(Trip::STATE_READY, $updated->state);
        $this->assertSame('paid_pref_1', $updated->payment_id);
        $this->assertTrue((bool) $updated->needs_sellado);
    }

    public function test_update_clears_payment_state_when_route_no_longer_needs_sellado(): void
    {
        // Mutation intent: preserve module-enabled && !routeNeedsPayment elseif behavior and payment-state reset list.
        // Kills: 45f27ca691ab564d, 5bdf31da7f173533, 2c4d45590fbb4491, 2095960def72d398,
        //        f9febe68e921584f, 05f9966842a91f2c, 5e5980987ced1592, 2ff5b8a00050b688, 2b73a9ae7652cdd8.
        Config::set('carpoolear.module_trip_creation_payment_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_trips_threshold', 1);
        Config::set('carpoolear.module_max_price_enabled', false);

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $call = 0;
        $geoService->shouldReceive('doStopsRequireSellado')
            ->times(6)
            ->andReturnUsing(function () use (&$call): bool {
                $call++;

                return $call % 2 === 1;
            });

        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        /** @var TripRepository $repo */
        $repo = Mockery::mock(
            TripRepository::class,
            [$geoService, $mercadoPagoService, $mapboxService]
        )->makePartial();
        $repo->shouldReceive('getTripInfo')->andReturn(['status' => false]);

        $user = User::factory()->create();
        Trip::factory()->create(['user_id' => $user->id]);

        $statesToReset = [
            Trip::STATE_AWAITING_PAYMENT,
            Trip::STATE_PENDING_PAYMENT,
            Trip::STATE_PAYMENT_FAILED,
        ];

        foreach ($statesToReset as $idx => $state) {
            $trip = Trip::factory()->create([
                'user_id' => $user->id,
                'state' => $state,
                'payment_id' => 'pref_to_clear_'.$idx,
                'needs_sellado' => true,
            ]);

            $repo->addPoints($trip, [
                ['lat' => -34.60, 'lng' => -58.40, 'json_address' => ['id' => 1301 + $idx * 10, 'ciudad' => 'OldA']],
                ['lat' => -34.59, 'lng' => -58.39, 'json_address' => ['id' => 1302 + $idx * 10, 'ciudad' => 'OldB']],
            ]);

            $updated = $repo->update($trip, [
                'points' => [
                    ['lat' => -34.70, 'lng' => -58.50, 'json_address' => ['id' => 1303 + $idx * 10, 'ciudad' => 'NewA']],
                    ['lat' => -34.69, 'lng' => -58.49, 'json_address' => ['id' => 1304 + $idx * 10, 'ciudad' => 'NewB']],
                ],
            ]);

            $updated->refresh();
            $this->assertFalse((bool) $updated->needs_sellado);
            $this->assertNull($updated->payment_id);
            $this->assertSame(Trip::STATE_READY, $updated->state);
        }
    }

    public function test_request_osrm_for_trip_info_coords_retries_fallback_base_after_primary_server_error(): void
    {
        // Mutation intent: preserve primary/fallback URL list (cast/rtrim/filter/unique/values), empty-base skip,
        // upstream path concat, server-error warning+continue, and Ok-route early return on the next base.
        // Kills (report 20260428_2310, TripRepository ~796–859): e.g. 72265ff1791736f6, f6b19801eab80bfa,
        //        51a2c0ff375f8dea, 30aa14234c8db9f1, e993418967687bfd, fabd9cf8b0cca90e.
        Config::set('carpoolear.osrm_router_base_url', 'https://primary.test/');
        Config::set('carpoolear.osrm_router_fallback_base_url', 'https://fallback.test/');

        Log::spy();

        $coords = '-1,-2;-3,-4';
        $expectedPath = '/route/v1/driving/'.$coords.'?overview=false&alternatives=true&steps=true';

        Http::fake(function (\Illuminate\Http\Client\Request $request) use ($expectedPath) {
            if (str_contains($request->url(), 'primary.test')) {
                return Http::response('unavailable', 503);
            }
            if (str_contains($request->url(), 'fallback.test')) {
                $parts = parse_url($request->url());
                $pathQuery = ($parts['path'] ?? '').(isset($parts['query']) ? '?'.$parts['query'] : '');
                if ($pathQuery !== $expectedPath) {
                    return Http::response(['error' => 'wrong path'], 500);
                }

                return Http::response([
                    'code' => 'Ok',
                    'routes' => [['distance' => 10.0, 'duration' => 20.0]],
                ], 200);
            }

            return Http::response('unexpected host', 500);
        });

        $result = $this->invokeRequestOsrmForTripInfoCoords($this->repo(), $coords, 'hp-fallback');

        $this->assertSame('route', $result['status']);
        $this->assertSame('Ok', $result['payload']['code']);
        $this->assertSame(10.0, (float) $result['payload']['routes'][0]['distance']);

        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context): bool {
            return $message === '[trip_route|getTripInfo] OSRM HTTP server error'
                && $context['base'] === 'https://primary.test'
                && $context['hashed_points'] === 'hp-fallback'
                && $context['http_status'] === 503;
        })->once();
    }

    public function test_request_osrm_for_trip_info_coords_exception_log_truncates_long_coords_preview(): void
    {
        // Mutation intent: preserve Throwable catch branch, warning payload (base, hashed_points, message, exception),
        // and coords_preview truncation for inputs longer than 120 chars.
        // Kills (lines ~812–820): e.g. 51a2c0ff375f8dea, ccc455b262c0c774, ab79c53630730ce2.
        Config::set('carpoolear.osrm_router_base_url', 'https://only.test');
        Config::set('carpoolear.osrm_router_fallback_base_url', null);

        Log::spy();

        $longCoords = str_repeat('9', 121);
        $expectedPreview = substr($longCoords, 0, 120).'…';

        Http::fake(function () {
            throw new \RuntimeException('dns failed');
        });

        $result = $this->invokeRequestOsrmForTripInfoCoords($this->repo(), $longCoords, 'hp-exc');

        $this->assertSame('osrm_unreachable', $result['status']);

        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context) use ($expectedPreview, $longCoords): bool {
            return $message === '[trip_route|getTripInfo] OSRM request exception'
                && $context['hashed_points'] === 'hp-exc'
                && $context['base'] === 'https://only.test'
                && $context['coords_preview'] === $expectedPreview
                && $context['coords_preview'] !== $longCoords
                && $context['message'] === 'dns failed'
                && $context['exception'] === \RuntimeException::class;
        })->once();
    }

    public function test_request_osrm_for_trip_info_coords_server_error_log_truncates_long_body_preview(): void
    {
        // Mutation intent: preserve server-error branch body_preview truncation (500 chars + ellipsis) and http_status wiring.
        // Kills (lines ~826–836): e.g. 7609f53a3c60a9f5, a1e004a075b2b395.
        Config::set('carpoolear.osrm_router_base_url', 'https://err.test');
        Config::set('carpoolear.osrm_router_fallback_base_url', null);

        Log::spy();

        $body = str_repeat('Z', 600);
        $expectedPreview = substr($body, 0, 500).'…';

        Http::fake(['*' => Http::response($body, 502)]);

        $result = $this->invokeRequestOsrmForTripInfoCoords($this->repo(), '0,0;1,1', 'hp-body');

        $this->assertSame('osrm_unreachable', $result['status']);

        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context) use ($expectedPreview): bool {
            return $message === '[trip_route|getTripInfo] OSRM HTTP server error'
                && ($context['body_preview'] ?? null) === $expectedPreview
                && $context['http_status'] === 502;
        })->once();
    }

    public function test_request_osrm_for_trip_info_coords_logs_debug_summary_and_returns_osrm_no_route_for_ok_without_routes(): void
    {
        // Mutation intent: preserve debug summary keys (payload_is_array, osrm_code/message coalesce) and final
        // osrm_no_route return when last JSON payload is array but success route gate fails.
        // Kills (lines ~840–864): e.g. dfbab4538c8e66af, 39ec0f52a2653f5e, 7cf34f81cfbcb581.
        Config::set('carpoolear.osrm_router_base_url', 'https://okempty.test');
        Config::set('carpoolear.osrm_router_fallback_base_url', null);

        Http::fake(['*' => Http::response([
            'code' => 'Ok',
            'routes' => [],
        ], 200)]);

        $result = $this->invokeRequestOsrmForTripInfoCoords($this->repo(), '9,9;8,8', 'hp-dbg');

        $this->assertSame('osrm_no_route', $result['status']);
        $this->assertSame('Ok', $result['payload']['code']);
        $this->assertSame([], $result['payload']['routes']);

    }

    public function test_request_osrm_for_trip_info_coords_skips_non_array_json_and_returns_unreachable(): void
    {
        // Mutation intent: preserve non-array payload guard (continue without lastPayload) and debug summary for scalar JSON.
        // Kills (lines ~849–867): e.g. f7bdf64c50887553, c76f7a03acee781a.
        Config::set('carpoolear.osrm_router_base_url', 'https://scalar.test');
        Config::set('carpoolear.osrm_router_fallback_base_url', null);

        Http::fake(['*' => Http::response('"just-a-string"', 200, ['Content-Type' => 'application/json'])]);

        $result = $this->invokeRequestOsrmForTripInfoCoords($this->repo(), '2,2', 'hp-str');

        $this->assertSame('osrm_unreachable', $result['status']);

    }

    public function test_request_osrm_for_trip_info_coords_skips_empty_primary_base_and_uses_fallback(): void
    {
        // Mutation intent: empty primary base must hit `continue` (not `break`) so the fallback URL is requested once.
        // Kills: `e4c5b9e3190c1e1c`, `8221b8c1988dceea`, `ae3dbf7954ba3af3`.
        Config::set('carpoolear.osrm_router_base_url', '');
        Config::set('carpoolear.osrm_router_fallback_base_url', 'https://fbonly.test/');

        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            if (str_contains($request->url(), 'fbonly.test')) {
                return Http::response([
                    'code' => 'Ok',
                    'routes' => [['distance' => 1.0, 'duration' => 2.0]],
                ], 200);
            }

            return Http::response('unexpected', 500);
        });

        $result = $this->invokeRequestOsrmForTripInfoCoords($this->repo(), '1,1;2,2', 'hp-skip');

        $this->assertSame('route', $result['status']);
        $recorded = Http::recorded();
        $this->assertCount(1, $recorded);
        $this->assertStringContainsString('fbonly.test', $recorded[0][0]->url());
    }

    public function test_store_trip_info_success_caches_route_and_logs_ttl_when_cache_enabled(): void
    {
        // Mutation intent: preserve `if (! $cacheBypass)` branch, max(3600, ttl) cast, RouteCache::updateOrCreate
        // keys, and info log payload including ttl_seconds.
        // Kills (lines ~914–932): e.g. a13adcc10a2ff2b6, f7cdf43a06f617ce, 69479fd6cb8eb1c8, 5fe8b1a88e1272b8,
        //        d534ed6b58996524.
        Config::set('carpoolear.trip_route_cache_bypass', false);
        Config::set('carpoolear.trip_route_cache_ttl_success_seconds', 7200);
        Config::set('carpoolear.module_max_price_fuel_price', 1300);
        Config::set('carpoolear.module_max_price_kilometer_by_liter', 13);
        Config::set('carpoolear.module_max_price_price_variance_tolls', 0);
        Config::set('carpoolear.module_max_price_price_variance_max_extra', 15);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);

        $points = [
            ['lat' => -27.111, 'lng' => -55.222],
            ['lat' => -27.333, 'lng' => -55.444],
        ];
        $hashedPoints = hash('sha256', json_encode($points));
        \DB::table('route_cache')->where('hashed_points', $hashedPoints)->delete();

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->once()->andReturn(false);
        $geoService->shouldReceive('hasExactlyOneStopInCostaAtlanticaZone')->once()->andReturn(false);
        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);
        $repo = new TripRepository($geoService, $mercadoPagoService, $mapboxService);

        $distanceM = 5000.0;
        $durationS = 600.0;
        $response = $this->invokeStoreTripInfoSuccess($repo, $points, $hashedPoints, $distanceM, $durationS, 'osrm');

        $this->assertTrue($response['status']);
        $this->assertSame($distanceM, (float) $response['data']['distance']);
        $this->assertSame($durationS, (float) $response['data']['duration']);
        $this->assertSame(750.0, (float) $response['data']['co2']);

        $row = RouteCache::query()->where('hashed_points', $hashedPoints)->first();
        $this->assertNotNull($row);
        $this->assertEquals($points, $row->points);
        $this->assertEquals($response, $row->route_data);
        $this->assertGreaterThanOrEqual(now()->addSeconds(7190)->timestamp, $row->expires_at->timestamp);
        $this->assertLessThanOrEqual(now()->addSeconds(7210)->timestamp, $row->expires_at->timestamp);

    }

    public function test_store_trip_info_success_clamps_ttl_to_minimum_3600_seconds(): void
    {
        // Mutation intent: preserve max(3600, (int) ttl) so sub-hour configured TTL still caches for one hour.
        // Kills (line ~915): e.g. e7b51dd635959c84, 3d7d37f38df57679, 0ea6d4865aad4ef6.
        Config::set('carpoolear.trip_route_cache_bypass', false);
        Config::set('carpoolear.trip_route_cache_ttl_success_seconds', 500);
        Config::set('carpoolear.module_max_price_fuel_price', 1300);
        Config::set('carpoolear.module_max_price_kilometer_by_liter', 13);
        Config::set('carpoolear.module_max_price_price_variance_tolls', 0);
        Config::set('carpoolear.module_max_price_price_variance_max_extra', 15);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);

        $points = [
            ['lat' => -26.101, 'lng' => -54.201],
            ['lat' => -26.301, 'lng' => -54.401],
        ];
        $hashedPoints = hash('sha256', json_encode($points));
        \DB::table('route_cache')->where('hashed_points', $hashedPoints)->delete();

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->once()->andReturn(false);
        $geoService->shouldReceive('hasExactlyOneStopInCostaAtlanticaZone')->once()->andReturn(false);
        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);
        $repo = new TripRepository($geoService, $mercadoPagoService, $mapboxService);

        $this->invokeStoreTripInfoSuccess($repo, $points, $hashedPoints, 1000.0, 60.0, 'mapbox');

        $row = RouteCache::query()->where('hashed_points', $hashedPoints)->first();
        $this->assertNotNull($row);
        $this->assertGreaterThanOrEqual(now()->addSeconds(3590)->timestamp, $row->expires_at->timestamp);
        $this->assertLessThanOrEqual(now()->addSeconds(3610)->timestamp, $row->expires_at->timestamp);

    }

    public function test_store_trip_info_success_skips_cache_write_and_logs_bypass_when_cache_bypass_enabled(): void
    {
        // Mutation intent: preserve else-branch info log and absence of RouteCache::updateOrCreate when bypass is true.
        // Kills: c51164942b9342ee, 91c93b9ba1bc1ca7, 13f50b320aa39fa5, 34396ae1a31d6d0b, 129a87893abf9b5b,
        //        235970f651ee8726, 7c582ddd9778cadf, 98ec8f0825f66ac9.
        Config::set('carpoolear.trip_route_cache_bypass', true);
        Config::set('carpoolear.module_max_price_fuel_price', 1300);
        Config::set('carpoolear.module_max_price_kilometer_by_liter', 13);
        Config::set('carpoolear.module_max_price_price_variance_tolls', 0);
        Config::set('carpoolear.module_max_price_price_variance_max_extra', 15);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);

        $points = [
            ['lat' => -25.101, 'lng' => -53.201],
            ['lat' => -25.301, 'lng' => -53.401],
        ];
        $hashedPoints = hash('sha256', json_encode($points));
        \DB::table('route_cache')->where('hashed_points', $hashedPoints)->delete();
        $this->assertNull(RouteCache::query()->where('hashed_points', $hashedPoints)->first());

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->once()->andReturn(true);
        $geoService->shouldReceive('hasExactlyOneStopInCostaAtlanticaZone')->once()->andReturn(false);
        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);
        $repo = new TripRepository($geoService, $mercadoPagoService, $mapboxService);

        $response = $this->invokeStoreTripInfoSuccess($repo, $points, $hashedPoints, 2000.0, 120.0, 'mapbox');

        $this->assertTrue($response['status']);
        $this->assertTrue($response['data']['route_needs_payment']);
        $this->assertNull(RouteCache::query()->where('hashed_points', $hashedPoints)->first());

    }

    public function test_store_trip_info_success_computes_price_cents_tolls_sellado_and_max_cap(): void
    {
        // Mutation intent: preserve tolls/max-variance rounding, sellado cents ternary, and co2 = distance * 0.15.
        // Kills (lines ~880–897): e.g. 7da4e055bdca64b5, 7fad2a2e5e10e63c, c2da84f13b1b0a35, 9a296326dd646b61.
        Config::set('carpoolear.trip_route_cache_bypass', true);
        Config::set('carpoolear.module_max_price_fuel_price', 1000);
        Config::set('carpoolear.module_max_price_kilometer_by_liter', 10);
        Config::set('carpoolear.module_max_price_price_variance_tolls', 10);
        Config::set('carpoolear.module_max_price_price_variance_max_extra', 15);
        Config::set('carpoolear.module_trip_creation_payment_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_amount_cents', 50);

        $points = [
            ['lat' => -24.101, 'lng' => -52.201],
            ['lat' => -24.301, 'lng' => -52.401],
        ];
        $hashedPoints = hash('sha256', json_encode($points));

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->once()->andReturn(false);
        $geoService->shouldReceive('hasExactlyOneStopInCostaAtlanticaZone')->once()->andReturn(false);
        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);
        $repo = new TripRepository($geoService, $mercadoPagoService, $mapboxService);

        $distanceM = 1000.0;
        $response = $this->invokeStoreTripInfoSuccess($repo, $points, $hashedPoints, $distanceM, 90.0, 'osrm');

        $this->assertSame(150.0, (float) $response['data']['co2']);
        $this->assertFalse($response['data']['route_needs_payment']);
        $this->assertFalse($response['data']['pricing_breakdown']['includes_sellado']);
        $this->assertSame(0, (int) $response['data']['pricing_breakdown']['sellado_cents']);
        $this->assertSame(11000, (int) $response['data']['recommended_trip_price_cents']);
        $this->assertSame(12650, (int) $response['data']['maximum_trip_price_cents']);
    }

    public function test_routing_service_unavailable_response_returns_translated_error_payload(): void
    {
        // Mutation intent: preserve fail-response shape and trans-backed message for routingServiceUnavailableResponse().
        // Kills (lines ~948–952): e.g. 16feca025c66f5a4, 4a7418dc825a7a6d, efcb09892c18b739, 68342f95e8d82f3f.
        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);
        $repo = new TripRepository($geoService, $mercadoPagoService, $mapboxService);

        $payload = $this->invokeRoutingServiceUnavailableResponse($repo);

        $expected = [
            'status' => false,
            'data' => null,
            'message' => trans('errors.routing_service_unavailable'),
            'error_code' => 'routing_service_unavailable',
        ];
        $this->assertEquals($expected, $payload);
    }

    public function test_generate_trip_friend_visibility_skips_public_trips(): void
    {
        // Mutation intent: outer guard `friendship_type_id < 2` (`TripRepository.php` ~69) must stay strict; public trips (`PRIVACY_PUBLIC = 2`) must not execute either SQL insert branch.
        // Kills: `GreaterToGreaterOrEqual` / `IfNegated` clusters that widen the `< 2` comparison or skip the early exit.
        $driver = User::factory()->create();
        $friend = User::factory()->create();
        $driver->allFriends()->attach($friend->id, ['state' => User::FRIEND_ACCEPTED]);

        $publicTrip = Trip::factory()->create([
            'user_id' => $driver->id,
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'trip_date' => Carbon::now()->addDay(),
        ]);

        $this->repo()->generateTripFriendVisibility($publicTrip);

        $this->assertSame(0, (int) DB::table('user_visibility_trip')->where('trip_id', $publicTrip->id)->count());
    }

    public function test_search_hides_carpooleado_trips_when_hide_carpooleado_is_true(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->saveQuietly();

        $available = Trip::factory()->create([
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
            'total_seats' => 2,
            'trip_date' => Carbon::now()->addDay(),
        ]);

        $full = Trip::factory()->create([
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
            'total_seats' => 1,
            'trip_date' => Carbon::now()->addDay(),
        ]);
        Passenger::factory()->aceptado()->create([
            'trip_id' => $full->id,
            'user_id' => User::factory()->create()->id,
        ]);

        $this->assertSame(0, (int) $full->fresh()->seats_available);

        $all = $this->repo()->search($admin, [
            'page' => 1,
            'page_size' => 10,
        ]);
        $allIds = collect($all->items())->pluck('id');
        $this->assertTrue($allIds->contains($available->id));
        $this->assertTrue($allIds->contains($full->id));

        $filtered = $this->repo()->search($admin, [
            'hide_carpooleado' => 'true',
            'page' => 1,
            'page_size' => 10,
        ]);
        $filteredIds = collect($filtered->items())->pluck('id');
        $this->assertTrue($filteredIds->contains($available->id));
        $this->assertFalse($filteredIds->contains($full->id));
    }

    public function test_search_filters_by_allow_preference_flags_when_set(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->saveQuietly();

        $allowsAnimals = Trip::factory()->create([
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
            'allow_animals' => true,
            'allow_smoking' => false,
            'allow_kids' => false,
            'trip_date' => Carbon::now()->addDay(),
        ]);
        $allowsSmoking = Trip::factory()->create([
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
            'allow_animals' => false,
            'allow_smoking' => true,
            'allow_kids' => false,
            'trip_date' => Carbon::now()->addDay(),
        ]);
        $allowsKids = Trip::factory()->create([
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'state' => Trip::STATE_READY,
            'needs_sellado' => 0,
            'allow_animals' => false,
            'allow_smoking' => false,
            'allow_kids' => true,
            'trip_date' => Carbon::now()->addDay(),
        ]);

        $animalsOnly = collect($this->repo()->search($admin, [
            'allow_animals' => 'true',
            'page' => 1,
            'page_size' => 10,
        ])->items())->pluck('id');
        $this->assertTrue($animalsOnly->contains($allowsAnimals->id));
        $this->assertFalse($animalsOnly->contains($allowsSmoking->id));
        $this->assertFalse($animalsOnly->contains($allowsKids->id));

        $noSmoking = collect($this->repo()->search($admin, [
            'allow_smoking' => 'false',
            'page' => 1,
            'page_size' => 10,
        ])->items())->pluck('id');
        $this->assertTrue($noSmoking->contains($allowsAnimals->id));
        $this->assertFalse($noSmoking->contains($allowsSmoking->id));
        $this->assertTrue($noSmoking->contains($allowsKids->id));

        $all = collect($this->repo()->search($admin, [
            'page' => 1,
            'page_size' => 10,
        ])->items())->pluck('id');
        $this->assertTrue($all->contains($allowsAnimals->id));
        $this->assertTrue($all->contains($allowsSmoking->id));
        $this->assertTrue($all->contains($allowsKids->id));
    }

    /**
     * @return array<string, mixed>
     */
    private function createTripPayload(User $user, array $overrides = []): array
    {
        return array_merge([
            'user_id' => $user->id,
            'is_passenger' => 0,
            'from_town' => 'A',
            'to_town' => 'B',
            'trip_date' => Carbon::now()->addHour(),
            'total_seats' => 1,
            'friendship_type_id' => Trip::PRIVACY_PUBLIC,
            'estimated_time' => '01:00',
            'distance' => 10,
            'co2' => 1,
            'description' => 'La contribución es de $24000 por persona',
            'mail_send' => false,
            'seat_price_cents' => 1500000,
            'points' => [
                ['lat' => -34.6, 'lng' => -58.4, 'json_address' => ['id' => 9001, 'ciudad' => 'Origen']],
            ],
        ], $overrides);
    }

    public function test_create_dispatches_llm_contribution_check_for_the_saved_trip(): void
    {
        Config::set('carpoolear.module_max_price_enabled', false);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);
        Queue::fake();

        $repo = $this->makeTripRepoPartialForCreate(['status' => false], false);
        $trip = $repo->create($this->createTripPayload(User::factory()->create()));

        $this->assertNotNull($trip->id);
        Queue::assertPushed(
            CheckTripContributionWithLlm::class,
            fn (CheckTripContributionWithLlm $job) => $job->tripId === $trip->id
        );
    }

    public function test_create_no_longer_runs_the_description_amount_heuristic(): void
    {
        Config::set('carpoolear.module_max_price_enabled', false);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);
        Queue::fake();

        $repo = $this->makeTripRepoPartialForCreate(['status' => false], false);
        $trip = $repo->create($this->createTripPayload(User::factory()->create()));

        $trip->refresh();
        $this->assertFalse($trip->has_potential_excess_contribution);
        $this->assertNull($trip->description_potential_seat_price_cents);
        $this->assertNull($trip->exceso_contribucion_status);
    }

    public function test_create_skips_llm_contribution_check_without_description(): void
    {
        Config::set('carpoolear.module_max_price_enabled', false);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);
        Queue::fake();

        $repo = $this->makeTripRepoPartialForCreate(['status' => false], false);
        $repo->create($this->createTripPayload(User::factory()->create(), ['description' => '  ']));

        Queue::assertNotPushed(CheckTripContributionWithLlm::class);
    }

    public function test_create_succeeds_even_when_the_llm_contribution_check_fails(): void
    {
        Config::set('carpoolear.module_max_price_enabled', false);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);
        Config::set('queue.default', 'sync');
        Config::set('services.openrouter.api_key', 'test-openrouter-key');
        Config::set('services.openrouter.base_url', 'https://openrouter.test/api/v1');
        Http::fake(['openrouter.test/*' => Http::response('upstream down', 503)]);

        $repo = $this->makeTripRepoPartialForCreate(['status' => false], false);
        $trip = $repo->create($this->createTripPayload(User::factory()->create()));

        $this->assertTrue($trip->exists);
        $this->assertNotNull(Trip::find($trip->id));
        Http::assertSentCount(1);
    }

    public function test_update_dispatches_llm_contribution_check_when_description_changes(): void
    {
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);
        Config::set('carpoolear.module_max_price_enabled', false);
        Queue::fake();

        $trip = Trip::factory()->create([
            'seat_price_cents' => 1500000,
            'description' => 'Contribución $15000',
            'has_potential_excess_contribution' => false,
            'description_potential_seat_price_cents' => null,
        ]);

        $updated = $this->repo()->update($trip, [
            'description' => 'La contribución es de $24000 por persona',
            'seat_price_cents' => 1500000,
        ]);

        Queue::assertPushed(
            CheckTripContributionWithLlm::class,
            fn (CheckTripContributionWithLlm $job) => $job->tripId === $trip->id
        );
        $updated->refresh();
        $this->assertFalse($updated->has_potential_excess_contribution);
        $this->assertNull($updated->description_potential_seat_price_cents);
    }

    public function test_update_dispatches_llm_contribution_check_when_seat_price_changes(): void
    {
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);
        Config::set('carpoolear.module_max_price_enabled', false);
        Queue::fake();

        $trip = Trip::factory()->create([
            'seat_price_cents' => 1500000,
            'description' => 'Contribución $15000',
        ]);

        $this->repo()->update($trip, ['seat_price_cents' => 1000000]);

        Queue::assertPushed(CheckTripContributionWithLlm::class, 1);
    }

    public function test_update_skips_llm_contribution_check_when_description_and_price_are_unchanged(): void
    {
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);
        Config::set('carpoolear.module_max_price_enabled', false);
        Queue::fake();

        $trip = Trip::factory()->create([
            'seat_price_cents' => 1500000,
            'description' => 'Contribución $15000',
        ]);

        $this->repo()->update($trip, [
            'description' => 'Contribución $15000',
            'seat_price_cents' => 1500000,
            'total_seats' => 2,
        ]);

        Queue::assertNotPushed(CheckTripContributionWithLlm::class);
    }

    public function test_create_passes_selected_route_index_to_get_trip_info(): void
    {
        Config::set('carpoolear.module_max_price_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);
        Queue::fake();

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->andReturn(false);
        $geoService->shouldReceive('hasExactlyOneStopInCostaAtlanticaZone')->andReturn(false);
        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        /** @var TripRepository $repo */
        $repo = Mockery::mock(
            TripRepository::class,
            [$geoService, $mercadoPagoService, $mapboxService]
        )->makePartial();

        $user = User::factory()->create();
        $repo->shouldReceive('getTripInfo')
            ->once()
            ->with(
                Mockery::type('array'),
                1,
                Mockery::on(fn ($owner) => $owner instanceof User && (int) $owner->id === (int) $user->id),
                []
            )
            ->andReturn([
                'status' => true,
                'data' => [
                    'maximum_trip_price_cents' => 220,
                    'recommended_trip_price_cents' => 110,
                ],
            ]);
        $repo->shouldReceive('addPoints')->andReturnNull();
        $repo->shouldReceive('generateTripPath')->andReturnNull();
        $repo->shouldReceive('generateTripFriendVisibility')->andReturnNull();

        $trip = $repo->create($this->createTripPayload($user, [
            'selected_route_index' => 1,
            'distance' => 120000,
        ]));

        $this->assertSame(1, (int) $trip->fresh()->selected_route_index);
        $this->assertSame(220, (int) $trip->fresh()->maximum_trip_price_cents);
    }

    public function test_create_stores_route_vias_and_prices_that_shaped_route(): void
    {
        Config::set('carpoolear.module_max_price_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);
        Queue::fake();

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->andReturn(false);
        $geoService->shouldReceive('hasExactlyOneStopInCostaAtlanticaZone')->andReturn(false);
        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        /** @var TripRepository $repo */
        $repo = Mockery::mock(
            TripRepository::class,
            [$geoService, $mercadoPagoService, $mapboxService]
        )->makePartial();

        $user = User::factory()->create();
        $vias = [
            ['after_point_index' => 0, 'lat' => -33.0, 'lng' => -60.6],
        ];
        $repo->shouldReceive('getTripInfo')
            ->once()
            ->with(
                Mockery::type('array'),
                0,
                Mockery::on(fn ($owner) => $owner instanceof User && (int) $owner->id === (int) $user->id),
                $vias
            )
            ->andReturn([
                'status' => true,
                'data' => [
                    'maximum_trip_price_cents' => 900,
                    'recommended_trip_price_cents' => 450,
                    'distance' => 180000,
                ],
            ]);
        $repo->shouldReceive('addPoints')->andReturnNull();
        $repo->shouldReceive('generateTripPath')->andReturnNull();
        $repo->shouldReceive('generateTripFriendVisibility')->andReturnNull();

        $trip = $repo->create($this->createTripPayload($user, [
            'route_vias' => $vias,
            'distance' => 180000,
            'points' => [
                ['lat' => -34.6, 'lng' => -58.4, 'json_address' => ['id' => 1, 'ciudad' => 'Origen']],
                ['lat' => -31.4, 'lng' => -64.2, 'json_address' => ['id' => 2, 'ciudad' => 'Destino']],
            ],
        ]));

        $this->assertEquals($vias, $trip->fresh()->route_vias);
        $this->assertSame(900, (int) $trip->fresh()->maximum_trip_price_cents);
    }

    public function test_update_replaces_route_vias_and_reprices_the_shaped_route(): void
    {
        Config::set('carpoolear.module_max_price_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);
        Queue::fake();

        $geoService = Mockery::mock(GeoService::class);
        $geoService->shouldReceive('getPaidRegions')->andReturn([]);
        $geoService->shouldReceive('doStopsRequireSellado')->andReturn(false);
        $geoService->shouldReceive('hasExactlyOneStopInCostaAtlanticaZone')->andReturn(false);
        $mercadoPagoService = Mockery::mock(MercadoPagoService::class);
        $mapboxService = Mockery::mock(MapboxDirectionsRouteService::class);

        /** @var TripRepository $repo */
        $repo = Mockery::mock(
            TripRepository::class,
            [$geoService, $mercadoPagoService, $mapboxService]
        )->makePartial();

        $user = User::factory()->create();
        $trip = Trip::factory()->create(['user_id' => $user->id, 'distance' => 1000]);
        $vias = [
            ['after_point_index' => 0, 'lat' => -32.5, 'lng' => -61.2],
        ];
        $repo->shouldReceive('getTripInfo')
            ->once()
            ->with(
                Mockery::type('array'),
                0,
                Mockery::on(fn ($owner) => $owner instanceof User && (int) $owner->id === (int) $user->id),
                $vias
            )
            ->andReturn([
                'status' => true,
                'data' => [
                    'maximum_trip_price_cents' => 700,
                    'recommended_trip_price_cents' => 300,
                ],
            ]);
        $repo->shouldReceive('deletePoints')->andReturnNull();
        $repo->shouldReceive('addPoints')->andReturnNull();
        $repo->shouldReceive('generateTripPath')->andReturnNull();

        $repo->update($trip, [
            'points' => [
                ['lat' => -34.6, 'lng' => -58.4, 'address' => 'Origen', 'json_address' => ['ciudad' => 'Origen']],
                ['lat' => -31.4, 'lng' => -64.2, 'address' => 'Destino', 'json_address' => ['ciudad' => 'Destino']],
            ],
            'route_vias' => $vias,
            'distance' => 160000,
            'selected_route_index' => 0,
        ]);

        $this->assertEquals($vias, $trip->fresh()->route_vias);
        $this->assertSame(700, (int) $trip->fresh()->maximum_trip_price_cents);
    }

    public function test_create_stores_maximum_trip_price_cents_from_trip_info(): void
    {
        Config::set('carpoolear.module_max_price_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);
        Queue::fake();

        $repo = $this->makeTripRepoPartialForCreate([
            'status' => true,
            'data' => [
                'maximum_trip_price_cents' => 10000000,
                'recommended_trip_price_cents' => 8000000,
            ],
        ], false);
        $trip = $repo->create($this->createTripPayload(User::factory()->create(), [
            'seat_price_cents' => 1500000,
        ]));

        $this->assertSame(10000000, $trip->fresh()->maximum_trip_price_cents);
    }

    public function test_create_leaves_maximum_trip_price_cents_null_without_trip_info(): void
    {
        Config::set('carpoolear.module_max_price_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);
        Queue::fake();

        $repo = $this->makeTripRepoPartialForCreate(['status' => false], false);
        $trip = $repo->create($this->createTripPayload(User::factory()->create()));

        $this->assertNull($trip->fresh()->maximum_trip_price_cents);
    }

    public function test_update_with_points_refreshes_maximum_and_rechecks_the_description(): void
    {
        Config::set('carpoolear.module_max_price_enabled', true);
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);
        Queue::fake();

        $repo = $this->makeTripRepoPartialForCreate([
            'status' => true,
            'data' => [
                'maximum_trip_price_cents' => 10000000,
                'recommended_trip_price_cents' => 8000000,
            ],
        ], false);
        $trip = Trip::factory()->create([
            'seat_price_cents' => 1500000,
            'description' => 'Contribución $18000',
            'maximum_trip_price_cents' => 5000000,
            'state' => Trip::STATE_READY,
        ]);

        $repo->update($trip, [
            'seat_price_cents' => 1500000,
            'points' => [
                ['lat' => -34.61, 'lng' => -58.41, 'json_address' => ['id' => 9101, 'ciudad' => 'C']],
                ['lat' => -31.42, 'lng' => -64.18, 'json_address' => ['id' => 9102, 'ciudad' => 'D']],
            ],
        ]);

        $this->assertSame(10000000, $trip->fresh()->maximum_trip_price_cents);
        Queue::assertPushed(
            CheckTripContributionWithLlm::class,
            fn (CheckTripContributionWithLlm $job) => $job->tripId === $trip->id
        );
    }

    public function test_update_rechecks_the_description_when_rear_seat_comfort_changes_the_seat_maximum(): void
    {
        Config::set('carpoolear.module_trip_creation_payment_enabled', false);
        Config::set('carpoolear.module_max_price_enabled', true);
        Queue::fake();

        $trip = Trip::factory()->create([
            'seat_price_cents' => 1500000,
            'description' => 'Contribución $22000',
            'maximum_trip_price_cents' => 10000000,
            'rear_max_two_passengers' => false,
        ]);

        $this->repo()->update($trip, ['rear_max_two_passengers' => true]);

        Queue::assertPushed(CheckTripContributionWithLlm::class, 1);
    }
}
