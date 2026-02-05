<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\AISMessage;
use App\Models\Antenna;
use Illuminate\Database\Eloquent\Factories\Factory;

class AISMessageFactory extends Factory
{
    protected $model = AISMessage::class;

    public function definition(): array
    {
        $mmsi = $this->faker->numerify('#########');
        $messageType = $this->faker->randomElement([1, 2, 3, 5, 18, 19, 24]);
        $rawMessage = sprintf('!AIVDM,1,1,,A,%s,0*00', $this->faker->regexify('[A-Za-z0-9]{28}'));

        return [
            'raw_message'       => $rawMessage,
            'message_hash'      => substr(hash('sha256', $rawMessage . microtime()), 0, 32),
            'mmsi'              => $mmsi,
            'message_type'      => $messageType,
            'latitude'          => $this->faker->latitude(-24.5, -23.5),
            'longitude'         => $this->faker->longitude(-46.5, -45.5),
            'speed'             => $this->faker->randomFloat(1, 0, 25),
            'course'            => $this->faker->randomFloat(1, 0, 359.9),
            'heading'           => $this->faker->numberBetween(0, 359),
            'navigation_status' => $this->faker->randomElement([0, 1, 5, 7, 8, 15]),
            'timestamp_ais'     => $this->faker->dateTimeBetween('-1 hour', 'now'),
            'parsed_data'       => $this->generateParsedData($messageType, $mmsi),
            'antenna_id'        => Antenna::factory(),
            'received_at'       => $this->faker->dateTimeBetween('-1 hour', 'now'),
        ];
    }

    public function positionReport(): static
    {
        return $this->state(fn (array $attributes) => [
            'message_type' => $this->faker->randomElement([1, 2, 3]),
        ]);
    }

    public function staticData(): static
    {
        return $this->state(fn (array $attributes) => [
            'message_type' => 5,
        ]);
    }

    private function generateParsedData(int $type, string $mmsi): array
    {
        $base = [
            'mmsi'         => $mmsi,
            'message_type' => $type,
        ];

        if (in_array($type, [1, 2, 3, 18, 19])) {
            return array_merge($base, [
                'latitude'  => $this->faker->latitude(-24.5, -23.5),
                'longitude' => $this->faker->longitude(-46.5, -45.5),
                'speed'     => $this->faker->randomFloat(1, 0, 25),
                'course'    => $this->faker->randomFloat(1, 0, 359.9),
                'heading'   => $this->faker->numberBetween(0, 359),
                'status'    => $this->faker->randomElement([0, 1, 5, 7, 8, 15]),
            ]);
        }

        if ($type === 5) {
            return array_merge($base, [
                'name'        => strtoupper($this->faker->words(2, true)),
                'imo'         => $this->faker->numerify('#######'),
                'callsign'    => strtoupper($this->faker->lexify('??????')),
                'vessel_type' => $this->faker->randomElement([70, 71, 72, 80, 81, 82]),
                'destination' => strtoupper($this->faker->city()),
                'eta'         => $this->faker->dateTimeBetween('now', '+7 days')->format('Y-m-d H:i:s'),
            ]);
        }

        return $base;
    }
}
