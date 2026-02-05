<?php

declare(strict_types=1);

namespace App\Events\AIS;

use App\Models\AnalysisSummary;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;

/**
 * Evento emitido quando uma análise de tráfego marítimo é concluída.
 *
 * Inclui informações resumidas para transmissão via WebSocket
 * aos clientes conectados.
 */
class AnalysisCompleted implements ShouldBroadcast
{
    use InteractsWithSockets;

    public string $id;

    public string $resumoExecutivo;

    public string $nivelRisco;

    public int $eventosCount;

    public string $generatedAt;

    public int $messageCount;

    public int $processingTimeMs;

    public function __construct(AnalysisSummary $summary)
    {
        $this->id = $summary->id;
        $this->resumoExecutivo = $summary->executive_summary ?? '';
        $this->nivelRisco = $summary->risk_level ?? 'BAIXO';
        $this->eventosCount = count($summary->events ?? []);
        $this->generatedAt = $summary->generated_at->toIso8601String();
        $this->messageCount = $summary->message_count ?? 0;
        $this->processingTimeMs = $summary->processing_time_ms ?? 0;
    }

    /**
     * Canais de broadcast para o evento.
     */
    public function broadcastOn(): array
    {
        return [
            new Channel('ais-analysis'),
        ];
    }

    /**
     * Dados a serem transmitidos com o evento.
     */
    public function broadcastWith(): array
    {
        return [
            'id'                 => $this->id,
            'resumo_executivo'   => $this->resumoExecutivo,
            'nivel_risco'        => $this->nivelRisco,
            'eventos_count'      => $this->eventosCount,
            'generated_at'       => $this->generatedAt,
            'message_count'      => $this->messageCount,
            'processing_time_ms' => $this->processingTimeMs,
        ];
    }

    /**
     * Identificador único do broadcast.
     */
    public function broadcastAs(): string
    {
        return 'analysis.completed';
    }
}
