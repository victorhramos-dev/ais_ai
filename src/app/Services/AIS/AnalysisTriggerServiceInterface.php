<?php

declare(strict_types=1);

namespace App\Services\AIS;

/**
 * Interface para servico de gatilho de analise AIS.
 *
 * Define contrato para monitoramento de mensagens e
 * disparo de analises baseadas em batch ou intervalo.
 */
interface AnalysisTriggerServiceInterface
{
    /**
     * Chamado a cada mensagem processada para verificar triggers.
     */
    public function onMessage(): void;

    /**
     * Força trigger de análise imediato.
     */
    public function forceTrigger(): void;

    /**
     * Retorna estatísticas do trigger.
     *
     * @return array{message_count: int, last_analysis_at: int|null, interval_minutes: int, batch_size: int}
     */
    public function getStats(): array;
}
