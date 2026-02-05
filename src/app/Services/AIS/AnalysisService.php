<?php

declare(strict_types=1);

namespace App\Services\AIS;

use App\Events\AIS\AnalysisCompleted;
use App\Models\AISMessage;
use App\Models\AnalysisSummary;
use App\Models\Vessel;
use App\Services\AI\MinimaxServiceInterface;
use App\Services\AI\PromptBuilder;
use Carbon\Carbon;
use DateTime;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Serviço de orquestração para análise de tráfego marítimo AIS.
 *
 * Coordena o fluxo completo de análise: coleta de mensagens,
 * preparação de contexto, construção de prompt,调用 LLM e
 * persistência de resultados no banco de dados.
 */
class AnalysisService implements AnalysisServiceInterface
{
    private const DEFAULT_BATCH_SIZE = 100;

    private const DEFAULT_TIME_WINDOW_MINUTES = 30;

    private MinimaxServiceInterface $minimaxService;

    private PromptBuilder $promptBuilder;

    private array $lastStats = [];

    public function __construct(
        MinimaxServiceInterface $minimaxService,
        PromptBuilder $promptBuilder,
    ) {
        $this->minimaxService = $minimaxService;
        $this->promptBuilder = $promptBuilder;
    }

    /**
     * {@inheritdoc}
     */
    public function executarAnalise(
        string $tipoGatilho,
        ?DateTimeInterface $inicio = null,
        ?DateTimeInterface $fim = null,
    ): AnalysisSummary {
        $startTime = hrtime(true);

        Log::info('AIS Analysis: Iniciando análise', [
            'tipo_gatilho' => $tipoGatilho,
            'inicio'       => $inicio?->format('Y-m-d H:i:s'),
            'fim'          => $fim?->format('Y-m-d H:i:s'),
        ]);

        $inicio = $inicio ?? new DateTime('-30 minutes');
        $fim = $fim ?? new DateTime;

        $messages = $this->collectMessages($inicio, $fim);

        /**
         * BLOCO: Verificação de mensagens disponíveis
         *
         * Se não houver mensagens no período:
         * - Logamos warning para investigação
         * - Criamos summary vazio (não é erro)
         * - Retornamos imediatamente
         *
         * Um summary vazio é útil para métricas
         * (mostra que a análise tentou rodar).
         */
        if (empty($messages)) {
            Log::warning('AIS Analysis: Nenhuma mensagem encontrada para análise', [
                'periodo' => [$inicio->format('Y-m-d H:i:s'), $fim->format('Y-m-d H:i:s')],
            ]);

            return $this->createEmptySummary($tipoGatilho, $inicio, $fim, 0);
        }

        /**
         * BLOCO: Coleta de contexto adicional
         *
         * Para análise LLM precisamos:
         * 1. Lista única de MMSI (evitar duplicatas na query)
         * 2. Dados dos navios (cache de informações estáticas)
         *
         * Os dados dos navios complementam as mensagens
         * com informações como nome, tipo, dimensões, etc.
         */
        $mmsiList = array_unique(array_column($messages, 'mmsi'));
        $vessels = $this->collectVessels($mmsiList);

        $context = [
            'messages'     => $messages,
            'vessels'      => $vessels,
            'period_start' => $inicio->format('Y-m-d H:i:s'),
            'period_end'   => $fim->format('Y-m-d H:i:s'),
        ];

        $prompt = $this->promptBuilder->build($context);

        $response = $this->minimaxService->analisar($prompt);

        $endTime = hrtime(true);
        $processingTimeMs = (int) (($endTime - $startTime) / 1_000_000);

        $summary = $this->persistResult(
            $tipoGatilho,
            $inicio,
            $fim,
            $messages,
            $prompt,
            $response,
            $processingTimeMs,
        );

        $this->lastStats = $this->calculateStats($summary);

        Log::info('AIS Analysis: Análise concluída', [
            'id'                 => $summary->id,
            'message_count'      => count($messages),
            'vessel_count'       => count($vessels),
            'processing_time_ms' => $processingTimeMs,
            'risk_level'         => $summary->risk_level,
        ]);

        \event(new AnalysisCompleted($summary));

        return $summary;
    }

    /**
     * {@inheritdoc}
     */
    public function getLastAnalysisStats(): array
    {
        return $this->lastStats;
    }

    /**
     * Coleta mensagens AIS do período especificado.
     */
    private function collectMessages(DateTimeInterface $inicio, DateTimeInterface $fim): array
    {
        $batchSize = (int) config('ais.analysis.trigger_batch_size', self::DEFAULT_BATCH_SIZE);

        $messages = AISMessage::whereBetween('received_at', [$inicio, $fim])
            ->orderBy('received_at', 'desc')
            ->limit($batchSize)
            ->get()
            ->toArray();

        Log::info('AIS Analysis: Mensagens coletadas', [
            'count'  => count($messages),
            'period' => [$inicio->format('Y-m-d H:i:s'), $fim->format('Y-m-d H:i:s')],
        ]);

        return $messages;
    }

    /**
     * Coleta informações dos navios pelo MMSI.
     */
    private function collectVessels(array $mmsiList): array
    {
        if (empty($mmsiList)) {
            return [];
        }

        $vessels = Vessel::whereIn('mmsi', $mmsiList)->get()->toArray();

        Log::info('AIS Analysis: Navios identificados', [
            'count' => count($vessels),
        ]);

        return $vessels;
    }

    /**
     * BLOCO: Persistência de resultado da análise
     *
     * Usa transação PostgreSQL para atomicidade:
     * - Se qualquer parte falhar, nada é persistido
     * - Garante integridade dos dados
     *
     * Salvamos:
     * - Metadados da análise (timings, counts)
     * - Prompt enviado (para debug/auditoria)
     * - Resposta raw e parseada
     * - Eventos gerados pelo LLM
     * - Risk level calculado
     */
    private function persistResult(
        string $tipoGatilho,
        DateTimeInterface $inicio,
        DateTimeInterface $fim,
        array $messages,
        string $prompt,
        array $response,
        int $processingTimeMs,
    ): AnalysisSummary {
        $intervalMinutes = (int) ($inicio->diff($fim)->i);

        $riskLevel = $this->mapRiskLevel($response['dados']['nivel_risco'] ?? 'BAIXO');
        $events = $response['dados']['eventos'] ?? [];

        return DB::connection('ais')->transaction(function () use (
            $tipoGatilho,
            $inicio,
            $fim,
            $messages,
            $prompt,
            $response,
            $processingTimeMs,
            $intervalMinutes,
            $riskLevel,
            $events
        ) {
            $summary = new AnalysisSummary;
            $summary->trigger_type = $tipoGatilho;
            $summary->interval_minutes = $intervalMinutes;
            $summary->message_count = count($messages);
            $summary->period_start = Carbon::instance($inicio);
            $summary->period_end = Carbon::instance($fim);
            $summary->prompt_sent = $prompt;
            $summary->raw_response = $response['resposta_bruta'];
            $summary->parsed_response = $response['dados'];
            $summary->events = $events;
            $summary->risk_level = $riskLevel;
            $summary->executive_summary = $response['dados']['resumo_executivo'] ?? '';
            $summary->processing_time_ms = $processingTimeMs;
            $summary->model_used = $response['modelo_usado'];
            $summary->generated_at = now();
            $summary->save();

            return $summary;
        });
    }

    /**
     * Cria registro vazio quando não há mensagens para análise.
     */
    private function createEmptySummary(
        string $tipoGatilho,
        DateTimeInterface $inicio,
        DateTimeInterface $fim,
        int $messageCount,
    ): AnalysisSummary {
        $intervalMinutes = (int) ($inicio->diff($fim)->i);

        $summary = new AnalysisSummary;
        $summary->trigger_type = $tipoGatilho;
        $summary->interval_minutes = $intervalMinutes;
        $summary->message_count = $messageCount;
        $summary->period_start = Carbon::instance($inicio);
        $summary->period_end = Carbon::instance($fim);
        $summary->prompt_sent = '';
        $summary->raw_response = '';
        $summary->parsed_response = [];
        $summary->events = [];
        $summary->risk_level = AnalysisSummary::RISK_LOW;
        $summary->executive_summary = 'Nenhuma mensagem AIS recebida no período analisado.';
        $summary->processing_time_ms = 0;
        $summary->model_used = '';
        $summary->generated_at = now();
        $summary->save();

        return $summary;
    }

    /**
     * BLOCO: Mapeamento de nível de risco para constantes do modelo
     *
     * O LLM pode retornar níveis de risco em:
     * - Inglês: LOW, MEDIUM, HIGH, CRITICAL
     * - Português: BAIXO, MÉDIO, ALTO, CRÍTICO
     * - Variações maiúsculas/minúsculas
     *
     * Normalizamos para as constantes do modelo:
     * - AnalysisSummary::RISK_LOW
     * - AnalysisSummary::RISK_MEDIUM
     * - AnalysisSummary::RISK_HIGH
     * - AnalysisSummary::RISK_CRITICAL
     *
     * Valor padrão é BAIXO se não reconhecer.
     */
    private function mapRiskLevel(string $minimaxRisk): string
    {
        $normalized = strtoupper(trim($minimaxRisk));

        return match ($normalized) {
            'BAIXO', 'LOW' => AnalysisSummary::RISK_LOW,
            'MEDIO', 'MEDIUM' => AnalysisSummary::RISK_MEDIUM,
            'ALTO', 'HIGH' => AnalysisSummary::RISK_HIGH,
            'CRITICO', 'CRITICAL' => AnalysisSummary::RISK_CRITICAL,
            default => AnalysisSummary::RISK_LOW,
        };
    }

    /**
     * Calcula estatísticas da análise para cache.
     */
    private function calculateStats(AnalysisSummary $summary): array
    {
        return [
            'message_count'      => $summary->message_count,
            'vessel_count'       => 0,
            'processing_time_ms' => $summary->processing_time_ms,
            'risk_level'         => $summary->risk_level,
            'events_count'       => count($summary->events ?? []),
        ];
    }
}
