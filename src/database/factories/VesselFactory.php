<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Vessel;
use Illuminate\Database\Eloquent\Factories\Factory;

class VesselFactory extends Factory
{
    protected $model = Vessel::class;

    public function definition(): array
    {
        return [
            'mmsi'             => $this->faker->unique()->numerify('#########'),
            'imo'              => $this->faker->numerify('#######'),
            'name'             => strtoupper($this->faker->words(2, true)),
            'callsign'         => strtoupper($this->faker->lexify('??????')),
            'vessel_type'      => $this->faker->randomElement([70, 71, 72, 80, 81, 82, 30, 31, 32]),
            'vessel_type_name' => $this->faker->randomElement(['Cargo', 'Tanker', 'Container', 'Passenger']),
            'length'           => $this->faker->randomFloat(2, 50, 400),
            'width'            => $this->faker->randomFloat(2, 10, 60),
            'draught'          => $this->faker->randomFloat(2, 5, 20),
            'destination'      => strtoupper($this->faker->city()),
            'eta'              => $this->faker->dateTimeBetween('now', '+14 days'),
            'last_position'    => [
                'latitude'  => $this->faker->latitude(-24.5, -23.5),
                'longitude' => $this->faker->longitude(-46.5, -45.5),
                'speed'     => $this->faker->randomFloat(1, 0, 25),
                'course'    => $this->faker->randomFloat(1, 0, 359.9),
            ],
            'message_count' => $this->faker->numberBetween(1, 1000),
            'first_seen_at' => $this->faker->dateTimeBetween('-30 days', '-1 day'),
            'last_seen_at'  => $this->faker->dateTimeBetween('-1 hour', 'now'),
        ];
    }

    public function containerShip(): static
    {
        return $this->state(fn (array $attributes) => [
            'vessel_type' => 71,
            'length'      => $this->faker->numberBetween(200, 400),
        ]);
    }

    public function tanker(): static
    {
        return $this->state(fn (array $attributes) => [
            'vessel_type' => 80,
            'length'      => $this->faker->numberBetween(150, 350),
        ]);
    }
}
