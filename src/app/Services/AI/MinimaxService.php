<?php

declare(strict_types=1);

namespace App\Services\AI;

use Exception;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Implementacao do servico de integracao com API Minimax.io.
 *
 * Gerencia comunicacao com o LLM para analise de trafego maritimo AIS,
 * incluindo retry com backoff exponencial e parsing de resposta JSON.
 */
class MinimaxService implements MinimaxServiceInterface
{
    private const DEFAULT_TIMEOUT = 30;

    private const DEFAULT_MAX_RETRIES = 3;

    private const DEFAULT_BASE_DELAY = 2;

    private const DEFAULT_BASE_URL = 'https://api.minimax.chat/v1';

    private const DEFAULT_MODEL = 'MiniMax-M2.1';

    private const VALID_RISK_LEVELS = [
        self::RISK_LEVEL_LOW,
        self::RISK_LEVEL_MEDIUM,
        self::RISK_LEVEL_HIGH,
        self::RISK_LEVEL_CRITICO,
    ];

    /**
     * Mapeamento de niveis de risco em ingles para portugues.
     */
    private const RISK_LEVEL_MAPPING = [
        'LOW'      => 'BAIXO',
        'MEDIUM'   => 'MEDIO',
        'HIGH'     => 'ALTO',
        'CRITICAL' => 'CRITICO',
    ];

    private const RISK_LEVEL_LOW = 'BAIXO';

    private const RISK_LEVEL_MEDIUM = 'MEDIO';

    private const RISK_LEVEL_HIGH = 'ALTO';

    private const RISK_LEVEL_CRITICO = 'CRITICO';

    private string $apiKey;

    private string $groupId;

    private string $model;

    private string $baseUrl;

    private int $timeout;

    private int $maxRetries;

    private float $baseDelay;

    /**
     * Construtor do servico Minimax.
     *
     * Inicializa parametros de configuracao do arquivo config/ais.php:
     * - ais.minimax.api_key: chave da API Minimax
     * - ais.minimax.group_id: ID do grupo na API
     * - ais.minimax.model: modelo LLM a utilizar
     * - ais.minimax.base_url: URL base da API
     * - ais.minimax.timeout: timeout das requisicoes (segundos)
     * - ais.minimax.max_retries: numero maximo de tentativas
     * - ais.minimax.base_delay: delay base para backoff (segundos)
     */
    public function __construct()
    {
        $this->apiKey = (string) config('ais.minimax.api_key', '');
        $this->groupId = (string) config('ais.minimax.group_id', '');
        $this->model = (string) config('ais.minimax.model', self::DEFAULT_MODEL);
        $this->baseUrl = (string) config('ais.minimax.base_url', self::DEFAULT_BASE_URL);
        $this->timeout = (int) config('ais.minimax.timeout', self::DEFAULT_TIMEOUT);
        $this->maxRetries = (int) config('ais.minimax.max_retries', self::DEFAULT_MAX_RETRIES);
        $this->baseDelay = (float) config('ais.minimax.base_delay', self::DEFAULT_BASE_DELAY);
    }

    /**
     * {@inheritdoc}
     */
    public function analisar(string $prompt): array
    {
        $startTime = hrtime(true);
        $lastException = null;

        /**
         * BLOCO: Retry com backoff exponencial
         *
         * Tentamos ate maxRetries vezes (padrao: 3).
         * Cada tentativa:
         * 1. Envia requisicao para API
         * 2. Extrai conteudo da resposta
         * 3. Faz parse do JSON
         * 4. Valida campos obrigatorios
         *
         * Se falhar, aguardamos antes da proxima tentativa.
         * O delay aumenta exponencialmente (2, 4, 8 segundos).
         */
        for ($attempt = 1; $attempt <= $this->maxRetries; $attempt++) {
            try {
                $response = $this->sendRequest($prompt);
                $content = $this->extractContent($response);
                $parsed = $this->parseJson($content);
                $this->validateResponse($parsed);

                // Normaliza nivel de risco para portugues
                $parsed['nivel_risco'] = $this->normalizeRiskLevel($parsed['nivel_risco']);

                $endTime = hrtime(true);
                $elapsedMs = (int) (($endTime - $startTime) / 1_000_000);

                Log::info('Minimax API: Analise concluida com sucesso', [
                    'modelo_usado' => $this->model,
                    'tentativas'   => $attempt,
                    'tempo_ms'     => $elapsedMs,
                ]);

                return [
                    'dados'          => $parsed,
                    'resposta_bruta' => $content,
                    'tempo_ms'       => $elapsedMs,
                    'modelo_usado'   => $this->model,
                ];
            } catch (Exception $e) {
                $lastException = $e;
                $this->handleRetry($attempt, $e);
            }
        }

        throw new RuntimeException(
            'Falha na analise Minimax apos ' . $this->maxRetries . ' tentativas: ' .
            ($lastException ? $lastException->getMessage() : 'Erro desconhecido'),
            0,
            $lastException,
        );
    }

    /**
     * {@inheritdoc}
     */
    public function getModel(): string
    {
        return $this->model;
    }

    /**
     * BLOCO: Envio de requisicao para API Minimax
     *
     * Monta payload com:
     * - model: modelo LLM a usar
     * - messages: prompt formatado como mensagem user
     * - tokens_to_generate: limite de resposta (2048)
     * - temperature: criatividade (0.7 = balanceado)
     * - top_p: diversidade de tokens (0.95)
     *
     * Headers incluem Bearer token e GroupId para autenticacao.
     */
    private function sendRequest(string $prompt): array
    {
        $url = rtrim($this->baseUrl, '/') . '/text/chatcompletion_v2';

        $payload = [
            'model'    => $this->model,
            'messages' => [
                [
                    'role'    => 'user',
                    'content' => $prompt,
                ],
            ],
            'tokens_to_generate' => 2048,
            'temperature'        => 0.7,
            'top_p'              => 0.95,
        ];

        $headers = [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Content-Type'  => 'application/json',
            'X-GroupId'     => $this->groupId,
        ];

        /**
         * BLOCO: Execucao da requisicao HTTP
         *
         * Usa Laravel Http client que:
         * - Gerencia conexao TCP
         * - Faz serializacao JSON
         * - Aplica timeout configurado
         *
         * Em caso de erro HTTP (4xx, 5xx):
         * - Logamos detalhes para debugging
         * - Lancamos excecao para retry handler
         */
        $response = Http::withHeaders($headers)
            ->timeout($this->timeout)
            ->post($url, $payload);

        if ($response->failed()) {
            $statusCode = $response->status();
            $errorBody = $response->body();

            Log::error('Minimax API: Erro na requisicao', [
                'status'   => $statusCode,
                'response' => $errorBody,
            ]);

            throw new RuntimeException("Minimax API retornou erro HTTP {$statusCode}");
        }

        $json = $response->json();

        /**
         * BLOCO: Validacao de resposta
         *
         * Verificamos se resposta nao e null.
         * Pode acontecer em casos de:
         * - Empty response body
         * - Invalid JSON
         * - Server error
         */
        if ($json === null) {
            throw new RuntimeException('Minimax API retornou resposta vazia ou invalida');
        }

        return $json;
    }

    /**
     * Extrai conteudo da resposta da API.
     *
     * @param array $response Resposta da API
     *
     * @return string Conteudo textual
     */
    private function extractContent(array $response): string
    {
        if (! isset($response['choices'][0]['message']['content'])) {
            throw new RuntimeException('Resposta da API Minimax nao contem choices[0].message.content');
        }

        return $response['choices'][0]['message']['content'];
    }

    /**
     * BLOCO: Parse do JSON da resposta LLM
     *
     * O LLM pode retornar JSON envolto em markdown:
     * ```json
     * { "resumo_executivo": "...", "nivel_risco": "..." }
     * ```
     *
     * Removemos:
     * - ```json no inicio
     * - ``` no fim
     * - Espacos em branco extras
     *
     * Depois facemos json_decode para obter array PHP.
     */
    private function parseJson(string $content): array
    {
        // Remove wrapper de markdown ```json ... ```
        $cleanedContent = preg_replace('/^```json\s*\n/', '', trim($content));
        $cleanedContent = preg_replace('/\n```$/', '', $cleanedContent);
        $cleanedContent = trim($cleanedContent);

        $decoded = json_decode($cleanedContent, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException(
                'Falha ao fazer parse do JSON da resposta: ' . json_last_error_msg(),
            );
        }

        return $decoded;
    }

    /**
     * BLOCO: Validacao de campos obrigatorios na resposta
     *
     * Verificamos existencia de:
     * - resumo_executivo: texto de analise
     * - nivel_risco: BAIXO, MEDIO, ALTO, CRITICO
     *
     * Se nivel vier em ingles, mapeamos para portugues.
     * Validamos contra lista de valores validos.
     *
     * Qualquer falha lancam excecao para retry.
     */
    private function validateResponse(array $parsed): void
    {
        if (! isset($parsed['resumo_executivo'])) {
            throw new RuntimeException('Resposta invalida: campo "resumo_executivo" nao encontrado');
        }

        if (! isset($parsed['nivel_risco'])) {
            throw new RuntimeException('Resposta invalida: campo "nivel_risco" nao encontrado');
        }

        $riskLevel = strtoupper($parsed['nivel_risco']);

        // Mapeia nivel de risco em ingles para portugues se necessario
        if (isset(self::RISK_LEVEL_MAPPING[$riskLevel])) {
            $riskLevel = self::RISK_LEVEL_MAPPING[$riskLevel];
        }

        if (! in_array($riskLevel, self::VALID_RISK_LEVELS, true)) {
            throw new RuntimeException(
                'Nivel de risco invalido: ' . $parsed['nivel_risco'] .
                '. Valores validos: BAIXO, MEDIO, ALTO, CRITICO',
            );
        }
    }

    /**
     * BLOCO: Gerenciamento de retry com backoff exponencial
     *
     * Estrategia de retry:
     * - Tentativas intermediarias: backoff exponencial
     *   delay = base_delay * 2^(attempt-1)
     *   Ex: 2, 4, 8, 16 segundos
     *
     * - Adicionamos jitter aleatorio para evitar thundering herd
     *   (todas as requisicoes tentando ao mesmo tempo)
     *
     * - Ultima tentativa: log de erro e exception
     *
     * O jitter e +/- 1000ms maximo.
     */
    private function handleRetry(int $attempt, Exception $exception): void
    {
        if ($attempt < $this->maxRetries) {
            $delay = $this->baseDelay * pow(2, $attempt - 1);
            $jitter = mt_rand(0, (int) ($delay * 1000)) / 1000;
            $totalDelay = $delay + $jitter;

            Log::warning('Minimax API: Tentativa falhou, aguardando retry', [
                'tentativa'      => $attempt,
                'max_tentativas' => $this->maxRetries,
                'delay_ms'       => (int) ($totalDelay * 1000),
                'erro'           => $exception->getMessage(),
            ]);

            usleep((int) ($totalDelay * 1_000_000));
        } else {
            Log::error('Minimax API: Todas as tentativas falharam', [
                'tentativas' => $this->maxRetries,
                'erro'       => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Normaliza nivel de risco para portugues.
     *
     * @param string $riskLevel Nivel de risco original
     *
     * @return string Nivel de risco normalizado
     */
    private function normalizeRiskLevel(string $riskLevel): string
    {
        $upper = strtoupper($riskLevel);

        // Mapeia ingles para portugues
        if (isset(self::RISK_LEVEL_MAPPING[$upper])) {
            return self::RISK_LEVEL_MAPPING[$upper];
        }

        // Ja esta em portugues, apenas normaliza
        return $upper;
    }
}
