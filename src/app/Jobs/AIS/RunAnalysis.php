<?php

declare(strict_types=1);

namespace App\Jobs\AIS;

use App\Services\AIS\AnalysisServiceInterface;
use DateTimeInterface;
use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Job para execução de análise de tráfego marítimo AIS.
 *
 * Processa o pipeline completo de análise: coleta mensagens,
 * orquestra o AnalysisService e persiste resultados.
 */
class RunAnalysis implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public const QUEUE_NAME = 'ais-analysis';

    public const TIMEOUT = 180;

    public const MAX_EXCEPTIONS = 3;

    public function __construct(
        public string $triggerType,
        public ?DateTimeInterface $startTime = null,
        public ?DateTimeInterface $endTime = null,
    ) {}

    /**
     * Determina o nome da fila para este job.
     */
    public function uniqueId(): string
    {
        return self::QUEUE_NAME . ':' . $this->triggerType . ':' . time();
    }

    /**
     * Tempo máximo de execução do job.
     */
    public function timeout(): int
    {
        return self::TIMEOUT;
    }

    /**
     * Número máximo de exceções antes de falhar o job.
     */
    public function maxExceptions(): int
    {
        return self::MAX_EXCEPTIONS;
    }

    /**
     * Nome da fila onde o job será executado.
     */
    public function queue(): string
    {
        return config('ais.analysis.queue', self::QUEUE_NAME);
    }

    /**
     * Executa o job de análise.
     */
    public function handle(AnalysisServiceInterface $analysisService): void
    {
        Log::info('AIS Analysis: Job iniciado', [
            'trigger_type' => $this->triggerType,
            'start_time'   => $this->startTime?->format('Y-m-d H:i:s'),
            'end_time'     => $this->endTime?->format('Y-m-d H:i:s'),
        ]);

        try {
            $summary = $analysisService->executarAnalise(
                $this->triggerType,
                $this->startTime,
                $this->endTime,
            );

            Log::info('AIS Analysis: Job concluído com sucesso', [
                'summary_id'    => $summary->id,
                'risk_level'    => $summary->risk_level,
                'message_count' => $summary->message_count,
                'events_count'  => count($summary->events ?? []),
            ]);
        } catch (Exception $e) {
            Log::error('AIS Analysis: Job falhou', [
                'trigger_type' => $this->triggerType,
                'error'        => $e->getMessage(),
                'trace'        => $e->getTraceAsString(),
            ]);

            throw $e;
        }
    }

    /**
     * Manipula falha do job.
     */
    public function failed(Throwable $exception): void
    {
        Log::critical('AIS Analysis: Job falhou definitivamente', [
            'trigger_type' => $this->triggerType,
            'error'        => $exception->getMessage(),
            'attempts'     => $this->attempts(),
            'max_attempts' => $this->maxExceptions(),
        ]);
    }
}
