<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cria tabela system_config para configurações runtime do sistema.
 */
return new class extends Migration
{
    protected $connection = 'ais';

    public function up(): void
    {
        Schema::create('system_config', function (Blueprint $table) {
            $table->id();
            $table->string('key', 100)->unique();
            $table->jsonb('value');
            $table->text('description')->nullable();
            $table->timestampTz('updated_at')->useCurrent();
        });

        DB::table('system_config')->insert([
            ['key' => 'analysis_interval_minutes', 'value' => '3', 'description' => 'Minutes between LLM analyses'],
            ['key' => 'analysis_batch_size', 'value' => '100', 'description' => 'Messages to trigger batch analysis'],
            ['key' => 'dedup_bloom_capacity', 'value' => '5000000', 'description' => 'Bloom filter capacity'],
            ['key' => 'dedup_bloom_error_rate', 'value' => '0.0001', 'description' => 'Bloom filter error rate'],
            ['key' => 'dedup_recent_ttl_seconds', 'value' => '300', 'description' => 'Redis SET NX TTL'],
            ['key' => 'parser_worker_count', 'value' => '2', 'description' => 'Python parser processes'],
            ['key' => 'buffer_max_size', 'value' => '50', 'description' => 'Message buffer max size'],
            ['key' => 'buffer_max_age_seconds', 'value' => '2', 'description' => 'Message buffer max age'],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('system_config');
    }
};
