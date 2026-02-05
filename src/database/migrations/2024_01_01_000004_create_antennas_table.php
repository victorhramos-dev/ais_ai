<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cria tabela antennas para configuração de receptores AIS.
 */
return new class extends Migration
{
    protected $connection = 'ais';

    public function up(): void
    {
        Schema::create('antennas', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 100);
            $table->string('host', 255);
            $table->integer('port');
            $table->string('protocol', 10)->default('TCP');
            $table->string('status', 20)->default('offline')->index();
            $table->timestampTz('last_message_at')->nullable();
            $table->timestampTz('last_heartbeat_at')->nullable();
            $table->integer('messages_today')->default(0);
            $table->text('error_message')->nullable();
            $table->jsonb('config')->default('{}');
            $table->boolean('is_active')->default(true)->index();
            $table->timestampsTz();

            $table->unique(['host', 'port', 'protocol'], 'uq_antenna_endpoint');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('antennas');
    }
};
