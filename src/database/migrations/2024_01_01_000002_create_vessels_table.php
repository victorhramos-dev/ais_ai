<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cria tabela vessels para cache de dados estáticos de navios.
 */
return new class extends Migration
{
    protected $connection = 'ais';

    public function up(): void
    {
        Schema::create('vessels', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->char('mmsi', 9)->unique();
            $table->string('imo', 10)->nullable();
            $table->string('name', 100)->nullable()->index();
            $table->string('callsign', 10)->nullable();
            $table->smallInteger('vessel_type')->nullable()->index();
            $table->string('vessel_type_name', 50)->nullable();
            $table->decimal('length', 6, 2)->nullable();
            $table->decimal('width', 5, 2)->nullable();
            $table->decimal('draught', 4, 2)->nullable();
            $table->string('destination', 100)->nullable();
            $table->timestampTz('eta')->nullable();
            $table->jsonb('last_position')->nullable();
            $table->integer('message_count')->default(0);
            $table->timestampTz('first_seen_at')->useCurrent();
            $table->timestampTz('last_seen_at')->useCurrent()->index();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vessels');
    }
};
