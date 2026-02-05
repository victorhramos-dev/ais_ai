<?php

declare(strict_types=1);

namespace App\Services\AIS;

use App\Models\AnalysisSummary;
use DateTimeInterface;
use RuntimeException;

/**
 * Interface para serviço de análise de tráfego marítimo AIS.
 *
 * Define contrato para orquestração do processo de análise,
 * desde a coleta de mensagens até a persistência de resultados.
 */
interface AnalysisServiceInterface
{
    /**
     * Executa análise de tráfego marítimo para o período especificado.
     *
     * Coleta mensagens AIS, prepara contexto, constrói prompt,
     * envia para análise LLM e persiste resultados.
     *
     * @param string                 $tipoGatilho Tipo de gatilho: 'interval', 'batch', 'manual'
     * @param DateTimeInterface|null $inicio      Data/hora de início do período
     * @param DateTimeInterface|null $fim         Data/hora de fim do período
     *
     * @throws RuntimeException Se a análise falhar
     *
     * @return AnalysisSummary Resultado da análise persistido
     */
    public function executarAnalise(
        string $tipoGatilho,
        ?DateTimeInterface $inicio = null,
        ?DateTimeInterface $fim = null,
    ): AnalysisSummary;

    /**
     * Retorna estatísticas da última análise executada.
     *
     * @return array{
     *     message_count: int,
     *     vessel_count: int,
     *     processing_time_ms: int,
     *     risk_level: string,
     *     events_count: int
     * }
     */
    public function getLastAnalysisStats(): array;
}
