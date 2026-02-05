<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cria tabela ais_messages particionada por mês (received_at).
 */
return new class extends Migration
{
    protected $connection = 'ais';

    public function up(): void
    {
        DB::statement("
            CREATE TABLE ais_messages (
                id BIGSERIAL,
                message_hash CHAR(32) NOT NULL,
                raw_message TEXT NOT NULL,
                mmsi CHAR(9) NOT NULL,
                message_type SMALLINT NOT NULL,
                latitude DECIMAL(9,6),
                longitude DECIMAL(9,6),
                speed DECIMAL(5,1),
                course DECIMAL(5,1),
                heading SMALLINT,
                navigation_status SMALLINT,
                timestamp_ais TIMESTAMPTZ,
                parsed_data JSONB NOT NULL DEFAULT '{}',
                antenna_id UUID,
                received_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                created_at TIMESTAMPTZ DEFAULT NOW(),
                PRIMARY KEY (id, received_at),
                CONSTRAINT ais_messages_message_hash_unique UNIQUE (message_hash, received_at)
            ) PARTITION BY RANGE (received_at)
        ");

        $currentMonth = now()->format('Y_m');
        $nextMonth = now()->addMonth()->format('Y_m');
        $currentStart = now()->startOfMonth()->toDateString();
        $nextStart = now()->addMonth()->startOfMonth()->toDateString();
        $afterNext = now()->addMonths(2)->startOfMonth()->toDateString();

        DB::statement("
            CREATE TABLE ais_messages_{$currentMonth}
            PARTITION OF ais_messages
            FOR VALUES FROM ('{$currentStart}') TO ('{$nextStart}')
        ");

        DB::statement("
            CREATE TABLE ais_messages_{$nextMonth}
            PARTITION OF ais_messages
            FOR VALUES FROM ('{$nextStart}') TO ('{$afterNext}')
        ");

        DB::statement('CREATE INDEX idx_ais_messages_mmsi ON ais_messages(mmsi)');
        DB::statement('CREATE INDEX idx_ais_messages_type ON ais_messages(message_type)');
        DB::statement('CREATE INDEX idx_ais_messages_received ON ais_messages(received_at DESC)');
        DB::statement('CREATE INDEX idx_ais_messages_antenna ON ais_messages(antenna_id)');
        DB::statement('CREATE INDEX idx_ais_messages_position ON ais_messages(latitude, longitude) WHERE latitude IS NOT NULL');
        DB::statement('CREATE INDEX idx_ais_messages_parsed_data ON ais_messages USING GIN(parsed_data)');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS ais_messages CASCADE');
    }
};
