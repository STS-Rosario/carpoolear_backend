<?php

namespace Database\Factories;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\Factory;
use STS\Models\User;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\STS\Models\Trip>
 */
class TripFactory extends Factory
{
    protected $model = \STS\Models\Trip::class;

    public function configure(): static
    {
        return $this->afterMaking(function (\STS\Models\Trip $trip) {
            if ($trip->max_total_seats === null && $trip->total_seats !== null) {
                $trip->max_total_seats = (int) $trip->total_seats;
            }
        });
    }

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'is_passenger' => 0,
            'from_town' => fake()->streetAddress(),
            'to_town' => fake()->streetAddress(),
            'trip_date' => Carbon::now()->addHour(),
            'total_seats' => 5,
            'max_total_seats' => 5,
            'friendship_type_id' => 2,
            'estimated_time' => '05:00',
            'distance' => 365,
            'selected_route_index' => 0,
            'co2' => 50,
            'description' => 'hola mundo',
            'mail_send' => false,
            'rear_max_two_passengers' => false,
            'user_id' => User::factory(),
        ];
    }
}
