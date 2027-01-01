<?php

namespace Tests\Unit\Repository;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Mockery;
use STS\Models\Rating;
use STS\Models\Trip;
use STS\Models\User;
use STS\Repository\RatingRepository;
use Tests\TestCase;

class RatingRepositoryTest extends TestCase
{
    private static bool $availablesRatingsViewPrepared = false;

    protected function setUp(): void
    {
        parent::setUp();

        // `getRatingsCount` queries `availables_ratings`, which is not shipped in repo migrations (production view).
        // Create once per process, and recreate only if a database refresh dropped it.
        if (! self::$availablesRatingsViewPrepared || ! $this->hasAvailablesRatingsView()) {
            DB::statement('CREATE OR REPLACE VIEW availables_ratings AS SELECT id, user_id_to, rating FROM rating WHERE available = 1');
            self::$availablesRatingsViewPrepared = true;
        }
    }

    private function hasAvailablesRatingsView(): bool
    {
        return DB::table('information_schema.VIEWS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'availables_ratings')
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function seedRating(User $from, User $to, Trip $trip, array $overrides = []): Rating
    {
        $rating = Rating::factory()->create(array_merge([
            'trip_id' => $trip->id,
            'user_id_from' => $from->id,
            'user_id_to' => $to->id,
            'user_to_type' => 0,
            'user_to_state' => 0,
            'rating' => Rating::STATE_POSITIVO,
            'comment' => 'ok',
            'reply_comment' => '',
            'reply_comment_created_at' => null,
            'voted' => true,
            'voted_hash' => 'h-'.uniqid('', true),
            'rate_at' => null,
        ], $overrides));

        $available = array_key_exists('available', $overrides)
            ? $overrides['available']
            : true;
        $rating->forceFill(['available' => $available])->saveQuietly();

        return $rating->fresh();
    }

    public function test_get_rating_returns_row_for_from_to_trip(): void
    {
        $driver = User::factory()->create();
        $passenger = User::factory()->create();
        $trip = Trip::factory()->create(['user_id' => $driver->id]);
        $expected = $this->seedRating($passenger, $driver, $trip);
        // Noise rows to keep where('user_id_to') and where('trip_id') mandatory.
        $this->seedRating($passenger, User::factory()->create(), $trip, ['voted_hash' => 'noise-to']);
        $this->seedRating($passenger, $driver, Trip::factory()->create(['user_id' => $driver->id]), ['voted_hash' => 'noise-trip']);

        $repo = new RatingRepository;
        $found = $repo->getRating($passenger->id, $driver->id, $trip->id);

        $this->assertNotNull($found);
        $this->assertTrue($found->is($expected));
        $this->assertSame($passenger->id, (int) $found->user_id_from);
        $this->assertSame($driver->id, (int) $found->user_id_to);
        $this->assertSame($trip->id, (int) $found->trip_id);
    }

    public function test_get_rating_returns_null_when_no_row_matches_triple(): void
    {
        // Mutation intent: preserve chained where from/to/trip (~13–17).
        $driver = User::factory()->create();
        $passenger = User::factory()->create();
        $trip = Trip::factory()->create(['user_id' => $driver->id]);
        $this->seedRating($passenger, User::factory()->create(), $trip, ['voted_hash' => 'noise-other-to']);
        $this->seedRating(User::factory()->create(), $driver, $trip, ['voted_hash' => 'noise-other-from']);

        $this->assertNull((new RatingRepository)->getRating($passenger->id, $driver->id, $trip->id));
    }

    public function test_create_persists_pending_rating_shape(): void
    {
        $driver = User::factory()->create();
        $passenger = User::factory()->create();
        $trip = Trip::factory()->create(['user_id' => $driver->id]);
        $repo = new RatingRepository;

        $row = $repo->create($passenger->id, $driver->id, $trip->id, 1, 2, 'hash-abc');

        $row = $row->fresh();
        $this->assertSame($passenger->id, (int) $row->user_id_from);
        $this->assertSame($driver->id, (int) $row->user_id_to);
        $this->assertSame($trip->id, (int) $row->trip_id);
        $this->assertNull($row->rating);
        $this->assertFalse((bool) $row->voted);
        $this->assertSame('hash-abc', $row->voted_hash);
        $this->assertSame(1, (int) $row->user_to_type);
        $this->assertSame(2, (int) $row->user_to_state);
        $this->assertSame('', $row->comment);
        $this->assertSame('', $row->reply_comment);
        $this->assertNull($row->reply_comment_created_at);
        $this->assertNull($row->rate_at);
    }

    public function test_create_persists_exact_pending_defaults_in_rating_table(): void
    {
        // Mutation intent: `create()` `$newRating` RemoveArrayItem (~86–94) — omitting keys must not silently match DB defaults where values must stay explicit (hash, types, empty strings).
        $driver = User::factory()->create();
        $passenger = User::factory()->create();
        $trip = Trip::factory()->create(['user_id' => $driver->id]);
        $hash = 'payload-'.substr(uniqid('', true), 0, 10);

        $row = (new RatingRepository)->create($passenger->id, $driver->id, $trip->id, 8, 9, $hash);

        $db = DB::table('rating')->where('id', $row->id)->first();
        $this->assertNotNull($db);
        $this->assertSame($trip->id, (int) $db->trip_id);
        $this->assertSame($passenger->id, (int) $db->user_id_from);
        $this->assertSame($driver->id, (int) $db->user_id_to);
        $this->assertNull($db->rating);
        $this->assertSame('', $db->comment);
        $this->assertSame('', $db->reply_comment);
        $this->assertFalse((bool) $db->voted);
        $this->assertNull($db->reply_comment_created_at);
        $this->assertSame($hash, $db->voted_hash);
        $this->assertSame(8, (int) $db->user_to_type);
        $this->assertSame(9, (int) $db->user_to_state);
        $this->assertNull($db->rate_at);
    }

    public function test_update_rating_availability_returns_array_from_call_statement(): void
    {
        // Mutation intent: `Line 112: AlwaysReturnNull` — must return `DB::select(...)` result (typically `[]` for this CALL), not `null`.
        $driver = User::factory()->create();
        $passenger = User::factory()->create();
        $trip = Trip::factory()->create(['user_id' => $driver->id]);
        $rating = $this->seedRating($passenger, $driver, $trip, ['voted_hash' => 'proc-'.uniqid('', true)]);

        $result = (new RatingRepository)->update_rating_availability($rating);

        $this->assertIsArray($result);
    }

    public function test_get_ratings_count_returns_zero_when_user_has_no_available_ratings(): void
    {
        $driver = User::factory()->create();

        $count = (new RatingRepository)->getRatingsCount($driver, ['value' => true]);

        $this->assertNotNull($count);
        $this->assertSame(0, (int) $count);
    }

    public function test_get_ratings_count_matches_available_rows_by_rating_sign(): void
    {
        // Mutation intent: bindings `user_id` / `rating`, guard `if (count($results) && isset($results[0]->count))`, early `return $results[0]->count`, final `return 0`.
        $driver = User::factory()->create();
        $passenger = User::factory()->create();
        $trip = Trip::factory()->create(['user_id' => $driver->id]);

        $this->seedRating($passenger, $driver, $trip, [
            'rating' => Rating::STATE_POSITIVO,
            'available' => true,
            'voted_hash' => 'cnt-pos-a-'.uniqid('', true),
        ]);
        $this->seedRating($passenger, $driver, $trip, [
            'rating' => Rating::STATE_POSITIVO,
            'available' => true,
            'voted_hash' => 'cnt-pos-b-'.uniqid('', true),
        ]);
        $this->seedRating($passenger, $driver, $trip, [
            'rating' => Rating::STATE_NEGATIVO,
            'available' => true,
            'voted_hash' => 'cnt-neg-'.uniqid('', true),
        ]);
        $this->seedRating($passenger, $driver, $trip, [
            'rating' => Rating::STATE_POSITIVO,
            'available' => false,
            'voted_hash' => 'cnt-hidden-'.uniqid('', true),
        ]);

        $repo = new RatingRepository;

        $positive = $repo->getRatingsCount($driver, ['value' => true]);
        $this->assertNotNull($positive);
        $this->assertSame(2, (int) $positive);

        $negative = $repo->getRatingsCount($driver, ['value' => false]);
        $this->assertNotNull($negative);
        $this->assertSame(1, (int) $negative);
    }

    public function test_find_and_find_by(): void
    {
        $driver = User::factory()->create();
        $passenger = User::factory()->create();
        $trip = Trip::factory()->create(['user_id' => $driver->id]);
        $rating = $this->seedRating($passenger, $driver, $trip, ['voted_hash' => 'unique-find-hash']);

        $repo = new RatingRepository;
        $this->assertTrue($rating->is($repo->find($rating->id)));

        $byHash = $repo->findBy('voted_hash', 'unique-find-hash');
        $this->assertCount(1, $byHash);
        $this->assertTrue($rating->is($byHash->first()));
    }

    public function test_find_by_returns_empty_collection_when_no_match(): void
    {
        // Mutation intent: preserve `RatingModel::where($key, $value)->get()` empty set (~75–78).
        $rows = (new RatingRepository)->findBy('voted_hash', 'missing-hash-'.uniqid('', true));

        $this->assertCount(0, $rows);
    }

    public function test_update_persists_changes(): void
    {
        $driver = User::factory()->create();
        $passenger = User::factory()->create();
        $trip = Trip::factory()->create(['user_id' => $driver->id]);
        $rating = $this->seedRating($passenger, $driver, $trip);

        $rating->comment = 'Updated via repository.';
        $repo = new RatingRepository;
        $this->assertTrue($repo->update($rating));

        $this->assertSame('Updated via repository.', $rating->fresh()->comment);
    }

    public function test_update_returns_false_when_save_fails(): void
    {
        $rating = Mockery::mock(Rating::class);
        $rating->shouldReceive('save')->once()->andReturn(false);

        $this->assertFalse((new RatingRepository)->update($rating));
    }

    public function test_update_invokes_save(): void
    {
        // Mutation intent: preserve `return $rateModel->save()` (~102–104 RemoveMethodCall).
        $rating = Mockery::mock(Rating::class);
        $rating->shouldReceive('save')->once()->andReturn(true);

        $this->assertTrue((new RatingRepository)->update($rating));
    }

    public function test_get_pending_ratings_returns_empty_when_user_has_no_candidates(): void
    {
        Carbon::setTestNow('2026-06-15 12:00:00');
        $user = User::factory()->create();

        $rows = (new RatingRepository)->getPendingRatings($user);

        $this->assertCount(0, $rows);

        Carbon::setTestNow();
    }

    public function test_get_ratings_returns_empty_when_no_available_ratings_for_user(): void
    {
        // Mutation intent: preserve base query + available filter with zero hits (~24–43).
        $driver = User::factory()->create();

        $all = (new RatingRepository)->getRatings($driver, []);

        $this->assertCount(0, $all);
    }

    public function test_get_ratings_paginates_empty_when_no_rows_match(): void
    {
        $driver = User::factory()->create();
        $page = (new RatingRepository)->getRatings($driver, ['page' => 1, 'page_size' => 5]);

        $this->assertInstanceOf(\Illuminate\Pagination\LengthAwarePaginator::class, $page);
        $this->assertCount(0, $page);
        $this->assertSame(0, $page->total());
    }

    public function test_get_pending_ratings_filters_by_user_voted_and_recency(): void
    {
        Carbon::setTestNow('2026-06-15 12:00:00');
        $user = User::factory()->create();
        $other = User::factory()->create();
        $votedOther = User::factory()->create();
        $trip = Trip::factory()->create(['user_id' => $other->id]);
        $repo = new RatingRepository;

        $recent = $repo->create($user->id, $other->id, $trip->id, 0, 0, 'r1-'.uniqid('', true));
        $old = $repo->create($user->id, $other->id, $trip->id, 0, 0, 'r2-'.uniqid('', true));
        $old->forceFill(['created_at' => '2026-05-01 00:00:00'])->saveQuietly();
        // Must be excluded by where('voted', false).
        $voted = $repo->create($user->id, $votedOther->id, $trip->id, 0, 0, 'r3-'.uniqid('', true));
        $voted->forceFill(['voted' => true])->saveQuietly();

        $listed = $repo->getPendingRatings($user);
        $this->assertCount(1, $listed);
        $this->assertTrue($listed->first()->is($recent));
        $this->assertTrue($listed->first()->relationLoaded('from'));
        $this->assertTrue($listed->first()->relationLoaded('to'));
        $this->assertTrue($listed->first()->relationLoaded('trip'));

        Carbon::setTestNow();
    }

    public function test_get_pending_ratings_includes_repeat_user_when_already_rated_them(): void
    {
        Carbon::setTestNow('2026-06-15 12:00:00');
        $user = User::factory()->create();
        $alreadyRated = User::factory()->create();
        $firstTime = User::factory()->create();
        $repo = new RatingRepository;

        $priorTrip = Trip::factory()->create(['user_id' => $alreadyRated->id]);
        $this->seedRating($user, $alreadyRated, $priorTrip);

        $repeatTrip = Trip::factory()->create(['user_id' => $alreadyRated->id]);
        $repeat = $repo->create($user->id, $alreadyRated->id, $repeatTrip->id, 0, 0, 'repeat-'.uniqid('', true));

        $firstTrip = Trip::factory()->create(['user_id' => $firstTime->id]);
        $mandatory = $repo->create($user->id, $firstTime->id, $firstTrip->id, 0, 0, 'first-'.uniqid('', true));

        $listed = $repo->getPendingRatings($user);

        $this->assertCount(2, $listed);
        $this->assertTrue($listed->contains(fn ($row) => $row->is($repeat)));
        $this->assertTrue($listed->contains(fn ($row) => $row->is($mandatory)));

        Carbon::setTestNow();
    }

    public function test_get_ratings_filters_available_and_value_when_page_size_null(): void
    {
        $driver = User::factory()->create();
        $passenger = User::factory()->create();
        $trip = Trip::factory()->create(['user_id' => $driver->id]);

        $this->seedRating($passenger, $driver, $trip, [
            'rating' => Rating::STATE_POSITIVO,
            'available' => true,
        ]);
        $this->seedRating($passenger, $driver, $trip, [
            'rating' => Rating::STATE_NEGATIVO,
            'voted_hash' => 'neg-'.uniqid('', true),
            'available' => true,
        ]);
        $this->seedRating($passenger, $driver, $trip, [
            'rating' => Rating::STATE_POSITIVO,
            'voted_hash' => 'hidden-'.uniqid('', true),
            'available' => false,
        ]);

        $repo = new RatingRepository;
        $positive = $repo->getRatings($driver, ['value' => 'true']);
        $this->assertCount(1, $positive);
        $this->assertSame(Rating::STATE_POSITIVO, (int) $positive->first()->rating);

        $allAvailable = $repo->getRatings($driver, []);
        $this->assertCount(2, $allAvailable);
    }

    public function test_get_ratings_orders_by_rate_at_desc(): void
    {
        // Clients display `rate_at`, which can be up to RATING_INTERVAL days after `created_at`.
        $driver = User::factory()->create();
        $passenger = User::factory()->create();
        $trip = Trip::factory()->create(['user_id' => $driver->id]);
        $ratedLate = $this->seedRating($passenger, $driver, $trip, [
            'voted_hash' => 'rate-at-late',
            'rate_at' => Carbon::parse('2025-01-12 10:00:00'),
        ]);
        $ratedLate->forceFill(['created_at' => Carbon::parse('2025-01-01 10:00:00')])->saveQuietly();
        $ratedEarly = $this->seedRating($passenger, $driver, $trip, [
            'voted_hash' => 'rate-at-early',
            'rate_at' => Carbon::parse('2025-01-06 10:00:00'),
        ]);
        $ratedEarly->forceFill(['created_at' => Carbon::parse('2025-01-05 10:00:00')])->saveQuietly();
        $withoutRateAt = $this->seedRating($passenger, $driver, $trip, ['voted_hash' => 'rate-at-null']);
        $withoutRateAt->forceFill(['created_at' => Carbon::parse('2025-01-08 10:00:00')])->saveQuietly();

        $rows = (new RatingRepository)->getRatings($driver, []);

        $this->assertSame(
            [$ratedLate->id, $withoutRateAt->id, $ratedEarly->id],
            $rows->pluck('id')->all()
        );
    }

    public function test_get_ratings_falls_back_to_created_at_desc_without_rate_at(): void
    {
        // Mutation intent: preserve the created_at fallback when rate_at is null.
        $driver = User::factory()->create();
        $passenger = User::factory()->create();
        $trip = Trip::factory()->create(['user_id' => $driver->id]);
        $older = $this->seedRating($passenger, $driver, $trip, ['voted_hash' => 'ord-old']);
        $newer = $this->seedRating($passenger, $driver, $trip, ['voted_hash' => 'ord-new']);
        $older->forceFill(['created_at' => Carbon::parse('2025-01-01 10:00:00')])->saveQuietly();
        $newer->forceFill(['created_at' => Carbon::parse('2025-01-02 10:00:00')])->saveQuietly();

        $rows = (new RatingRepository)->getRatings($driver, []);

        $this->assertGreaterThanOrEqual(2, $rows->count());
        $this->assertSame($newer->id, $rows->first()->id);
    }

    public function test_get_ratings_paginates_when_page_size_provided(): void
    {
        // Mutation intent: preserve make_pagination branch (~40–43) when page_size non-null (distinct from plain Collection).
        $driver = User::factory()->create();
        $passenger = User::factory()->create();
        $trip = Trip::factory()->create(['user_id' => $driver->id]);
        $repo = new RatingRepository;

        $rNewest = $this->seedRating($passenger, $driver, $trip, ['voted_hash' => 'pag-a-'.uniqid('', true)]);
        $rNewest->forceFill(['created_at' => Carbon::parse('2025-03-04 10:00:00')])->saveQuietly();
        $rB = $this->seedRating($passenger, $driver, $trip, ['voted_hash' => 'pag-b-'.uniqid('', true)]);
        $rB->forceFill(['created_at' => Carbon::parse('2025-03-03 10:00:00')])->saveQuietly();
        $rC = $this->seedRating($passenger, $driver, $trip, ['voted_hash' => 'pag-c-'.uniqid('', true)]);
        $rC->forceFill(['created_at' => Carbon::parse('2025-03-02 10:00:00')])->saveQuietly();
        $rOldest = $this->seedRating($passenger, $driver, $trip, ['voted_hash' => 'pag-d-'.uniqid('', true)]);
        $rOldest->forceFill(['created_at' => Carbon::parse('2025-03-01 10:00:00')])->saveQuietly();

        $page1 = $repo->getRatings($driver, ['page' => 1, 'page_size' => 2]);
        $this->assertInstanceOf(\Illuminate\Pagination\LengthAwarePaginator::class, $page1);
        $this->assertCount(2, $page1);
        $this->assertSame(4, $page1->total());
        $this->assertSame($rNewest->id, $page1->first()->id);

        $page2 = $repo->getRatings($driver, ['page' => 2, 'page_size' => 2]);
        $this->assertCount(2, $page2);
        $this->assertSame([$rC->id, $rOldest->id], $page2->pluck('id')->all());
    }

    public function test_find_returns_null_when_rating_id_missing(): void
    {
        // Mutation intent: preserve `RatingModel::find($id)` absent-row behavior (~71–73).
        $missingId = (Rating::query()->max('id') ?? 0) + 999999;

        $this->assertNull((new RatingRepository)->find($missingId));
    }

    public function test_get_rating_matches_trip_id_when_pair_rates_multiple_trips(): void
    {
        // Mutation intent: chained `where('trip_id', …)` (~17 RemoveMethodCall); without it `first()` becomes ambiguous across trips for the same from/to pair.
        $driver = User::factory()->create();
        $passenger = User::factory()->create();
        $tripA = Trip::factory()->create(['user_id' => $driver->id]);
        $tripB = Trip::factory()->create(['user_id' => $driver->id]);
        $ratingA = $this->seedRating($passenger, $driver, $tripA, ['voted_hash' => 'mtp-a-'.uniqid('', true)]);
        $ratingB = $this->seedRating($passenger, $driver, $tripB, ['voted_hash' => 'mtp-b-'.uniqid('', true)]);

        $repo = new RatingRepository;

        $this->assertTrue($ratingA->is($repo->getRating($passenger->id, $driver->id, $tripA->id)));
        $this->assertTrue($ratingB->is($repo->getRating($passenger->id, $driver->id, $tripB->id)));
    }

    public function test_get_received_ratings_for_user_filters_by_user_id_to(): void
    {
        $profile = User::factory()->create();
        $rater = User::factory()->create();
        $other = User::factory()->create();
        $trip = Trip::factory()->create(['user_id' => $rater->id]);
        $received = $this->seedRating($rater, $profile, $trip);
        $this->seedRating($profile, $other, $trip);

        $rows = (new RatingRepository)->getReceivedRatingsForUser($profile->id);

        $this->assertCount(1, $rows);
        $this->assertTrue($received->is($rows->first()));
    }

    public function test_get_given_ratings_by_user_filters_by_user_id_from(): void
    {
        $profile = User::factory()->create();
        $rated = User::factory()->create();
        $other = User::factory()->create();
        $trip = Trip::factory()->create(['user_id' => $profile->id]);
        $given = $this->seedRating($profile, $rated, $trip);
        $this->seedRating($other, $profile, $trip);

        $rows = (new RatingRepository)->getGivenRatingsByUser($profile->id);

        $this->assertCount(1, $rows);
        $this->assertTrue($given->is($rows->first()));
    }
}
