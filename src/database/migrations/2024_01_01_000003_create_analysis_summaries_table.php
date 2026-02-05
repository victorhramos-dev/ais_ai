<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cria tabela analysis_summaries para resultados de análise LLM.
 */
return new class extends Migration
{
    protected $connection = 'ais';

    public function up(): void
    {
        Schema::create('analysis_summaries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('trigger_type', 20);
            $table->integer('interval_minutes');
            $table->integer('message_count');
            $table->timestampTz('period_start');
            $table->timestampTz('period_end');
            $table->text('prompt_sent');
            $table->text('raw_response');
            $table->jsonb('parsed_response')->nullable();
            $table->jsonb('events')->default('[]');
            $table->string('risk_level', 10)->nullable()->index();
            $table->text('executive_summary')->nullable();
            $table->integer('processing_time_ms')->nullable();
            $table->string('model_used', 50)->nullable();
            $table->timestampTz('generated_at')->useCurrent()->index();
            $table->timestampTz('created_at')->useCurrent();
        });

        DB::statement('CREATE INDEX idx_analysis_events ON analysis_summaries USING GIN(events)');
    }

    public function down(): void
    {
        Schema::dropIfExists('analysis_summaries');
    }
};
