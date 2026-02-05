<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AisMessagesTableTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--database' => 'ais']);
    }

    /** @test */
    public function ais_messages_table_exists(): void
    {
        $this->assertTrue(
            Schema::connection('ais')->hasTable('ais_messages'),
        );
    }

    /** @test */
    public function ais_messages_has_required_columns(): void
    {
        $columns = [
            'id',
            'message_hash',
            'raw_message',
            'mmsi',
            'message_type',
            'latitude',
            'longitude',
            'speed',
            'course',
            'heading',
            'navigation_status',
            'timestamp_ais',
            'parsed_data',
            'antenna_id',
            'received_at',
            'created_at',
        ];

        foreach ($columns as $column) {
            $this->assertTrue(
                Schema::connection('ais')->hasColumn('ais_messages', $column),
                "Column {$column} should exist in ais_messages table",
            );
        }
    }

    /** @test */
    public function ais_messages_has_unique_constraint_on_message_hash(): void
    {
        $indexes = DB::connection('ais')
            ->select("SELECT indexname FROM pg_indexes WHERE tablename = 'ais_messages' AND indexdef LIKE '%UNIQUE%'");

        $indexNames = array_map(fn ($i) => $i->indexname, $indexes);

        $this->assertTrue(
            in_array('ais_messages_message_hash_unique', $indexNames) ||
            count(array_filter($indexNames, fn ($n) => str_contains($n, 'message_hash'))) > 0,
            'message_hash should have unique constraint',
        );
    }

    /** @test */
    public function ais_messages_has_index_on_mmsi(): void
    {
        $indexes = DB::connection('ais')
            ->select("SELECT indexname FROM pg_indexes WHERE tablename = 'ais_messages'");

        $indexNames = array_map(fn ($i) => $i->indexname, $indexes);

        $this->assertTrue(
            count(array_filter($indexNames, fn ($n) => str_contains($n, 'mmsi'))) > 0,
            'mmsi should be indexed',
        );
    }

    /** @test */
    public function ais_messages_has_index_on_received_at(): void
    {
        $indexes = DB::connection('ais')
            ->select("SELECT indexname FROM pg_indexes WHERE tablename = 'ais_messages'");

        $indexNames = array_map(fn ($i) => $i->indexname, $indexes);

        // O índice para received_at é nomeado 'idx_ais_messages_received'
        $this->assertTrue(
            count(array_filter($indexNames, fn ($n) => str_contains($n, 'received'))) > 0,
            'received_at should be indexed (index name: idx_ais_messages_received)',
        );
    }

    /** @test */
    public function parsed_data_column_is_jsonb_type(): void
    {
        $column = DB::connection('ais')
            ->select("SELECT data_type FROM information_schema.columns WHERE table_name = 'ais_messages' AND column_name = 'parsed_data'");

        $this->assertEquals('jsonb', $column[0]->data_type ?? null);
    }
}
