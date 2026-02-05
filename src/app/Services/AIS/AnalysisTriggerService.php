<?php

declare(strict_types=1);

namespace App\Services\AIS;

use App\Jobs\AIS\RunAnalysis;
use Illuminate\Support\Facades\Redis;

/**
 * Servico de gatilho para analise de trafego maritime AIS.
 *
 * Monitora mensagens recebidas e dispara analises baseadas em:
 * - Limite de mensagens (batch_size)
 * - Intervalo de tempo configurado
 */
class AnalysisTriggerService implements AnalysisTriggerServiceInterface
{
    private const COUNTER_KEY = 'ais:analysis:message_counter';

    private const LAST_ANALYSIS_KEY = 'ais:analysis:last_run';

    private const DEFAULT_INTERVAL_SECONDS = 180;

    private const DEFAULT_BATCH_SIZE = 100;

    private int $intervalSeconds;

    private int $batchSize;

    /**
     * Construtor do servico de gatilho.
     *
     * Inicializa parametros de configuracao do arquivo config/ais.php:
     * - ais.analysis.trigger_interval: intervalo entre analises (segundos)
     * - ais.analysis.trigger_batch_size: mensagens por batch para analise
     */
    public function __construct()
    {
        $this->intervalSeconds = (int) config('ais.analysis.trigger_interval', self::DEFAULT_INTERVAL_SECONDS);
        $this->batchSize = (int) config('ais.analysis.trigger_batch_size', self::DEFAULT_BATCH_SIZE);
    }

    /**
     * Verifica se deve dispara analise a cada mensagem recebida.
     *
     * Este metodo e chamado pelo receiver a cada mensagem AIS processada.
     * Verifica dois gatilhos:
     *
     * 1. Gatilho por batch: contador >= batch_size
     * 2. Gatilho por tempo: intervalo desde ultima analise >= trigger_interval
     */
    public function onMessage(): void
    {
        /**
         * BLOCO: Verificacao de gatilhos de analise
         *
         * A cada mensagem recebida, incrementamos o contador.
         * Verificamos dois gatilhos:
         *
         * 1. Gatilho por batch:
         *    Quando o contador atinge batch_size (padrao: 100),
         *    disparamos analise e resetamos o contador.
         *
         * 2. Gatilho por tempo:
         *    Se passaram mais de interval_seconds (padrao: 180s)
         *    desde a ultima analise, disparamos novamente.
         *
         * Redis INCR retorna o novo valor do contador.
         * Usamos isso para verificar se atingimos o limite.
         */
        $count = (int) Redis::incr(self::COUNTER_KEY);

        if ($count >= $this->batchSize) {
            $this->triggerAnalysis('batch');
            Redis::set(self::COUNTER_KEY, 0);

            return;
        }

        $lastRun = Redis::get(self::LAST_ANALYSIS_KEY);
        $lastRunTime = $lastRun ? (int) $lastRun : 0;

        if (time() - $lastRunTime >= $this->intervalSeconds) {
            $this->triggerAnalysis('interval');
        }
    }

    /**
     * Dispara analise manualmente, ignorando verificacoes de limite.
     */
    public function forceTrigger(): void
    {
        $this->triggerAnalysis('manual');
    }

    /**
     * Retorna estatisticas do servico de gatilho.
     *
     * Útil para monitoring e debugging do sistema de analise.
     *
     * @return array{
     *     message_count: int,
     *     last_analysis_at: int|null,
     *     interval_minutes: int,
     *     batch_size: int
     * }
     */
    public function getStats(): array
    {
        $lastRun = Redis::get(self::LAST_ANALYSIS_KEY);
        $count = Redis::get(self::COUNTER_KEY);

        return [
            'message_count'    => $count ? (int) $count : 0,
            'last_analysis_at' => $lastRun ? (int) $lastRun : null,
            'interval_minutes' => (int) ($this->intervalSeconds / 60),
            'batch_size'       => $this->batchSize,
        ];
    }

    private function triggerAnalysis(string $type): void
    {
        Redis::set(self::LAST_ANALYSIS_KEY, time());

        $queue = config('ais.analysis.queue', 'ais-analysis');
        RunAnalysis::dispatch($type)->onQueue($queue);
    }
}
