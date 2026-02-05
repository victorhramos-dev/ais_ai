# Plano de Criação de Documentação AIS

## 1. Visão Geral do Plano

Este plano detalha a criação de documentação completa para o sistema AIS Real-Time Processing, incluindo especificações técnicas, guias de desenvolvimento e estrutura de conhecimento para agentes AI.

---

## 2. Entregas Planejadas

### 2.1 SPEC-05: Analysis Engine & LLM Integration
**Arquivo de destino**: `.docs/SPEC-05: Analysis Engine & LLM Integration.md`

**Conteúdo principal**:
- Arquitetura do serviço de análise com Minimax.io
- Template de prompt em português brasileiro
- Estrutura JSON de resposta esperada
- Job RunAnalysis para processamento assíncrono
- Trigger por intervalo (3 min) e batch (100 msgs)
- Cache de dados de navios (tipo 5 e 24)
- Tratamento de erros e fallback
- Testes unitários TDD

### 2.2 SPEC-06: API Endpoints & WebSocket Events
**Arquivo de destino**: `.docs/SPEC-06: API Endpoints & WebSocket Events.md`

**Conteúdo principal**:
- Endpoints REST API (Messages, Vessels, Analysis, Antennas, System)
- Autenticação Laravel Sanctum
- Rate limiting por rota
- WebSocket channels (Reverb)
- Eventos: MessageReceived, AnalysisCompleted, StatusChanged
- DTOs e Resources Laravel
- Paginação e filtros
- Documentação OpenAPI
- Testes de integração

### 2.3 AGENTS.md
**Arquivo de destino**: `.docs/AGENTS.md`

**Conteúdo principal**:
- Estrutura hierárquica do projeto AIS
- Mapa de dependências entre módulos
- Guia de navegação para agentes AI
- Referências cruzadas entre specs
- Padrões de busca e exploração
- Contexto técnico do domínio AIS/NMEA

### 2.4 CODE-STYLE.md
**Arquivo de destino**: `.docs/CODE-STYLE.md`

**Conteúdo principal**:
- PHPDoc completo (PSR-5)
- Comentários em pt-BR obrigatórios (CC > 2)
- Padrões TDD (Arrange-Act-Assert)
- Complexidade ciclomática máxima
- Formatação PSR-12
- Conventional Commits em pt-BR
- Exemplos júnior-friendly

### 2.5 TASKS.md
**Arquivo de destino**: `.docs/TASKS.md`

**Conteúdo principal**:
- Tarefas organizadas por SPEC
- Subtarefas com estimativas
- Dependências entre tasks
- Checklist TDD
- Critérios de aceitação
- Métricas de cobertura esperadas

---

## 3. Especificações Técnicas Detalhadas

### 3.1 SPEC-05: Analysis Engine & LLM Integration

#### 3.1.1 Arquitetura do Serviço de Análise

```
┌─────────────────────────────────────────────────────────────────┐
│                    AnalysisService (PHP)                          │
│  ┌─────────────────────────────────────────────────────────────┐ │
│  │                    Prompt Builder                            │ │
│  │  - Template configurável                                     │ │
│  │  - Contexto geográfico (Porto de Santos)                    │ │
│  │  - Dados agregados (estatísticas do período)                │ │
│  └─────────────────────────────────────────────────────────────┘ │
│                              │                                    │
│                              ▼                                    │
│  ┌─────────────────────────────────────────────────────────────┐ │
│  │                 MinimaxService (AI)                         │ │
│  │  - Chamada HTTP para API Minimax                            │ │
│  │  - Tratamento de rate limiting                              │ │
│  │  - Fallback e retry automático                              │ │
│  │  - Parsing da resposta JSON                                 │ │
│  └─────────────────────────────────────────────────────────────┘ │
│                              │                                    │
│                              ▼                                    │
│  ┌─────────────────────────────────────────────────────────────┐ │
│  │                  AnalysisRepository                         │ │
│  │  - Persistência no PostgreSQL                               │ │
│  │  - Geração de eventos                                      │ │
│  │  - Cache de navios                                         │ │
│  └─────────────────────────────────────────────────────────────┘ │
└─────────────────────────────────────────────────────────────────┘
```

#### 3.1.2 Template de Prompt

```php
/**
 * Template de prompt para análise de tráfego marítimo.
 * 
 * O prompt é estruturado para extrair informações relevantes
 * do contexto do Porto de Santos.
 * 
 * @config prompt_template
 */
return <<<'PROMPT'
Você é um analista de tráfego marítimo especializado no Porto de Santos.

## CONTEXTO GEOGRÁFICO
- Canal de Santos: entrada entre -24.0050 e -23.9850 latitude
- Área de fundeio: raio de 5km do ponto -24.0200, -46.3100
- Berços principais: Terminal 1 a Terminal 35

## MENSAGENS AIS (últimos {interval} minutos)
{messages}

## TAREFAS DE ANÁLISE

Analise e identifique:
1. EVENTOS DE NAVEGAÇÃO (prioridade alta)
2. PADRÕES DE COMPORTAMENTO
3. SITUAÇÕES DE ATENÇÃO

## FORMATO DE RESPOSTA (JSON)
```json
{
  "resumo_executivo": "string",
  "eventos": [{"timestamp": "ISO8601", "mmsi": "string", "tipo": "string", "descricao": "string"}],
  "nivel_risco": "BAIXO|MEDIO|ALTO|CRITICO"
}
```
PROMPT;
```

#### 3.1.3 Estrutura JSON de Resposta

```json
{
  "resumo_executivo": "Tráfego moderado no Canal de Santos. MSC MARINA em manobra de aproximação ao T-23.",
  "eventos": [
    {
      "timestamp": "2024-01-15T14:32:00Z",
      "mmsi": "538006540",
      "nome_navio": "MSC MARINA",
      "tipo_evento": "MANOBRA",
      "descricao": "MSC MARINA reduziu velocidade para 4 nós e iniciou curva de aproximação ao Terminal 23",
      "dados": {
        "posicao": {"lat": -23.9542, "lon": -46.3089},
        "velocidade": 4.2,
        "rumo": 275
      }
    }
  ],
  "nivel_risco": "BAIXO",
  "alertas": []
}
```

#### 3.1.4 MinimaxService

```php
<?php

namespace App\Services\AI;

/**
 * Serviço de integração com API Minimax.io.
 * 
 * Este serviço gerencia todas as comunicações com o modelo de IA,
 * incluindo:
 * - Construção do prompt
 * - Chamada HTTP para a API
 * - Tratamento de erros
 * - Parsing da resposta JSON
 * - Cache e rate limiting
 * 
 * @package App\Services\AI
 */
class MinimaxService
{
    /**
     * URL da API Minimax.
     */
    private const API_URL = 'https://api.minimax.io/v1/text/chatcompletion_v2';

    /**
     * Timeout em segundos para requisições HTTP.
     */
    private const TIMEOUT = 30;

    /**
     * Número máximo de tentativas em caso de falha.
     */
    private const MAX_RETRIES = 3;

    /**
     * API Key do Minimax.
     */
    private string $apiKey;

    /**
     * Modelo selecionado para análise.
     */
    private string $model;

    /**
     * Construtor do serviço.
     * 
     * @param string $apiKey Chave da API Minimax
     * @param string $model Modelo a ser utilizado
     */
    public function __construct(
        string $apiKey,
        string $model = 'minimax-max-128k'
    ) {
        $this->apiKey = $apiKey;
        $this->model = $model;
    }

    /**
     * Envia prompt para análise e retorna resposta processada.
     * 
     * Este método implementa retry automático com backoff exponencial
     * para lidar com falhas temporárias de rede ou rate limiting.
     * 
     * @param string $prompt Prompt formatado para análise
     * 
     * @return array{dados: array, resposta_bruta: string, tempo_ms: int}
     * 
     * @throws \RuntimeException Se todas as tentativas falharem
     * 
     * @example
     * ```php
     * $servico = new MinimaxService($apiKey);
     * $resultado = $servico->analisar($prompt);
     * 
     * echo $resultado['dados']['resumo_executivo'];
     * ```
     */
    public function analisar(string $prompt): array
    {
        $tempoInicio = microtime(true);
        $tentativa = 0;
        $ultimoErro = null;

        // BLOCO: Retry com backoff exponencial
        // 
        // Este loop implementa retry automático para lidar com:
        // - Falhas de rede temporárias
        // - Rate limiting (429 Too Many Requests)
        // - Erros temporários do servidor (5xx)
        // 
        // Estratégia de backoff:
        // - Tentativa 1: imediato
        // - Tentativa 2: 1 segundo
        // - Tentativa 3: 2 segundos
        // - Tentativa 4: 4 segundos
        while ($tentativa < self::MAX_RETRIES) {
            try {
                // Executa a chamada HTTP
                $resposta = $this->enviarRequisicao($prompt);
                
                // Processa e valida resposta
                $dados = $this->processarResposta($resposta);
                
                // Calcula tempo de processamento
                $tempoMs = (int) ((microtime(true) - $tempoInicio) * 1000);
                
                return [
                    'dados' => $dados,
                    'resposta_bruta' => $resposta,
                    'tempo_ms' => $tempoMs
                ];

            } catch (\Exception $e) {
                $ultimoErro = $e;
                $tentativa++;
                
                // BLOCO: Cálculo do delay com backoff exponencial
                // 
                // Delay = 2^($tentativa - 1) segundos
                // Ex: 1s, 2s, 4s para 3 tentativas
                // Limita delay máximo a 10 segundos
                if ($tentativa < self::MAX_RETRIES) {
                    $delay = min(pow(2, $tentativa - 1), 10);
                    
                    Log::warning("Tentativa {$tentativa} falhou. Retry em {$delay}s", [
                        'erro' => $e->getMessage()
                    ]);
                    
                    sleep($delay);
                }
            }
        }

        // Todas as tentativas falharam
        throw new \RuntimeException(
            "Falha após " . self::MAX_RETRIES . " tentativas: " . $ultimoErro->getMessage(),
            0,
            $ultimoErro
        );
    }

    /**
     * Envia requisição HTTP para a API Minimax.
     * 
     * @param string $prompt Prompt formatado
     * 
     * @return string Resposta JSON bruta
     * 
     * @throws \RuntimeException Em caso de erro HTTP
     */
    private function enviarRequisicao(string $prompt): string
    {
        $payload = [
            'model' => $this->model,
            'messages' => [
                [
                    'role' => 'system',
                    'content' => 'Você é um analista de tráfego marítimo.'
                ],
                [
                    'role' => 'user',
                    'content' => $prompt
                ]
            ],
            'temperature' => 0.3,
            'max_tokens' => 2048
        ];

        $ch = curl_init(self::API_URL);
        
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $this->apiKey,
                'Content-Type: application/json',
                'Accept: application/json'
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => 10
        ]);

        $resposta = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $erro = curl_error($ch);
        
        curl_close($ch);

        // BLOCO: Tratamento de códigos HTTP
        // 
        // Códigos de erro comuns:
        // - 400: Request inválida (problema no prompt)
        // - 401: API Key inválida
        // - 429: Rate limiting
        // - 500+: Erro interno do servidor
        if ($erro) {
            throw new \RuntimeException("Erro de conexão: {$erro}");
        }

        if ($httpCode === 401) {
            throw new \RuntimeException("API Key inválida");
        }

        if ($httpCode === 429) {
            // Rate limiting - lança exceção para retry
            throw new \RuntimeException("Rate limiting atingido");
        }

        if ($httpCode >= 500) {
            throw new \RuntimeException("Erro do servidor: HTTP {$httpCode}");
        }

        if ($httpCode !== 200) {
            throw new \RuntimeException("Erro HTTP: {$httpCode}");
        }

        return $resposta;
    }

    /**
     * Processa e valida resposta JSON da API.
     * 
     * @param string $resposta JSON bruto da API
     * 
     * @return array Dados processados
     * 
     * @throws \InvalidArgumentException Se resposta for inválida
     */
    private function processarResposta(string $resposta): array
    {
        $dados = json_decode($resposta, true);
        
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \InvalidArgumentException(
                "JSON inválido: " . json_last_error_msg()
            );
        }

        // BLOCO: Extração do conteúdo da resposta
        // 
        // A estrutura da resposta do Minimax segue formato padrão:
        // {
        //   "choices": [{ "message": { "content": "..." } }]
        // }
        // 
        // Precisamos extrair o content e fazer parse do JSON interno
        if (!isset($dados['choices'][0]['message']['content'])) {
            throw new \InvalidArgumentException(
                "Estrutura de resposta inválida"
            );
        }

        $conteudo = $dados['choices'][0]['message']['content'];

        // BLOCO: Extração do JSON da resposta
        // 
        // O conteúdo pode vir como:
        // 1. JSON puro: {"resumo_executivo": "..."}
        // 2. JSON dentro de markdown: ```json {...} ```
        // 3. Texto com JSON: "Aqui está a análise: {...}"
        // 
        // Precisamos extrair apenas o JSON válido
        $jsonContent = $this->extrairJson($conteudo);
        
        $parsed = json_decode($jsonContent, true);
        
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \InvalidArgumentException(
                "JSON interno inválido: " . json_last_error_msg()
            );
        }

        // Valida campos obrigatórios
        $this->validarEstruturaResposta($parsed);

        return $parsed;
    }

    /**
     * Extrai JSON de string potencialmente cercada por markdown.
     * 
     * @param string $conteudo Conteúdo potencialmente com JSON
     * 
     * @return string JSON extraído
     */
    private function extrairJson(string $conteudo): string
    {
        // BLOCO: Detecção de JSON em markdown
        // 
        // Procura por blocos:
        // ```json
        // {...}
        // ```
        // 
        // Se encontrar, extrai apenas o conteúdo do bloco
        if (preg_match('/```json\s*\n?(.*?)\n?\s*```/s', $conteudo, $matches)) {
            return trim($matches[1]);
        }

        // BLOCO: Procura por objeto JSON no texto
        // 
        // Se não achou markdown, procura por { até } correspondentes
        // Útil quando a IA responde com texto adicional
        if (preg_match('/\{[^{}]*(?:\{[^{}]*\}[^{}]*)*\}/s', $conteudo, $matches)) {
            return trim($matches[0]);
        }

        // Retorna original se não encontrar padrão
        return $conteudo;
    }

    /**
     * Valida estrutura mínima da resposta.
     * 
     * @param array $resposta Resposta parseada
     * 
     * @throws \InvalidArgumentException Se campos obrigatórios faltarem
     */
    private function validarEstruturaResposta(array $resposta): void
    {
        $camposObrigatorios = ['resumo_executivo', 'nivel_risco'];
        
        foreach ($camposObrigatorios as $campo) {
            if (!isset($resposta[$campo])) {
                throw new \InvalidArgumentException(
                    "Campo obrigatório faltando: {$campo}"
                );
            }
        }

        // BLOCO: Validação de nível de risco
        // 
        // Garante que nivel_risco seja um dos valores esperados
        // Isso evita respostas mal formatadas da IA
        $niveisValidos = ['BAIXO', 'MEDIO', 'ALTO', 'CRITICO'];
        
        if (!in_array($resposta['nivel_risco'], $niveisValidos, true)) {
            throw new \InvalidArgumentException(
                "Nível de risco inválido: {$resposta['nivel_risco']}"
            );
        }
    }
}
```

---

### 3.2 SPEC-06: API Endpoints & WebSocket Events

#### 3.2.1 Endpoints REST API

| Método | Endpoint | Descrição |
|--------|----------|-----------|
| GET | /api/v1/messages | Lista mensagens com filtros |
| GET | /api/v1/messages/{id} | Detalhes de uma mensagem |
| GET | /api/v1/vessels | Lista vessels |
| GET | /api/v1/vessels/{mmsi} | Detalhes de um vessel |
| GET | /api/v1/analysis | Lista análises |
| GET | /api/v1/analysis/{id} | Detalhes de uma análise |
| GET | /api/v1/antennas | Lista antenas |
| GET | /api/v1/antennas/{id} | Detalhes de uma antena |
| GET | /api/v1/stats | Estatísticas em tempo real |

#### 3.2.2 MessageController

```php
<?php

namespace App\Http\Controllers\API\AIS;

use App\Http\Controllers\Controller;
use App\Http\Resources\AIS\MessageResource;
use App\Models\AISMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Controller para operações com mensagens AIS.
 * 
 * Este controller expõe endpoints REST para consulta de mensagens
 * AIS armazenadas no banco de dados, com suporte a:
 * - Filtros por MMSI, tipo, data
 * - Paginação
 * - Ordenação
 * 
 * @package App\Http\Controllers\API\AIS
 */
class MessageController extends Controller
{
    /**
     * Lista mensagens com filtros e paginação.
     * 
     * Este método implementa a listagem paginada de mensagens AIS
     * com suporte a diversos filtros opcionais para refinamento
     * de busca.
     * 
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\Resources\Json\AnonymousResourceCollection
     * 
     * @query_param mmsi string Filtro por MMSI do navio
     * @query_param tipo int Filtro por tipo de mensagem (1-27)
     * @query_param data_inicio string Data inicial (ISO8601)
     * @query_param data_fim string Data final (ISO8601)
     * @query_param pagina int Número da página (padrão: 1)
     * @query_param limite int Itens por página (padrão: 50, max: 100)
     * 
     * @response 200 [{"id": 123, "mmsi": "227006760", "tipo": 1, ...}]
     * @response 400 {"erro": "Parâmetros inválidos"}
     * 
     * @example
     * ```bash
     * # Listar mensagens do navio específico
     * curl "https://api.ais.local/api/v1/messages?mmsi=227006760"
     * 
     * # Listar mensagens de tipo específico em período
     * curl "https://api.ais.local/api/v1/messages?tipo=5&data_inicio=2024-01-15T00:00:00Z"
     * ```
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        // BLOCO: Validação de parâmetros de query
        // 
        // Os filtros são opcionais mas, quando fornecidos,
        // devem ser validados para evitar SQL injection
        // e garantir resultados consistentes.
        $validated = $request->validate([
            'mmsi' => ['sometimes', 'string', 'size:9', 'regex:/^[0-9]{9}$/'],
            'tipo' => ['sometimes', 'integer', 'min:1', 'max:27'],
            'data_inicio' => ['sometimes', 'date', 'before_or_equal:data_fim'],
            'data_fim' => ['sometimes', 'date', 'after_or_equal:data_inicio'],
            'pagina' => ['sometimes', 'integer', 'min:1'],
            'limite' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        // BLOCO: Construção da query com filtros
        // 
        // A query é construída dinamicamente baseada nos filtros
        // presentes. Cada filtro é aplicado apenas se fornecido,
        // permitindo busca flexível sem complexidade excessiva.
        $query = AISMessage::query();

        // Aplica filtros opcionais
        if ($request->has('mmsi')) {
            $query->where('mmsi', $request->mmsi);
        }

        if ($request->has('tipo')) {
            $query->where('message_type', $request->tipo);
        }

        if ($request->has('data_inicio')) {
            $query->where('received_at', '>=', $request->data_inicio);
        }

        if ($request->has('data_fim')) {
            $query->where('received_at', '<=', $request->data_fim);
        }

        // Ordena por data de recebimento (mais recentes primeiro)
        $query->orderBy('received_at', 'desc');

        // Paginação
        $limite = min($request->get('limite', 50), 100);
        $pagina = $request->get('pagina', 1);

        $mensagens = $query->paginate($limite, ['*'], 'pagina', $pagina);

        return MessageResource::collection($mensagens);
    }

    /**
     * Exibe detalhes de uma mensagem específica.
     * 
     * @param string $id ID da mensagem
     * 
     * @return MessageResource
     * 
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException
     * 
     * @response 200 {"id": 123, "mmsi": "227006760", "payload": {...}}
     * @response 404 {"erro": "Mensagem não encontrada"}
     */
    public function show(string $id): MessageResource
    {
        $mensagem = AISMessage::findOrFail($id);
        
        return new MessageResource($mensagem);
    }
}
```

#### 3.2.3 WebSocket Events

```php
<?php

namespace App\Events\AIS;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Evento emitido quando nova análise é completada.
 * 
 * Este evento é disparado pelo job RunAnalysis após a conclusão
 * do processamento da análise pelo LLM. Permite atualização
 * em tempo real do dashboard.
 * 
 * @package App\Events\AIS
 */
class AnalysisCompleted implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * ID da análise completada.
     */
    public string $analysisId;

    /**
     * Resumo executivo da análise.
     */
    public string $resumoExecutivo;

    /**
     * Nível de risco identificado.
     */
    public string $nivelRisco;

    /**
     * Número de eventos extraídos.
     */
    public int $eventosCount;

    /**
     * Timestamp de geração da análise.
     */
    public string $generatedAt;

    /**
     * Criar novo evento.
     * 
     * @param array $analysisData Dados da análise
     */
    public function __construct(array $analysisData)
    {
        $this->analysisId = $analysisData['id'];
        $this->resumoExecutivo = $analysisData['resumo_executivo'];
        $this->nivelRisco = $analysisData['nivel_risco'];
        $this->eventosCount = count($analysisData['eventos'] ?? []);
        $this->generatedAt = $analysisData['generated_at'];
    }

    /**
     * Canais onde o evento será transmitido.
     * 
     * O canal 'ais-analysis' é dedicado para eventos de análise,
     * permitindo que clientes se inscrevam apenas neste canal
     * para atualizações relacionadas a análises.
     * 
     * @return \Illuminate\Broadcasting\Channel[]
     */
    public function broadcastOn(): array
    {
        return [
            new Channel('ais-analysis'),
        ];
    }

    /**
     * Nome do evento para o cliente.
     * 
     * @return string
     */
    public function broadcastAs(): string
    {
        return 'analysis.completed';
    }

    /**
     * Dados adicionais para o cliente.
     * 
     * @return array
     */
    public function broadcastWith(): array
    {
        return [
            'analysis_id' => $this->analysisId,
            'resumo_executivo' => $this->resumoExecutivo,
            'nivel_risco' => $this->nivelRisco,
            'eventos_count' => $this->eventosCount,
            'generated_at' => $this->generatedAt,
        ];
    }
}
```

---

## 4. Estrutura de Tarefas

### 4.1 Tarefas SPEC-05

| ID | Descrição | Estimativa | Dependência |
|----|-----------|------------|-------------|
| T5-01 | Criar MinimaxService | 4h | - |
| T5-02 | Criar AnalysisService | 4h | T5-01 |
| T5-03 | Criar PromptBuilder | 2h | - |
| T5-04 | Criar RunAnalysis Job | 4h | T5-02 |
| T5-05 | Criar AnalysisRepository | 2h | SPEC-01 |
| T5-06 | Configurar triggers (intervalo/batch) | 2h | T5-04 |
| T5-07 | Implementar cache de vessels | 2h | SPEC-01 |
| T5-08 | Criar testes unitários TDD | 8h | T5-01 a T5-07 |
| T5-09 | Documentar API service | 2h | T5-01 |

### 4.2 Tarefas SPEC-06

| ID | Descrição | Estimativa | Dependência |
|----|-----------|------------|-------------|
| T6-01 | Criar MessageController | 4h | SPEC-01 |
| T6-02 | Criar VesselController | 2h | SPEC-01 |
| T6-03 | Criar AnalysisController | 2h | T5-05 |
| T6-04 | Criar AntennaController | 2h | SPEC-01 |
| T6-05 | Criar Resources/DTOs | 4h | T6-01 a T6-04 |
| T6-06 | Configurar autenticação Sanctum | 2h | - |
| T6-07 | Configurar rate limiting | 2h | - |
| T6-08 | Implementar WebSocket events | 4h | - |
| T6-09 | Criar testes de integração | 8h | T6-01 a T6-08 |
| T6-10 | Documentar OpenAPI | 4h | T6-01 a T6-05 |

---

## 5. Critérios de Aceitação

### 5.1 SPEC-05
- [ ] Análise é gerada a cada 3 minutos automaticamente
- [ ] Análise é gerada a cada 100 mensagens processadas
- [ ] Prompt inclui contexto geográfico do Porto de Santos
- [ ] Resposta JSON é parseada corretamente
- [ ] Erros de API são tratados com retry
- [ ] Cache de vessels é atualizado para tipos 5 e 24
- [ ] Testes TDD cobrem 90%+ do código

### 5.2 SPEC-06
- [ ] API retorna dados paginados corretamente
- [ ] Filtros funcionam como especificado
- [ ] Autenticação nega acesso não autorizado
- [ ] Rate limiting protege endpoints
- [ ] WebSocket transmite eventos em tempo real
- [ ] Testes de integração passam 100%
- [ ] Documentação OpenAPI está completa

---

## 6. Complexidade e Riscos

### 6.1 Riscos Identificados
- **Alta**: Integração com API externa (Minimax) pode falhar
- **Média**: Parsing de JSON da IA pode ser instável
- **Baixa**: Endpoints REST são diretos

### 6.2 Mitigações
- Retry automático com backoff exponencial
- Validação estrita de respostas
- Fallback para análise simplificada
- Monitoramento e alertas

---

## 7. Próximos Passos

1. Executar `/start-work` para criar os arquivos
2. Criar arquivos SPEC-05 e SPEC-60
3. Criar AGENTS.md, CODE-STYLE.md, TASKS.md
4. Revisar documentos gerados
5. Aprovar para início da implementação