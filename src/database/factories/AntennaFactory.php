<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Antenna;
use Illuminate\Database\Eloquent\Factories\Factory;

class AntennaFactory extends Factory
{
    protected $model = Antenna::class;

    public function definition(): array
    {
        return [
            'name'      => 'Antenna ' . $this->faker->unique()->numberBetween(1, 100),
            'host'      => $this->faker->ipv4(),
            'port'      => $this->faker->numberBetween(10000, 65535),
            'protocol'  => $this->faker->randomElement([Antenna::PROTOCOL_TCP, Antenna::PROTOCOL_UDP]),
            'status'    => $this->faker->randomElement([Antenna::STATUS_ONLINE, Antenna::STATUS_OFFLINE, Antenna::STATUS_ERROR]),
            'is_active' => $this->faker->boolean(80),
            'config'    => [
                'reconnect_delay' => 5,
                'timeout'         => 30,
                'buffer_size'     => 4096,
            ],
            'messages_today'    => $this->faker->numberBetween(0, 10000),
            'last_message_at'   => $this->faker->dateTimeBetween('-1 hour', 'now'),
            'last_heartbeat_at' => $this->faker->dateTimeBetween('-5 minutes', 'now'),
            'error_message'     => null,
        ];
    }

    public function connected(): static
    {
        return $this->state(fn (array $attributes) => [
            'status'    => Antenna::STATUS_ONLINE,
            'is_active' => true,
        ]);
    }

    public function disconnected(): static
    {
        return $this->state(fn (array $attributes) => [
            'status'    => Antenna::STATUS_OFFLINE,
            'is_active' => false,
        ]);
    }
}
