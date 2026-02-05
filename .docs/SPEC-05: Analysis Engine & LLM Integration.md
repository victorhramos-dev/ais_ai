# SPEC-05: Analysis Engine & LLM Integration

## Document Metadata
- **Version**: 1.0.0
- **Status**: DRAFT
- **Depends On**: SPEC-00, SPEC-01, SPEC-04
- **Last Updated**: 2024-01-15

---

## 1. Overview

Serviço de análise de tráfego marítimo utilizando inteligência artificial para geração de resumos executivos, detecção de eventos e classificação de risco em tempo real. A análise é baseada em contexto geográfico do Porto de Santos e utiliza a API Minimax.io como provedor de LLM.

## 2. Architecture

```
┌─────────────────────────────────────────────────────────────────────────────┐
│                        ANALYSIS LAYER                                        │
│  ┌─────────────────────┐    ┌─────────────────────┐    ┌─────────────────┐ │
│  │   AnalysisTrigger   │───▶│   RunAnalysis Job  │───▶│  MinimaxService │ │
│  │   (interval/batch) │    │   (async queue)    │    │  (LLM API)      │ │
│  └─────────────────────┘    └─────────────────────┘    └─────────────────┘ │
│                                  │                              │          │
│                                  ▼                              ▼          │
│  ┌─────────────────────┐    ┌─────────────────────┐    ┌─────────────────┐ │
│  │   PromptBuilder     │    │  AnalysisService    │    │  ResponseParser │ │
│  │   (templates)       │    │  (orchestration)    │    │  (JSON decode)  │ │
│  └─────────────────────┘    └─────────────────────┘    └─────────────────┘ │
└─────────────────────────────────────────────────────────────────────────────┘
                                   │
                                   ▼
┌─────────────────────────────────────────────────────────────────────────────┐
│                           DATA LAYER                                          │
│  ┌─────────────────────┐    ┌─────────────────────┐    ┌─────────────────┐ │
│  │   AISMessage        │    │   Vessel            │    │  AnalysisSummary │ │
│  │   (PostgreSQL)     │    │   (Cache)           │    │  (PostgreSQL)   │ │
│  └─────────────────────┘    └─────────────────────┘    └─────────────────┘ │
└─────────────────────────────────────────────────────────────────────────────┘
                                   │
                                   ▼
┌─────────────────────────────────────────────────────────────────────────────┐
│                      PRESENTATION LAYER                                       │
│  ┌─────────────────────┐    ┌─────────────────────┐                        │
│  │   AnalysisCompleted │    │   AnalysisController │                        │
│  │   (WebSocket)      │    │   (REST API)        │                        │
│  └─────────────────────┘    └─────────────────────┘                        │
└─────────────────────────────────────────────────────────────────────────────┘
```

## 3. Analysis Triggers

### 3.1 Time-Based Trigger

Análise é executada automaticamente a cada 3 minutos, consolidando todas as mensagens recebidas no período.

```php
<?php

namespace App\Services\AIS;

use Illuminate\Support\Facades\Redis;
use App\Jobs\AIS\RunAnalysis;

/**
 * Serviço de gatilhos para análise de mensagens AIS.
 * 
 * Este serviço gerencia os dois tipos de gatilhos:
 * 1. **Gatilho por tempo**: A cada X minutos (padrão: 3)
 * 2. **Gatilho por batch**: A cada Y mensagens (padrão: 100)
 * 
 * A análise é executada de forma assíncrona através de Jobs Laravel,
 * permitindo processamento sem bloquear o fluxo principal de mensagens.
 * 
 * @package App\Services\AIS
 */
class AnalysisTriggerService
{
    /**
     * Chave Redis para contador de mensagens.
     * Formato: ais:analysis:message_counter
     */
    private const CHAVE_CONTADOR = 'ais:analysis:message_counter';

    /**
     * Chave Redis para timestamp da última análise.
     * Formato: ais:analysis:last_run
     */
    private const CHAVE_ULTIMA_ANALISE = 'ais:analysis:last_run';

    /**
     * Intervalo entre análises em minutos.
     * Valor configurável via config/environment.
     */
    private int $intervaloMinutos;

    /**
     * Quantidade de mensagens para gatilho batch.
     * Valor configurável via config/environment.
     */
    private int $tamanhoBatch;

    /**
     * Construtor do serviço de gatilhos.
     * 
     * Os valores são carregados da configuração, com fallbacks
     * para valores padrão caso não estejam configurados.
     * 
     * @param int|null $intervaloMinutos Intervalo entre análises (padrão: 3)
     * @param int|null $tamanhoBatch Mensagens para gatilho (padrão: 100)
     */
    public function __construct(
        ?int $intervaloMinutos = null,
        ?int $tamanhoBatch = null
    ) {
        // Carrega configuração ou usa valores padrão
        // O intervalo de 3 minutos foi escolhido porque:
        // - É curto o suficiente para detectar eventos em tempo real
        // - É longo o suficiente para acumular mensagens significativas
        // - Permite análise contextual sem sobrecarregar a API do LLM
        $this->intervaloMinutos = $intervaloMinutos ?? (int) config('ais.analysis.interval_minutes', 3);
        
        // O batch de 100 mensagens representa aproximadamente
        // 20 segundos de dados em período de pico (50 msgs/segundo)
        // Suficiente para análise estatística significativa
        $this->tamanhoBatch = $tamanhoBatch ?? (int) config('ais.analysis.batch_size', 100);
    }

    /**
     * Método chamado a cada nova mensagem processada.
     * 
     * Este método verifica se os critérios de gatilho foram atingidos
     * e, se positivo, dispara a análise de forma assíncrona.
     * 
     * A verificação é otimizada para mínimo overhead:
     * - Operações Redis são muito rápidas (< 1ms)
     * - Apenas incrementa contador e verifica limiares
     * - O job de análise é executado em fila separada
     * 
     * @return void
     * 
     * @example
     * ```php
     * // Chamado após cada mensagem ser adicionada ao buffer
     * $trigger->onMessage();
     * 
     * // Se gatilho ativado, job é dispatchado automaticamente
     * ```
     */
    public function onMessage(): void
    {
        // BLOCO: Incremento do contador de mensagens
        // 
        // INCR é atômico, garantindo consistência mesmo
        // com múltiplos pods processando simultaneamente.
        // O contador é resetado após cada análise.
        $contagem = Redis::incr(self::CHAVE_CONTADOR);

        // BLOCO: Verificação de gatilho por batch
        // 
        // Se o número de mensagens desde a última análise
        // atingir o limiar configurado, dispara análise.
        // Útil em períodos de alto tráfego onde o intervalo
        // de tempo não seria suficiente.
        if ($contagem >= $this->tamanhoBatch) {
            $this->dispararAnalise('batch');
            
            // Reseta contador para próxima análise
            Redis::set(self::CHAVE_CONTADOR, 0);
            
            return;
        }

        // BLOCO: Verificação de gatilho por tempo
        // 
        // Verifica se o tempo desde a última análise
        // ultrapassou o intervalo configurado.
        // Usa timestamp Unix para máxima eficiência.
        $ultimaExecucao = Redis::get(self::CHAVE_ULTIMA_ANALISE);
        $tempoUltimaExecucao = $ultimaExecucao ? (int) $ultimaExecucao : 0;
        
        $tempoDecorridoSegundos = time() - $tempoUltimaExecucao;
        $intervaloSegundos = $this->intervaloMinutos * 60;

        if ($tempoDecorridoSegundos >= $intervaloSegundos) {
            $this->dispararAnalise('interval');
        }
    }

    /**
     * Dispara o job de análise de forma assíncrona.
     * 
     * @param string $tipoGatilho Tipo do gatilho: 'interval' | 'batch' | 'manual'
     * 
     * @return void
     */
    private function DispararAnalise(string $tipoGatilho): void
    {
        // BLOCO: Registro do timestamp da análise
        // 
        // Atualiza o timestamp ANTES de dispatchar o job
        // para evitar análises duplicadas em caso de
        // execução simultânea em múltiplos pods.
        Redis::set(self::CHAVE_ULTIMA_ANALISE, (string) time());

        // BLOCO: Dispatch do job para fila
        // 
        // O job RunAnalysis é executado de forma assíncrona,
        // permitindo que o processamento de mensagens continue
        // sem interrupção. A análise pode levar vários
        // segundos/minutos dependendo do volume de dados.
        RunAnalysis::dispatch($tipoGatilho)
            ->onQueue('ais-analysis')
            ->delay(now()->addSeconds(1)); // Pequeno delay para estabilidade

        // Log para monitoramento
        logger()->info('Análise Disparada', [
            'tipo' => $tipoGatilho,
            'intervalo_minutos' => $this->intervaloMinutos,
            'batch_size' => $this->tamanhoBatch,
        ]);
    }

    /**
     * Gatilho manual para forçar análise imediata.
     * 
     * Útil para:
     * - Debugging e testes
        * - Análise sob demanda de operador
     * - Recuperação de falhas
     * 
     * @return void
     */
    public function forcarGatilho(): void
    {
        $this->dispararAnalise('manual');
    }

    /**
     * Obtém estatísticas dos gatilhos.
     * 
     * @return array{
     *     contador_mensagens: int,
     *     ultima_analise: int|null,
     *     intervalo_configurado: int,
     *     batch_configurado: int
     * }
     */
    public function getStats(): array
    {
        $ultimaExecucao = Redis::get(self::CHAVE_ULTIMA_ANALISE);
        
        return [
            'contador_mensagens' => (int) Redis::get(self::CHAVE_CONTADOR) ?? 0,
            'ultima_analise' => $ultimaExecucao ? (int) $ultimaExecucao : null,
            'intervalo_configurado' => $this->intervaloMinutos,
            'batch_configurado' => $this->tamanhoBatch,
        ];
    }
}
```

### 3.2 Batch Processing Flow

```
Message Received → onMessage() → Check Counter → Check Timer
                                              │
                                              ├───▶ Batch ≥ 100 → Trigger Analysis
                                              │
                                              └───▶ Timer ≥ 3min → Trigger Analysis
```

## 4. Prompt Engineering

### 4.1 Base Prompt Template

```php
/**
 * Template de prompt para análise de tráfego marítimo.
 * 
 * O template é estruturado para maximizar a qualidade das análises
 * geradas pelo LLM, incluindo:
 * - Contexto geográfico específico do Porto de Santos
 * - Definição clara de tarefas
 * - Formato de resposta JSON estruturado
 * - Exemplos de eventos a serem detectados
 * 
 * O prompt é processado pelo PromptBuilder que substitui
 * placeholders como {messages}, {interval}, etc.
 * 
 * @package App\Services\AIS
 */
return <<<'PROMPT'
Você é um analista de tráfego marítimo altamente especializado, com profundo conhecimento das operações portuárias brasileiras, especialmente do Porto de Santos - o maior porto da América Latina.

## CONTEXTO GEOGRÁFICO: PORTO DE SANTOS

### Localização e Características
- **Coordenadas**: Latitude -23.95° a -24.02°, Longitude -46.30° a -46.42°
- **Canal de Santos**: Principal via de navegação, profundidade de 15m
- **Acesso**: Atlântico através da Barra de Santos
- **Capacidade**: Recebe navios de grande porte (até 366m de comprimento)

### Áreas Operacionais Principais

1. **Canal de Acesso**
   - Latitude: -24.0050 a -23.9850 (entrada norte)
   - Largura: ~300m
   - Profundidade: 13-15m
   - Restrição: Velocidade máxima de 12 nós

2. **Bacia de Evolução**
   - Área de manobras para navios entrando/saindo
   - Coordenadas centro: -23.96°, -46.32°
   - Raio operacional: ~1km

3. **Área de Fundeio**
   - Raio de 5km do ponto -24.0200, -46.3100
   - Capacidade: ~50 navios simultâneos
   - Profundidade: 10-15m

4. **Berços de Atracação**
   - Terminal de Contêineres (TE Santos): Berços 1-8
   - Terminal de Grãos: Berços 9-18
   - Terminal de Produtos Diversos: Berços 19-35
   - Doca do Saboó: Berços 36-42

### Tipos de Navios Comuns
- **Portacontainers**: 8.000 a 24.000 TEUs
- **Graneleiros**: Capesize, Panamax, Handymax
- **Petroleiros**: Aframax, Suezmax
- **Roll-on/Roll-off**: Veículos
- **Cruzeiros**: Navios de passageiros

## CLASSIFICAÇÃO DE EVENTOS MARÍTIMOS

### Prioridade ALTA: Eventos de Navegação

1. **ENTRADA_CANAL**
   - Navio iniciando entrada no canal de Santos
   - Velocidade típica: 8-12 nós
   - Indicador: Aproximação da área de entrada (-24.0050 lat)

2. **SAIDA_CANAL**
   - Navio deixando o canal em direção ao mar
   - Velocidade típica: 10-14 nós
   - Indicador: Afastamento da área de entrada

3. **MANOBRA_ANCORAGEM**
   - Navio iniciando processo de ancoragem
   - Velocidade: < 2 nós
   - Localização: Área de fundeio
   - Indicadores: Redução drástica de velocidade, status NAV_NOT_UNDER_COMMAND

4. **MANOBRADA_ATRACACAO**
   - Navio em processo de atracação
   - Velocidade: < 1 nó
   - Movimento: Curvas, aproximação de berço
   - Indicadores: ROT (Rate of Turn) > 5°/min, múltiplas mudanças de rumo

5. **SAIDA_BERCO**
   - Navio deixando berço de atracação
   - Indicadores: Status mudando para UNDERWAY_USING_ENGINE

### Prioridade MÉDIA: Padrões de Comportamento

6. **VELOCIDADE_ANORMAL**
   - Velocidade excessiva em áreas restritas
   - Canal: > 12 nós
   - Área de fundeio: > 5 nós
   - Proximidade a outros navios: > 8 nós

7. **DESVIO_ROTA**
   - Navio saindo significativamente da rota esperada
   - Distância da rota esperada: > 500m
   - Causa comum: Manobra de avoidance, erro de navegação

8. **PROXIMIDADE_CRITICA**
   - Distância CPA (Closest Point of Approach) < 0.5 NM
   - Risco de colisão aumentado
   - Requer monitoramento contínuo

### Prioridade BAIXA: Observações

9. **AIS_DESLIGADO**
   - Transponder desligado durante operação
   - Status: AIS_NOT_OPERATIONAL
   - Risco: Navio "invisível" no sistema

10. **MUDANCA_DESTINO**
    - Navio alterando destino declarado
    - Indicador: Mudança no campo destination

## DADOS DE ENTRADA

### Mensagens AIS Recebidas (últimos {interval} minutos)

{messages}

### Estatísticas do Período

| Métrica | Valor |
|---------|-------|
| Total de Mensagens | {message_count} |
| Embarcações Únicas | {vessel_count} |
| Tipos de Mensagem | {message_types} |
| Período | {period_start} a {period_end} |

## TAREFAS DE ANÁLISE

### Obrigatório: Análise Estruturada

Analise as mensagens AIS e produza um relatório estruturado contendo:

1. **Resumo Executivo (2-3 frases)**
   - Situação geral do tráfego
   - Principais eventos identificados
   - Nível de risco geral

2. **Lista de Eventos**
   - Para cada evento identificado:
     * Timestamp ISO 8601
     * MMSI do navio
     * Nome do navio (se disponível via msg tipo 5)
     * Tipo de evento (conforme classificação acima)
     * Descrição em português brasileiro natural
     * Dados técnicos: posição, velocidade, rumo, status

3. **Classificação de Risco**
   - BAIXO: Tráfego normal, sem incidentes
   - MÉDIO: Evento requiring atenção, sem risco imediato
   - ALTO: Situação potencialmente perigosa
   - CRÍTICO: Risco iminente de colisão ou acidente

4. **Alertas Específicos**
   - Navios com comportamento anômalo
   - Violações de zonas restritas
   - Falhas de AIS reportadas

5. **Métricas Operacionais**
   - Navios em trânsito no canal
   - Navios fundeados na área
   - Navios atracados nos terminais
   - Movimentações significativas detectadas

## FORMATO DE RESPOSTA (JSON)

Retorne APENAS um objeto JSON válido, sem markdown, sem texto adicional:

```json
{{
  "resumo_executivo": "string - 2-3 frases em português brasileiro",
  "eventos": [
    {{
      "timestamp": "2024-01-15T14:32:00Z",
      "mmsi": "string - 9 dígitos",
      "nome_navio": "string ou null - nome do navio se disponível",
      "tipo_evento": "string - ENTRADA_CANAL|SAIDA_CANAL|MANOBRA_ANCORAGEM|MANOBRADA_ATRACACAO|SAIDA_BERCO|VELOCIDADE_ANORMAL|DESVIO_ROTA|PROXIMIDADE_CRITICA|AIS_DESLIGADO|MUDANCA_DESTINO",
      "descricao": "string - descrição detalhada em português brasileiro",
      "dados": {{
        "posicao": {{"lat": float, "lon": float}},
        "velocidade": float - nós,
        "rumo": float - graus (0-359),
        "status_navegacao": int - código AIS status,
        "destino": "string ou null"
      }}
    }}
  ],
  "nivel_risco": "BAIXO|MEDIO|ALTO|CRITICO",
  "alertas": ["string - lista de alertas específicos"],
  "metricas": {{
    "navios_em_transito": int,
    "navios_fundeados": int,
    "navios_atracados": int,
    "total_navios_unicos": int,
    "mensagens_processadas": int
  }},
  "periodo_analise": {{
    "inicio": "2024-01-15T14:00:00Z",
    "fim": "2024-01-15T14:15:00Z",
    "duracao_minutos": int
  }}
}}
```

## REGRAS DE GERAÇÃO

1. **Português Brasileiro**: Toda descrição em pt-BR natural
2. **Especificidade**: Usar nomes de terminais, berços, áreas quando aplicável
3. **Precisão**: Timestamps em ISO 8601, coordenadas com 6 decimais
4. **Contexto**: Explicar o "porquê" dos eventos quando possível
5. **Ordenação**: Eventos mais recentes primeiro
6. **Relevância**: Focar em eventos operacionais significativos

## EXEMPLO DE RESPOSTA IDEAL

```json
{{
  "resumo_executivo": "Tráfego moderado no Canal de Santos durante a janela de maré alta. MSC MARINA em manobra de atracação no T-23 com rebocadores em posição. COSCO SHIPPING ARIES aguarda fora do canal para entrada programada às 15h00.",
  "eventos": [
    {{
      "timestamp": "2024-01-15T14:32:00Z",
      "mmsi": "538006540",
      "nome_navio": "MSC MARINA",
      "tipo_evento": "MANOBRADA_ATRACACAO",
      "descricao": "MSC MARINA reduziu velocidade para 4 nós e iniciou curva de aproximação ao Terminal 23, com rebocadores SSL SANTOS e TCP 1 em posição de apoio. Navio alinha rumo 275° para aproximação do berço.",
      "dados": {{
        "posicao": {{"lat": -23.9542, "lon": -46.3089}},
        "velocidade": 4.2,
        "rumo": 275,
        "status_navegacao": 0,
        "destino": "SANTOS"
      }}
    }},
    {{
      "timestamp": "2024-01-15T14:35:00Z",
      "mmsi": "477234500",
      "nome_navio": "COSCO SHIPPING ARIES",
      "tipo_evento": "ENTRADA_CANAL",
      "descricao": "COSCO SHIPPING ARIES posiciona-se para entrada no canal de acesso, aguardando autorização da Praticagem. Velocidade mantida em 10 nós para manobrabilidade.",
      "dados": {{
        "posicao": {{"lat": -24.0012, "lon": -46.3201}},
        "velocidade": 10.1,
        "rumo": 315,
        "status_navegacao": 0,
        "destino": "SANTOS"
      }}
    }}
  ],
  "nivel_risco": "BAIXO",
  "alertas": [],
  "metricas": {{
    "navios_em_transito": 3,
    "navios_fundeados": 12,
    "navios_atracados": 28,
    "total_navios_unicos": 43,
    "mensagens_processadas": 156
  }},
  "periodo_analise": {{
    "inicio": "2024-01-15T14:00:00Z",
    "fim": "2024-01-15T14:15:00Z",
    "duracao_minutos": 15
  }}
}}
```
PROMPT;
```

## 5. MinimaxService Integration

### 5.1 Service Implementation

```php
<?php

namespace App\Services\AI;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;

/**
 * Serviço de integração com API Minimax.io.
 * 
 * Este serviço gerencia toda a comunicação com o provedor de LLM,
 * incluindo:
 * - Construção e envio de requisições
 * - Tratamento de erros e retry automático
 * - Parsing de respostas JSON
 * - Rate limiting e caching
 * 
 * A API Minimax foi escolhida por:
 * - Suporte a contexto longo (128K tokens)
 * - Excelente custo-benefício
 * - Baixa latência de resposta
 * - API estável e bem documentada
 * 
 * @package App\Services\AI
 */
class MinimaxService
{
    /**
     * Endpoint da API Minimax para chat completion.
     */
    private const API_URL = 'https://api.minimax.io/v1/text/chatcompletion_v2';

    /**
     * Timeout padrão para requisições em segundos.
     * Análise AIS pode levar tempo para processar muitas mensagens.
     */
    private const TIMEOUT = 60;

    /**
     * Número máximo de tentativas em caso de falha.
     * Retry com backoff exponencial para resiliência.
     */
    private const MAX_RETRIES = 3;

    /**
     * Delay inicial para retry em segundos.
     */
    private const RETRY_DELAY_BASE = 2;

    /**
     * API Key configurada.
     */
    private string $apiKey;

    /**
     * Modelo selecionado para análise.
     */
    private string $model;

    /**
     * Temperatura para geração (criatividade vs determinismo).
     * Valor baixo (0.3) para respostas mais consistentes.
     */
    private float $temperature;

    /**
     * Construtor do serviço Minimax.
     * 
     * @param string $apiKey Chave da API Minimax (configurada em .env)
     * @param string $model Modelo a ser utilizado
     * @param float $temperature Controle de criatividade das respostas
     */
    public function __construct(
        ?string $apiKey = null,
        ?string $model = null,
        ?float $temperature = null
    ) {
        $this->apiKey = $apiKey ?? config('services.minimax.api_key');
        $this->model = $model ?? config('services.minimax.model', 'minimax-max-128k');
        $this->temperature = $temperature ?? config('services.minimax.temperature', 0.3);
    }

    /**
     * Envia prompt para análise e retorna resposta processada.
     * 
     * Este é o método principal do serviço, responsável por:
     * 1. Construir a requisição formatada
     * 2. Enviar para a API Minimax com retry
     * 3. Processar e validar a resposta
     * 4. Retornar dados estruturados para persistência
     * 
     * @param string $prompt Prompt formatado com contexto AIS
     * 
     * @return array{
     *     dados: array,
     *     resposta_bruta: string,
     *     tempo_ms: int,
     *     modelo_usado: string
     * }
     * 
     * @throws \RuntimeException Se todas as tentativas falharem
     * 
     * @example
     * ```php
     * $servico = new MinimaxService();
     * $resultado = $servico->analisar($promptFormatado);
     * 
     * // Resultado pronto para persistência
     * AnalysisSummary::create($resultado['dados']);
     * ```
     */
    public function analisar(string $prompt): array
    {
        $tempoInicio = microtime(true);
        $tentativa = 0;
        $ultimoErro = null;

        // BLOCO: Loop de retry com backoff exponencial
        // 
        // Este loop implementa retry automático para lidar com:
        // - Falhas de rede temporárias
        // - Rate limiting (HTTP 429)
        // - Erros temporários do servidor (HTTP 5xx)
        // - Timeouts de conexão
        // 
        // Estratégia de backoff:
        // - Tentativa 1: imediato
        // - Tentativa 2: delay de 2^s (2 segundos)
        // - Tentativa 3: delay de 4 segundos
        // 
        // Limita tentativas para evitar loops infinitos.
        while ($tentativa < self::MAX_RETRIES) {
            try {
                // BLOCO: Construção da requisição HTTP
                // 
                // A estrutura segue o formato esperado pela API Minimax:
                // - messages: array de mensagens (system + user)
                // - model: modelo selecionado
                // - temperature: controle de criatividade
                // - max_tokens: limite de tokens na resposta
                $respostaBruta = $this->enviarRequisicao([
                    'model' => $this->model,
                    'messages' => [
                        [
                            'role' => 'system',
                            'content' => $this->getSystemPrompt()
                        ],
                        [
                            'role' => 'user',
                            'content' => $prompt
                        ]
                    ],
                    'temperature' => $this->temperature,
                    'max_tokens' => 4096,
                    'response_format' => ['type' => 'json_object']
                ]);

                // BLOCO: Parsing e validação da resposta
                // 
                // Extrai o JSON da resposta, valida estrutura
                // e retorna dados processados prontos para uso.
                $dados = $this->processarResposta($respostaBruta);

                // Calcula tempo de processamento em milissegundos
                $tempoMs = (int) ((microtime(true) - $tempoInicio) * 1000);

                return [
                    'dados' => $dados,
                    'resposta_bruta' => $respostaBruta,
                    'tempo_ms' => $tempoMs,
                    'modelo_usado' => $this->model
                ];

            } catch (\Exception $e) {
                $ultimoErro = $e;
                $tentativa++;

                // BLOCO: Cálculo de delay para próxima tentativa
                // 
                // Delay = 2^($tentativa - 1) * RETRY_DELAY_BASE
                // Limita delay máximo a 30 segundos para evitar
                // wait excessivamente longo.
                if ($tentativa < self::MAX_RETRIES) {
                    $delay = min(
                        pow(2, $tentativa - 1) * self::RETRY_DELAY_BASE,
                        30
                    );

                    Log::warning("Análise Minimax - Tentativa {$tentativa} falhou", [
                        'erro' => $e->getMessage(),
                        'proxima_tentativa_em' => $delay . 's'
                    ]);

                    sleep($delay);
                }
            }
        }

        // BLOCO: Tratamento de falha definitiva
        // 
        // Se todas as tentativas falharem, lança exceção
        // com detalhes do erro para tratamento pelo caller.
        throw new \RuntimeException(
            "Falha após " . self::MAX_RETRIES . " tentativas de análise: " .
            $ultimoErro->getMessage(),
            0,
            $ultimoErro
        );
    }

    /**
     * Envia requisição HTTP para a API Minimax.
     * 
     * @param array $payload Dados da requisição
     * 
     * @return string Resposta JSON bruta
     * 
     * @throws \RuntimeException Em caso de erro HTTP
     */
    private function enviarRequisicao(array $payload): string
    {
        // BLOCO: Construção da requisição HTTP
        // 
        // Usa Laravel Http client para simplicidade e retries
        // automática configurável.
        $resposta = Http::withHeaders([
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json'
        ])
        ->timeout(self::TIMEOUT)
        ->connectTimeout(10)
        ->post(self::API_URL, $payload);

        // BLOCO: Tratamento de códigos de erro HTTP
        // 
        // Cada código requer tratamento específico:
        // - 400: Request mal formatada (erro de programação)
        // - 401: API Key inválida (configuração errada)
        // - 429: Rate limiting (esperar e retry)
        // - 500+: Erro interno do servidor (retry automático)
        if ($resposta->failed()) {
            $codigo = $resposta->status();
            $corpo = $resposta->body();

            Log::error("Erro HTTP na API Minimax", [
                'codigo' => $codigo,
                'resposta' => substr($corpo, 0, 500)
            ]);

            // Lança exceção específica para cada tipo de erro
            // O caller pode tratar cada tipo diferentemente.
            match ($codigo) {
                401 => throw new \RuntimeException("API Key Minimax inválida"),
                429 => throw new \RuntimeException("Rate limiting Minimax atingido"),
                500, 502, 503, 504 => throw new \RuntimeException(
                    "Erro temporário do servidor Minimax (HTTP {$codigo})"
                ),
                default => throw new \RuntimeException(
                    "Erro HTTP Minimax: {$codigo}"
                )
            };
        }

        return $resposta->body();
    }

    /**
     * Processa e valida resposta JSON da API.
     * 
     * @param string $respostaBruta JSON bruto da API
     * 
     * @return array Dados processados e validados
     * 
     * @throws \InvalidArgumentException Se resposta for inválida
     */
    private function processarResposta(string $respostaBruta): array
    {
        // BLOCO: Decodificação do JSON externo
        // 
        // A resposta da API Minimax tem estrutura:
        // {
        //   "choices": [{ "message": { "content": "..." } }]
        // }
        $dados = json_decode($respostaBruta, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \InvalidArgumentException(
                "JSON inválido da API Minimax: " . json_last_error_msg()
            );
        }

        // BLOCO: Extração do conteúdo gerado
        // 
        // Extrai o conteúdo da mensagem escolhida.
        // choices[0] é sempre a melhor resposta (sorted by score).
        if (!isset($dados['choices'][0]['message']['content'])) {
            throw new \InvalidArgumentException(
                "Estrutura de resposta Minimax inválida: campo 'content' não encontrado"
            );
        }

        $conteudo = $dados['choices'][0]['message']['content'];

        // BLOCO: Extração do JSON interno
        // 
        // O LLM pode retornar:
        // 1. JSON puro: {...}
        // 2. JSON em markdown: ```json {...} ```
        // 3. Texto com JSON: "Aqui está a análise: {...}"
        // 
        // Precisamos extrair apenas o JSON válido.
        $jsonContent = $this->extrairJson($conteudo);
        $parsed = json_decode($jsonContent, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \InvalidArgumentException(
                "JSON interno inválido: " . json_last_error_msg()
            );
        }

        // BLOCO: Validação de campos obrigatórios
        // 
        // Garante que a resposta tem todos os campos
        // necessários para persistência e apresentação.
        $this->validarEstrutura($parsed);

        return $parsed;
    }

    /**
     * Extrai JSON de string com possible markdown wrapper.
     * 
     * @param string $conteudo Conteúdo potencialmente com JSON
     * 
     * @return string JSON limpo
     */
    private function extrairJson(string $conteudo): string
    {
        // BLOCO: Detecção de bloco markdown ```json
        // 
        // Remove wrapper de markdown se presente.
        if (preg_match('/```json\s*\n?(.*?)\n?\s*```/s', $conteudo, $matches)) {
            return trim($matches[1]);
        }

        // BLOCO: Detecção de objeto JSON no texto
        // 
        // Procura pelo primeiro { até o último } correspondentes.
        // Útil quando a IA adiciona texto explicativo.
        if (preg_match('/\{(?:[^{}]|(?:\{(?:[^{}]|(?:\{[^{}]*\})*\}))*\}/s', $conteudo, $matches)) {
            return trim($matches[0]);
        }

        // Retorna original se não encontrar padrão
        // O json_decode vai falhar e será tratado como erro
        return $conteudo;
    }

    /**
     * Valida estrutura mínima da resposta.
     * 
     * @param array $resposta Resposta parseada
     * 
     * @throws \InvalidArgumentException Se campos obrigatórios faltarem
     */
    private function validarEstrutura(array $resposta): void
    {
        // BLOCO: Campos obrigatórios para persistência
        // 
        // Validamos apenas os campos essenciais.
        // Campos opcionais podem estar ausentes.
        $camposObrigatorios = ['resumo_executivo', 'nivel_risco'];
        
        foreach ($camposObrigatorios as $campo) {
            if (!isset($resposta[$campo])) {
                throw new \InvalidArgumentException(
                    "Campo obrigatório faltando na resposta: {$campo}"
                );
            }
        }

        // BLOCO: Validação de nível de risco
        // 
        // Garante que nivel_risco seja um dos valores válidos.
        // Evita respostas mal formatadas ou fora de controle.
        $niveisValidos = ['BAIXO', 'MEDIO', 'ALTO', 'CRITICO'];
        
        if (!in_array($resposta['nivel_risco'], $niveisValidos, true)) {
            throw new \InvalidArgumentException(
                "Nível de risco inválido: '{$resposta['nivel_risco']}'. " .
                "Valores válidos: " . implode(', ', $niveisValidos)
            );
        }
    }

    /**
     * Retorna o system prompt base.
     * 
     * @return string System prompt
     */
    private function getSystemPrompt(): string
    {
        return <<<'SYSTEM'
Você é um analista de tráfego marítimo especializado em operações portuárias brasileiras, particularmente o Porto de Santos. Você gera análises técnicas precisas, objetivas e em português brasileiro.

Suas responsabilidades:
1. Analisar mensagens AIS e identificar eventos significativos
2. Classificar riscos de navegação com precisão
3. Fornecer descrições claras e técnicas
4. Manter consistência na nomenclatura e formato

Você sempre:
- Responde em formato JSON válido
- Usa timestamps ISO 8601
- Fornece coordenadas com 6 decimais
- Mantém descrições concisas mas informativas
- Prioriza segurança marítima

Você nunca:
- Inventa informações não presentes nos dados
- Altera coordenadas ou valores
- Usa markdown fora do JSON
SYSTEM;
    }

    /**
     * Get current model being used.
     * 
     * @return string
     */
    public function getModel(): string
    {
        return $this->model;
    }
}
```

## 6. Analysis Service

### 6.1 Service Class

```php
<?php

namespace App\Services\AIS;

use App\Jobs\AIS\RunAnalysis;
use App\Models\AISMessage;
use App\Models\AnalysisSummary;
use App\Models\Vessel;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Serviço principal de análise de mensagens AIS.
 * 
 * Este serviço orquestra todo o processo de análise:
 * 1. Coleta mensagens do período
 * 2. Prepara contexto geográfico
 * 3. Constrói prompt estruturado
 * 4. Chama MinimaxService
 * 5. Persiste resultados
 * 6. Dispara eventos
 * 
 * @package App\Services\AIS
 */
class AnalysisService
{
    /**
     * Intervalo padrão para análise em minutos.
     */
    private int $intervaloMinutos;

    /**
     * Construtor do serviço.
     * 
     * @param int|null $intervaloMinutos Intervalo de análise (padrão: 3)
     */
    public function __construct(?int $intervaloMinutos = null)
    {
        $this->intervaloMinutos = $intervaloMinutos ?? 3;
    }

    /**
     * Executa análise para um período específico.
     * 
     * Este é o método principal chamado pelo job RunAnalysis.
     * Ele orquestra todo o fluxo de análise.
     * 
     * @param string $tipoGatilho Tipo do gatilho: 'interval' | 'batch' | 'manual'
     * @param \DateTimeInterface|null $periodoInicio Início do período (padrão: agora - intervalo)
     * @param \DateTimeInterface|null $periodoFim Fim do período (padrão: agora)
     * 
     * @return \App\Models\AnalysisSummary Resultado da análise
     * 
     * @throws \Exception Se houver erro durante a análise
     */
    public function executarAnalise(
        string $tipoGatilho,
        ?\DateTimeInterface $periodoInicio = null,
        ?\DateTimeInterface $periodoFim = null
    ): AnalysisSummary {
        // BLOCO: Definição do período de análise
        // 
        // Se não especificado, usa o intervalo configurado
        // terminado no momento atual.
        $periodoFim = $periodoFim ?? now();
        $periodoInicio = $periodoInicio ?? now()->subMinutes($this->intervaloMinutos);

        Log::info('Iniciando análise AIS', [
            'tipo_gatilho' => $tipoGatilho,
            'periodo_inicio' => $periodoInicio->toIso8601String(),
            'periodo_fim' => $periodoFim->toIso8601String()
        ]);

        // BLOCO: Coleta de mensagens do período
        // 
        // Busca todas as mensagens AIS no intervalo especificado.
        // A query é otimizada para performance usando índices.
        $mensagens = $this->coletarMensagens($periodoInicio, $periodoFim);

        if ($mensagens->isEmpty()) {
            Log::info('Nenhuma mensagem no período, pulando análise');
            
            return $this->criarAnaliseVazia($tipoGatilho, $periodoInicio, $periodoFim);
        }

        // BLOCO: Preparação do contexto
        // 
        // Coleta informações complementares:
        // - Dados de vessels (cache)
        // - Tipos de mensagem mais frequentes
        // - Estatísticas do período
        $contexto = $this->prepararContexto($mensagens, $periodoInicio, $periodoFim);

        // BLOCO: Construção do prompt
        // 
        // Usa o PromptBuilder para criar prompt estruturado
        // com placeholders substituídos pelos dados reais.
        $prompt = $this->construirPrompt($contexto);

        // BLOCO: Execução da análise via LLM
        // 
        // Chama o serviço de IA e obtém resposta processada.
        $resultado = $this->chamarLLM($prompt);

        // BLOCO: Persistência dos resultados
        // 
        // Salva a análise completa no banco de dados
        // para referência histórica e API.
        $analise = $this->persistirAnalise(
            $tipoGatilho,
            $periodoInicio,
            $periodoFim,
            $mensagens,
            $resultado
        );

        // BLOCO: Disparo de eventos
        // 
        // Notifica sistemas conectados via WebSocket
        // e atualiza caches se necessário.
        $this->dispararEventos($analise);

        return $analise;
    }

    /**
     * Coleta mensagens AIS do período especificado.
     * 
     * @param \DateTimeInterface $inicio
     * @param \DateTimeInterface $fim
     * 
     * @return \Illuminate\Support\Collection
     */
    private function coletarMensagens(\DateTimeInterface $inicio, \DateTimeInterface $fim): Collection
    {
        return AISMessage::query()
            ->whereBetween('received_at', [$inicio, $fim])
            ->orderBy('received_at', 'asc')
            ->get();
    }

    /**
     * Prepara contexto adicional para a análise.
     * 
     * @param Collection $mensagens
     * @param \DateTimeInterface $inicio
     * @param \DateTimeInterface $fim
     * 
     * @return array
     */
    private function prepararContexto(
        Collection $mensagens,
        \DateTimeInterface $inicio,
        \DateTimeInterface $fim
    ): array {
        // BLOCO: Cálculo de métricas do período
        // 
        // Métricas básicas para o resumo executivo.
        $mensagemCount = $mensagens->count();
        $vesselCount = $mensagens->pluck('mmsi')->unique()->count();
        
        // Contagem por tipo de mensagem
        $tipoContagem = $mensagens
            ->groupBy('message_type')
            ->map(fn($g) => $g->count())
            ->toArray();

        // BLOCO: Formatação de mensagens para o prompt
        // 
        // Limita a 50 mensagens mais relevantes para
        // evitar token overflow no LLM.
        // Seleciona mensagens representativas de cada vessel.
        $mensagensFormatadas = $mensagens
            ->groupBy('mmsi')
            ->map(fn($group) => $group->first())
            ->take(50)
            ->map(function ($msg) {
                return sprintf(
                    "[%s] MMSI: %s | Tipo: %d | Pos: %.6f, %.6f | Sog: %.1f | Cog: %.1f | Stat: %d",
                    $msg->received_at->format('H:i:s'),
                    $msg->mmsi,
                    $msg->message_type,
                    $msg->latitude ?? 0,
                    $msg->longitude ?? 0,
                    $msg->speed ?? 0,
                    $msg->course ?? 0,
                    $msg->nav_status ?? 99
                );
            })
            ->join("\n");

        // BLOCO: Recuperação de dados de vessels
        // 
        // Busca informações complementares dos vessels
        // para enriquecer a análise.
        $mmsis = $mensagens->pluck('mmsi')->unique()->take(20)->toArray();
        $vessels = Vessel::whereIn('mmsi', $mmsis)->get()->keyBy('mmsi');

        return [
            'mensagens' => $mensagensFormatadas,
            'mensagem_count' => $mensagemCount,
            'vessel_count' => $vesselCount,
            'tipo_contagem' => $tipoContagem,
            'periodo_inicio' => $inicio->format('Y-m-d H:i:s'),
            'periodo_fim' => $fim->format('Y-m-d H:i:s'),
            'duracao_minutos' => (int) ($inicio->diff($fim)->i + $inicio->diff($fim)->h * 60),
            'vessels' => $vessels->toArray(),
            'interval' => $this->intervaloMinutos
        ];
    }

    /**
     * Constrói o prompt formatado.
     * 
     * @param array $contexto
     * 
     * @return string
     */
    private function construirPrompt(array $contexto): string
    {
        // Carrega template configurável
        $template = config('ais.analysis.prompt_template', $this->getDefaultPromptTemplate());

        // BLOCO: Substituição de placeholders
        // 
        // Substitui cada placeholder pelo valor correspondente
        // no contexto preparado.
        foreach ($contexto as $key => $value) {
            if (is_string($value)) {
                $template = str_replace('{' . $key . '}', $value, $template);
            }
        }

        // Para placeholders complexos (arrays), formata manualmente
        $template = str_replace('{messages}', $contexto['mensagens'], $template);
        $template = str_replace('{interval}', (string) $contexto['duracao_minutos'], $template);
        $template = str_replace('{message_count}', (string) $contexto['mensagem_count'], $template);
        $template = str_replace('{vessel_count}', (string) $contexto['vessel_count'], $template);
        $template = str_replace('{period_start}', $contexto['periodo_inicio'], $template);
        $template = str_replace('{period_end}', $contexto['periodo_fim'], $template);
        $template = str_replace('{message_types}', json_encode($contexto['tipo_contagem']), $template);

        return $template;
    }

    /**
     * Chama o serviço de LLM.
     * 
     * @param string $prompt
     * 
     * @return array
     */
    private function chamarLLM(string $prompt): array
    {
        $minimaxService = new \App\Services\AI\MinimaxService();
        
        return $minimaxService->analisar($prompt);
    }

    /**
     * Persiste a análise no banco de dados.
     * 
     * @param string $tipoGatilho
     * @param \DateTimeInterface $inicio
     * @param \DateTimeInterface $fim
     * @param Collection $mensagens
     * @param array $resultado
     * 
     * @return AnalysisSummary
     */
    private function persistirAnalise(
        string $tipoGatilho,
        \DateTimeInterface $inicio,
        \DateTimeInterface $fim,
        Collection $mensagens,
        array $resultado
    ): AnalysisSummary {
        return DB::connection('ais')->transaction(function () use (
            $tipoGatilho, $inicio, $fim, $mensagens, $resultado
        ) {
            $analise = AnalysisSummary::create([
                'trigger_type' => $tipoGatilho,
                'interval_minutes' => $this->intervaloMinutos,
                'message_count' => $mensagens->count(),
                'period_start' => $inicio,
                'period_end' => $fim,
                'prompt_sent' => $resultado['dados']['_prompt_used'] ?? 'N/A',
                'raw_response' => $resultado['resposta_bruta'],
                'parsed_response' => $resultado['dados'],
                'events' => $resultado['dados']['eventos'] ?? [],
                'risk_level' => $resultado['dados']['nivel_risco'],
                'executive_summary' => $resultado['dados']['resumo_executivo'],
                'processing_time_ms' => $resultado['tempo_ms'],
                'model_used' => $resultado['modelo_usado'],
                'generated_at' => now(),
            ]);

            // BLOCO: Atualização do cache de vessels
            // 
            // Se a análise contém nomes de navios, atualiza
            // o cache para futuras referências.
            if (!empty($resultado['dados']['eventos'])) {
                $this->atualizarCacheVessels($resultado['dados']['eventos']);
            }

            return $analise;
        });
    }

    /**
     * Dispara eventos após análise completa.
     * 
     * @param AnalysisSummary $analise
     * 
     * @return void
     */
    private function DispararEventos(AnalysisSummary $analise): void
    {
        // BLOCO: Disparo de evento WebSocket
        // 
        // Notifica clientes conectados sobre nova análise.
        event(new \App\Events\AIS\AnalysisCompleted([
            'id' => $analise->id,
            'resumo_executivo' => $analise->executive_summary,
            'nivel_risco' => $analise->risk_level,
            'eventos_count' => count($analise->events ?? []),
            'generated_at' => $analise->generated_at->toIso8601String(),
        ]));
    }

    /**
     * Cria análise quando não há mensagens no período.
     * 
     * @param string $tipoGatilho
     * @param \DateTimeInterface $inicio
     * @param \DateTimeInterface $fim
     * 
     * @return AnalysisSummary
     */
    private function criarAnaliseVazia(
        string $tipoGatilho,
        \DateTimeInterface $inicio,
        \DateTimeInterface $fim
    ): AnalysisSummary {
        return AnalysisSummary::create([
            'trigger_type' => $tipoGatilho,
            'interval_minutes' => $this->intervaloMinutos,
            'message_count' => 0,
            'period_start' => $inicio,
            'period_end' => $fim,
            'prompt_sent' => 'N/A',
            'raw_response' => '{"resultado": "sem_dados"}',
            'parsed_response' => ['resumo_executivo' => 'Nenhuma mensagem recebida no período'],
            'events' => [],
            'risk_level' => 'BAIXO',
            'executive_summary' => 'Nenhuma mensagem AIS recebida no período de análise.',
            'processing_time_ms' => 0,
            'model_used' => 'N/A',
            'generated_at' => now(),
        ]);
    }

    /**
     * Atualiza cache de vessels com nomes da análise.
     * 
     * @param array $eventos
     * 
     * @return void
     */
    private function atualizarCacheVessels(array $eventos): void
    {
        foreach ($eventos as $evento) {
            if (!empty($evento['nome_navio']) && !empty($evento['mmsi'])) {
                Vessel::where('mmsi', $evento['mmsi'])->update([
                    'name' => $evento['nome_navio'],
                    'last_seen_at' => now(),
                ]);
            }
        }
    }

    /**
     * Retorna template de prompt padrão.
     * 
     * @return string
     */
    private function getDefaultPromptTemplate(): string
    {
        // O template completo está definido na seção 4.1
        return ''; // Implementação real usa config
    }
}
```

## 7. RunAnalysis Job

### 7.1 Job Class

```php
<?php

namespace App\Jobs\AIS;

use App\Services\AIS\AnalysisService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Job assíncrono para execução de análise AIS.
 * 
 * Este job é dispatchado pelo AnalysisTriggerService quando
 * os critérios de análise são atingidos (tempo ou batch).
 * 
 * O job executa de forma assíncrona, permitindo que o
 * processamento de mensagens continue sem interrupção.
 * 
 * Características:
 * - Executa em fila dedicada (ais-analysis)
 * - Suporta retry automático em caso de falha
 * - Timeout configurável para jobs longos
 * 
 * @package App\Jobs\AIS
 */
class RunAnalysis implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Número máximo de tentativas.
     * Análise pode falhar temporariamente (API indisponível, etc).
     */
    public int $maxExceptions = 3;

    /**
     * Timeout do job em segundos.
     * Análise completa pode levar até 2 minutos.
     */
    public int $timeout = 180;

    /**
     * Tipo de gatilho que disparou a análise.
     */
    private string $tipoGatilho;

    /**
     * Construtor do job.
     * 
     * @param string $tipoGatilho Tipo do gatilho: 'interval' | 'batch' | 'manual'
     */
    public function __construct(string $tipoGatilho)
    {
        $this->tipoGatilho = $tipoGatilho;
        
        // Configura a fila para este job específico
        $this->onQueue('ais-analysis');
    }

    /**
     * Executa o job.
     * 
     * Este método orquestra a execução da análise:
     * 1. Resolve o serviço de análise
     * 2. Executa a análise para o período atual
     * 3. Loga resultado
     * 4. Em caso de exceção, faz retry
     * 
     * @param AnalysisService $analysisService
     * 
     * @return void
     * 
     * @throws \Exception Se todas as tentativas falharem
     */
    public function handle(AnalysisService $analysisService): void
    {
        Log::info('RunAnalysis Job iniciado', [
            'tipo_gatilho' => $this->tipoGatilho,
            'fila' => $this->queue
        ]);

        try {
            // Executa a análise
            $analise = $analysisService->executarAnalise($this->tipoGatilho);

            Log::info('RunAnalysis Job completado', [
                'analise_id' => $analise->id,
                'nivel_risco' => $analise->risk_level,
                'eventos_count' => count($analise->events ?? []),
                'tempo_ms' => $analise->processing_time_ms
            ]);

        } catch (\Exception $e) {
            Log::error('RunAnalysis Job falhou', [
                'tipo_gatilho' => $this->tipoGatilho,
                'erro' => $e->getMessage(),
                'tentativa' => $this->attempts()
            ]);

            // BLOCO: Decisão de retry
            // 
            // Se ainda há tentativas disponíveis e o erro
            // é temporário (não de programação), faz retry.
            // Erros definitivos (ex: API key inválida) não fazem retry.
            if ($this->shouldRetry($e)) {
                throw $e; // Laravel vai fazer retry automaticamente
            }

            // Log final de erro definitivo
            Log::critical('RunAnalysis Job falhou definitivamente', [
                'tipo_gatilho' => $this->tipoGatilho,
                'erro' => $e->getMessage()
            ]);
            
            // Rethrow para marcar como failed
            throw $e;
        }
    }

    /**
     * Determina se o job deve fazer retry.
     * 
     * @param \Exception $e
     * 
     * @return bool
     */
    private function shouldRetry(\Exception $e): bool
    {
        // BLOCO: Erros que devem fazer retry
        // 
        // Erros temporários de infraestrutura:
        // - Conexão com API falhou
        // - Timeout de rede
        // - Rate limiting
        // - Erro temporário do servidor (5xx)
        $retryableErrors = [
            'Rate limiting',
            'Erro temporário',
            'Timeout',
            'Connection refused',
            'Connection reset',
            'Network is unreachable'
        ];

        foreach ($retryableErrors as $error) {
            if (str_contains($e->getMessage(), $error)) {
                return true;
            }
        }

        // BLOCO: Erros que NÃO devem fazer retry
        // 
        // Erros de configuração ou programação:
        // - API Key inválida
        // - JSON mal formatado
        // - Campos obrigatórios faltando
        $nonRetryableErrors = [
            'API Key',
            'inválido',
            'faltando',
            'não encontrado'
        ];

        foreach ($nonRetryableErrors as $error) {
            if (str_contains($e->getMessage(), $error)) {
                return false;
            }
        }

        // Para erros desconhecidos, faz retry
        return true;
    }

    /**
     * Chamado quando o job falha após todas as tentativas.
     * 
     * @param \Throwable $exception
     * 
     * @return void
     */
    public function failed(\Throwable $exception): void
    {
        Log::error('RunAnalysis Job falhou após todas as tentativas', [
            'tipo_gatilho' => $this->tipoGatilho,
            'tentativas' => $this->attempts(),
            'erro' => $exception->getMessage()
        ]);

        // BLOCO: Notificação de falha crítica
        // 
        // Em ambiente de produção, aqui poderia enviar
        // notificação para Slack, email, etc.
        // Por enquanto, apenas log.
    }

    /**
     * Tags para monitoramento.
     * 
     * @return array
     */
    public function tags(): array
    {
        return [
            'analysis',
            'trigger:' . $this->tipoGatilho
        ];
    }
}
```

## 8. Unit Tests

### 8.1 MinimaxServiceTest

```php
<?php

namespace Tests\Unit\Services\AI;

use Tests\TestCase;
use App\Services\AI\MinimaxService;
use Illuminate\Support\Facades\Http;

/**
 * Testes unitários para MinimaxService.
 * 
 * Estes testes verificam:
 * - Construção correta de requisições
 * - Tratamento de respostas
 * - Parsing de JSON
 * - Tratamento de erros
 * 
 * @package Tests\Unit\Services\AI
 */
class MinimaxServiceTest extends TestCase
{
    private MinimaxService $servico;

    protected function setUp(): void
    {
        parent::setUp();
        $this->servico = new MinimaxService(
            'fake-api-key',
            'minimax-test-model',
            0.3
        );
    }

    /** @test */
    public function deveConstruirRequisicaoCorreta(): void
    {
        // Arrange
        Http::fake([
            '*' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => '{"resumo_executivo": "Teste", "nivel_risco": "BAIXO"}'
                        ]
                    ]
                ]
            ], 200)
        ]);

        // Act
        $resultado = $this->servico->analisar('Prompt de teste');

        // Assert
        $this->assertArrayHasKey('dados', $resultado);
        $this->assertArrayHasKey('tempo_ms', $resultado);
        $this->assertArrayHasKey('modelo_usado', $resultado);
    }

    /** @test */
    public function deveProcessarRespostaJson(): void
    {
        // Arrange
        $respostaJson = json_encode([
            'choices' => [
                [
                    'message' => [
                        'content' => '{"resumo_executivo": "Análise de teste", "nivel_risco": "MEDIO", "eventos": []}'
                    ]
                ]
            ]
        ]);

        Http::fake([
            '*' => Http::response($respostaJson, 200)
        ]);

        // Act
        $resultado = $this->servico->analisar('Teste');

        // Assert
        $this->assertEquals('Análise de teste', $resultado['dados']['resumo_executivo']);
        $this->assertEquals('MEDIO', $resultado['dados']['nivel_risco']);
    }

    /** @test */
    public function deveExtrairJsonDeMarkdown(): void
    {
        // Arrange
        $respostaComMarkdown = json_encode([
            'choices' => [
                [
                    'message' => [
                        'content' => "```json\n{\"resumo\": \"Teste\"}\n```"
                    ]
                ]
            ]
        ]);

        Http::fake([
            '*' => Http::response($respostaComMarkdown, 200)
        ]);

        // Act
        $resultado = $this->servico->analisar('Teste');

        // Assert
        $this->assertEquals('Teste', $resultado['dados']['resumo']);
    }

    /** @test */
    public function deveLancarExcecaoParaRespostaInvalida(): void
    {
        // Arrange
        Http::fake([
            '*' => Http::response('invalid json', 200)
        ]);

        // Assert
        $this->expectException(\InvalidArgumentException::class);
        
        // Act
        $this->servico->analisar('Teste');
    }

    /** @test */
    public function deveValidarNivelRisco(): void
    {
        // Arrange
        $respostaInvalida = json_encode([
            'choices' => [
                [
                    'message' => [
                        'content' => '{"resumo_executivo": "Teste", "nivel_risco": "INVALIDO"}'
                    ]
                ]
            ]
        ]);

        Http::fake([
            '*' => Http::response($respostaInvalida, 200)
        ]);

        // Assert
        $this->expectException(\InvalidArgumentException::class);
        
        // Act
        $this->servico->analisar('Teste');
    }
}
```

---

## 9. Acceptance Criteria

- [ ] Análise é gerada a cada 3 minutos automaticamente
- [ ] Análise é gerada a cada 100 mensagens processadas
- [ ] Prompt inclui contexto geográfico do Porto de Santos
- [ ] Resposta JSON é parseada corretamente
- [ ] Erros de API são tratados com retry
- [ ] Cache de vessels é atualizado para tipos 5 e 24
- [ ] Testes TDD cobrem 90%+ do código
- [ ] WebSocket transmite AnalysisCompleted

---

## 10. Configuration

### 10.1 Environment Variables

```env
# Minimax API
MINIMAX_API_KEY=your_api_key_here
MINIMAX_MODEL=minimax-max-128k
MINIMAX_TEMPERATURE=0.3

# Analysis Settings
AIS_ANALYSIS_INTERVAL=3
AIS_ANALYSIS_BATCH=100
AIS_ANALYSIS_QUEUE=ais-analysis
```

### 10.2 Config File

```php
// config/ais.php

return [
    'analysis' => [
        'interval_minutes' => env('AIS_ANALYSIS_INTERVAL', 3),
        'batch_size' => env('AIS_ANALYSIS_BATCH', 100),
        'queue' => env('AIS_ANALYSIS_QUEUE', 'ais-analysis'),
        'prompt_template' => resource_path('ais/prompt_template.txt'),
    ],
];

// config/services.php

return [
    'minimax' => [
        'api_key' => env('MINIMAX_API_KEY'),
        'model' => env('MINIMAX_MODEL', 'minimax-max-128k'),
        'temperature' => env('MINIMAX_TEMPERATURE', 0.3),
        'timeout' => 60,
        'max_retries' => 3,
    ],
];
```

---

## Related Documents
- SPEC-00: AIS Real-Time Processing System
- SPEC-01: Database Schema & Migrations
- SPEC-04: Receiver & Message Buffer
- SPEC-06: API Endpoints & WebSocket Events
- CODE-STYLE.md: Padrões de Código TDD/PHPDoc