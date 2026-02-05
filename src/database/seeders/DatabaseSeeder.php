<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Antenna;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        Antenna::firstOrCreate(
            ['name' => 'Antena Teste Local'],
            [
                'host'      => '127.0.0.1',
                'port'      => 5000,
                'protocol'  => Antenna::PROTOCOL_TCP,
                'status'    => Antenna::STATUS_OFFLINE,
                'is_active' => true,
                'config'    => [
                    'reconnect_delay' => 5,
                    'timeout'         => 30,
                    'buffer_size'     => 4096,
                ],
            ],
        );

        Antenna::firstOrCreate(
            ['name' => 'Porto de Santos - Principal'],
            [
                'host'      => 'ais.portosantos.example.com',
                'port'      => 10110,
                'protocol'  => Antenna::PROTOCOL_TCP,
                'status'    => Antenna::STATUS_OFFLINE,
                'is_active' => false,
                'config'    => [
                    'reconnect_delay' => 10,
                    'timeout'         => 60,
                    'buffer_size'     => 8192,
                ],
            ],
        );
    }
}
