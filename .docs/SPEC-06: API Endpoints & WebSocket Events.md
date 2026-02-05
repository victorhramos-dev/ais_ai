# SPEC-06: API Endpoints & WebSocket Events

## Document Metadata
- **Version**: 1.0.0
- **Status**: DRAFT
- **Depends On**: SPEC-00, SPEC-01, SPEC-05
- **Last Updated**: 2024-01-15

---

## 1. Overview

API RESTful completa para consulta e gestão do sistema AIS, incluindo endpoints para mensagens, embarcações, análises e antenas. Suporta autenticação via Laravel Sanctum, rate limiting e transmissão de eventos em tempo real via WebSocket usando Laravel Reverb.

## 2. API Architecture

```
┌─────────────────────────────────────────────────────────────────────────────┐
│                           API GATEWAY (Laravel)                              │
│  ┌─────────────────────┐    ┌─────────────────────┐    ┌─────────────────┐ │
│  │   Authentication    │    │   Rate Limiting    │    │   Validation    │ │
│  │   (Sanctum)        │    │   (Throttle)      │    │   (Form Req)   │ │
│  └─────────────────────┘    └─────────────────────┘    └─────────────────┘ │
└─────────────────────────────────────────────────────────────────────────────┘
                                   │
                                   ▼
┌─────────────────────────────────────────────────────────────────────────────┐
│                            CONTROLLERS                                        │
│  ┌─────────────┐  ┌─────────────┐  ┌─────────────┐  ┌─────────────────┐ │
│  │  Messages   │  │  Vessels    │  │  Analysis   │  │    Antennas     │ │
│  │ Controller  │  │  Controller │  │  Controller │  │    Controller    │ │
│  └─────────────┘  └─────────────┘  └─────────────┘  └─────────────────┘ │
└─────────────────────────────────────────────────────────────────────────────┘
                                   │
                                   ▼
┌─────────────────────────────────────────────────────────────────────────────┐
│                            RESOURCES/DTOs                                     │
│  ┌─────────────┐  ┌─────────────┐  ┌─────────────┐  ┌─────────────────┐ │
│  │ Message     │  │  Vessel     │  │  Analysis   │  │    Antenna      │ │
│  │ Resource    │  │  Resource   │  │  Resource   │  │    Resource     │ │
│  └─────────────┘  └─────────────┘  └─────────────┘  └─────────────────┘ │
└─────────────────────────────────────────────────────────────────────────────┘
                                   │
                                   ▼
┌─────────────────────────────────────────────────────────────────────────────┐
│                          WEBSOCKET (Reverb)                                  │
│  ┌─────────────────────┐    ┌─────────────────────┐                      │
│  │   Channel: ais-     │    │   Channel: ais-     │                      │
│  │   messages          │    │   analysis          │                      │
│  └─────────────────────┘    └─────────────────────┘                      │
└─────────────────────────────────────────────────────────────────────────────┘
```

## 3. API Endpoints

### 3.1 Messages API

| Método | Endpoint | Descrição |
|--------|----------|-----------|
| GET | `/api/v1/messages` | Lista mensagens com filtros |
| GET | `/api/v1/messages/{id}` | Detalhes de uma mensagem |
| GET | `/api/v1/messages/stats` | Estatísticas de mensagens |

#### 3.1.1 MessageController

```php
<?php

namespace App\Http\Controllers\API\AIS;

use App\Http\Controllers\Controller;
use App\Http\Resources\AIS\MessageResource;
use App\Models\AISMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Controller REST para operações com mensagens AIS.
 * 
 * Este controller expõe endpoints para consulta de mensagens AIS
 * armazenadas no banco de dados, com suporte a:
 * - Filtros por MMSI, tipo, data, posição
 * - Paginação eficiente
 * - Ordenação dinâmica
 * - Agregações estatísticas
 * 
 * A API foi projetada para consumo por:
 * - Dashboard operacional
 * - Aplicativos móveis de operadores
 * - Sistemas externos de integração
 * 
 * @package App\Http\Controllers\API\AIS
 */
class MessageController extends Controller
{
    /**
     * Lista mensagens AIS com filtros e paginação.
     * 
     * Este endpoint é a principal forma de consulta de mensagens.
     * Suporta diversos filtros que podem ser combinados.
     * 
     * A paginação usa cursor-based para melhor performance
     * com grandes volumes de dados.
     * 
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\Resources\Json\AnonymousResourceCollection
     * 
     * @query_param mmsi string Filtro por MMSI (9 dígitos)
     * @query_param tipos array Filtro por tipos de mensagem (ex: 1,2,3,5)
     * @query_param data_inicio string Data inicial (ISO8601)
     * @query_param data_fim string Data final (ISO8601)
     * @query_param lat_min float Latitude mínima
     * @query_param lat_max float Latitude máxima
     * @query_param lon_min float Longitude mínima
     * @query_param lon_max float Longitude máxima
     * @query_param pagina int Página atual (padrão: 1)
     * @query_param por_pagina int Itens por página (padrão: 50, máx: 100)
     * @query_param ordenar string Campo de ordenação (padrão: received_at)
     * @query_param direcao string Direção: asc|desc (padrão: desc)
     * 
     * @response 200 {"data": [...], "meta": {...}}
     * @response 400 {"erro": "Parâmetros inválidos"}
     * @response 401 {"erro": "Não autorizado"}
     * 
     * @example
     * ```bash
     * # Listar mensagens de um navio específico
     * curl "https://api.ais.local/api/v1/messages?mmsi=227006760"
     * 
     * # Listar mensagens de tipo 5 (dados estáticos)
     * curl "https://api.ais.local/api/v1/messages?tipos[]=5"
     * 
     * # Listar mensagens em área geográfica
     * curl "https://api.ais.local/api/v1/messages?lat_min=-24.0&lat_max=-23.9&lon_min=-46.4&lon_max=-46.3"
     * ```
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        // BLOCO: Validação de parâmetros de query
        // 
        // Os filtros são opcionais mas, quando fornecidos,
        // devem ser validados para evitar:
        // - SQL injection (usar bindings)
        // - Resultados inconsistentes (validação de tipos)
        // - Performance degradada (índices corretos)
        $validated = $request->validate([
            'mmsi' => ['sometimes', 'string', 'size:9', 'regex:/^[0-9]{9}$/'],
            'tipos' => ['sometimes', 'array'],
            'tipos.*' => ['integer', 'min:1', 'max:27'],
            'data_inicio' => ['sometimes', 'date', 'before_or_equal:data_fim'],
            'data_fim' => ['sometimes', 'date', 'after_or_equal:data_inicio'],
            'lat_min' => ['sometimes', 'numeric', 'min:-90', 'max:90'],
            'lat_max' => ['sometimes', 'numeric', 'min:-90', 'max:90'],
            'lon_min' => ['sometimes', 'numeric', 'min:-180', 'max:180'],
            'lon_max' => ['sometimes', 'numeric', 'min:-180', 'max:180'],
            'pagina' => ['sometimes', 'integer', 'min:1'],
            'por_pagina' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'ordenar' => ['sometimes', 'string', 'in:received_at,mmsi,message_type'],
            'direcao' => ['sometimes', 'string', 'in:asc,desc'],
        ]);

        // BLOCO: Construção da query com filtros
        // 
        // A query é construída dinamicamente baseada nos filtros
        // presentes no request. Cada filtro é opcional e
        // aplica-se apenas se fornecido.
        // 
        // A query usa índices existentes para performance:
        // - idx_ais_messages_mmsi para filtro por MMSI
        // - idx_ais_messages_type para filtro por tipo
        // - idx_ais_messages_received para ordenação por data
        // - idx_ais_messages_position para filtro geográfico
        $query = AISMessage::query();

        // BLOCO: Aplicação de filtros opcionais
        // 
        // Cada filtro é aplicado individualmente,
        // permitindo combinações flexíveis.
        // Os bindings previnem SQL injection.
        
        // Filtro por MMSI
        if ($request->has('mmsi')) {
            $query->where('mmsi', $request->mmsi);
        }

        // Filtro por tipos de mensagem
        if ($request->has('tipos')) {
            $query->whereIn('message_type', $request->tipos);
        }

        // Filtro por período
        if ($request->has('data_inicio')) {
            $query->where('received_at', '>=', $request->data_inicio);
        }

        if ($request->has('data_fim')) {
            $query->where('received_at', '<=', $request->data_fim);
        }

        // Filtro geográfico (bounding box)
        // Útil para mostrar mensagens em uma área específica
        if ($request->has('lat_min') && $request->has('lat_max')) {
            $query->whereBetween('latitude', [$request->lat_min, $request->lat_max]);
        }

        if ($request->has('lon_min') && $request->has('lon_max')) {
            $query->whereBetween('longitude', [$request->lon_min, $request->lon_max]);
        }

        // BLOCO: Configuração de ordenação
        // 
        // Usa campos indexados para performance.
        // Padrão: received_at DESC (mais recentes primeiro).
        $ordenar = $request->get('ordenar', 'received_at');
        $direcao = $request->get('direcao', 'desc');
        $query->orderBy($ordenar, $direcao);

        // BLOCO: Paginação
        // 
        // Limitaitems por página para evitar queries pesadas.
        // Máximo de 100 itens por página.
        $porPagina = min($request->get('por_pagina', 50), 100);
        $pagina = $request->get('pagina', 1);

        $mensagens = $query->paginate($porPagina, ['*'], 'pagina', $pagina);

        // Retorna Resource formatado
        return MessageResource::collection($mensagens);
    }

    /**
     * Exibe detalhes de uma mensagem específica.
     * 
     * @param string $id ID da mensagem
     * @param \Illuminate\Http\Request $request
     * 
     * @return MessageResource
     * 
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException
     * 
     * @response 200 {"data": {"id": 123, "mmsi": "227006760", ...}}
     * @response 404 {"erro": "Mensagem não encontrada"}
     */
    public function show(string $id, Request $request): MessageResource
    {
        // BLOCO: Busca com eager loading
        // 
        // Carrega relacionamentos quando presentes.
        // Útil para incluir dados da antenna na resposta.
        $mensagem = AISMessage::with(['antenna'])
            ->findOrFail($id);

        return new MessageResource($mensagem);
    }

    /**
     * Retorna estatísticas agregadas de mensagens.
     * 
     * @param \Illuminate\Http\Request $request
     * @return JsonResponse
     * 
     * @query_param periodo string Período: 'today'|'week'|'month' (padrão: today)
     * 
     * @response 200 {"total": 1234, "por_tipo": {...}, "por_hora": {...}}
     */
    public function statistics(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'periodo' => ['sometimes', 'string', 'in:today,week,month']
        ]);

        $periodo = $request->get('periodo', 'today');

        // BLOCO: Definição do período
        // 
        // Calcula data inicial baseada no período solicitado.
        // Usar datas no fuso horário local (America/Sao_Paulo).
        $inicio = match ($periodo) {
            'today' => now()->startOfDay(),
            'week' => now()->startOfWeek(),
            'month' => now()->startOfMonth(),
            default => now()->startOfDay()
        };

        // BLOCO: Consulta agregada
        // 
        // Usa DB::raw para aggregações eficientes.
        // Evita loop PHP para grandes volumes.
        $estatisticas = DB::connection('ais')
            ->table('ais_messages')
            ->select([
                DB::raw('COUNT(*) as total'),
                DB::raw('COUNT(DISTINCT mmsi) as navios_unicos'),
                DB::raw('COUNT(CASE WHEN message_type IN (1,2,3,18,19) THEN 1 END) as posicoes'),
                DB::raw('COUNT(CASE WHEN message_type IN (5,24) THEN 1 END) as dados_estaticos'),
            ])
            ->where('received_at', '>=', $inicio)
            ->first();

        // BLOCO: Contagem por tipo
        // 
        // Agrupa mensagens por tipo para análise de distribuição.
        $porTipo = DB::connection('ais')
            ->table('ais_messages')
            ->select([
                DB::raw('message_type as tipo'),
                DB::raw('COUNT(*) as quantidade')
            ])
            ->where('received_at', '>=', $inicio)
            ->groupBy('message_type')
            ->orderBy('tipo')
            ->get();

        return response()->json([
            'periodo' => $periodo,
            'inicio' => $inicio->toIso8601String(),
            'total' => $estatisticas->total,
            'navios_unicos' => $estatisticas->navios_unicos,
            'posicoes' => $estatisticas->posicoes,
            'dados_estaticos' => $estatisticas->dados_estaticos,
            'por_tipo' => $porTipo->keyBy('tipo')->map(fn($t) => $t->quantidade),
            'gerado_em' => now()->toIso8601String()
        ]);
    }
}
```

### 3.2 Vessels API

| Método | Endpoint | Descrição |
|--------|----------|-----------|
| GET | `/api/v1/vessels` | Lista embarcações |
| GET | `/api/v1/vessels/{mmsi}` | Detalhes de uma embarcação |
| GET | `/api/v1/vessels/{mmsi}/positions` | Histórico de posições |
| GET | `/api/v1/vessels/search` | Busca por nome |

#### 3.2.1 VesselController

```php
<?php

namespace App\Http\Controllers\API\AIS;

use App\Http\Resources\AIS\VesselResource;
use App\Models\Vessel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Controller REST para operações com embarcações (vessels).
 * 
 * Este controller gerencia consultas de informações de embarcações
 * incluindo dados estáticos, posições e histórico.
 * 
 * Principais funcionalidades:
 * - Listagem de vessels conhecidos
 * - Detalhes de vessel específico por MMSI
 * - Histórico de posições
 * - Busca por nome do navio
 * 
 * @package App\Http\Controllers\API\AIS
 */
class VesselController extends Controller
{
    /**
     * Lista todas as embarcações conhecidas.
     * 
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\Resources\Json\AnonymousResourceCollection
     * 
     * @query_param ativos boolean Apenas navios ativos (vista nas últimas 24h)
     * @query_param tipo int Filtro por tipo de navio (código AIS)
     * @query_param pagina int Página atual
     * @query_param por_pagina int Itens por página (padrão: 50)
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'ativos' => ['sometimes', 'boolean'],
            'tipo' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'pagina' => ['sometimes', 'integer', 'min:1'],
            'por_pagina' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Vessel::query();

        // Filtro por navios ativos
        if ($request->boolean('ativos')) {
            $query->where('last_seen_at', '>=', now()->subHours(24));
        }

        // Filtro por tipo de navio
        if ($request->has('tipo')) {
            $query->where('vessel_type', $request->tipo);
        }

        // Ordenação por último avistamento
        $query->orderBy('last_seen_at', 'desc');

        $porPagina = min($request->get('por_pagina', 50), 100);
        $pagina = $request->get('pagina', 1);

        $vessels = $query->paginate($porPagina, ['*'], 'pagina', $pagina);

        return VesselResource::collection($vessels);
    }

    /**
     * Exibe detalhes de uma embarcação.
     * 
     * @param string $mmsi MMSI da embarcação (9 dígitos)
     * @return VesselResource
     * 
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException
     */
    public function show(string $mmsi): VesselResource
    {
        $vessel = Vessel::where('mmsi', $mmsi)->firstOrFail();
        
        return new VesselResource($vessel);
    }

    /**
     * Retorna histórico de posições de uma embarcação.
     * 
     * @param string $mmsi MMSI da embarcação
     * @param \Illuminate\Http\Request $request
     * @return JsonResponse
     * 
     * @query_param limite int Limite de posições (padrão: 100, máx: 1000)
     * @query_param data_inicio string Data inicial
     * @query_param data_fim string Data final
     */
    public function positions(string $mmsi, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'limite' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'data_inicio' => ['sometimes', 'date'],
            'data_fim' => ['sometimes', 'date', 'after_or_equal:data_inicio'],
        ]);

        $query = AISMessage::where('mmsi', $mmsi)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->orderBy('received_at', 'desc');

        if ($request->has('data_inicio')) {
            $query->where('received_at', '>=', $request->data_inicio);
        }

        if ($request->has('data_fim')) {
            $query->where('received_at', '<=', $request->data_fim);
        }

        $limite = min($request->get('limite', 100), 1000);

        $posicoes = $query->limit($limite)->get(['received_at', 'latitude', 'longitude', 'speed', 'course', 'heading']);

        return response()->json([
            'mmsi' => $mmsi,
            'total_posicoes' => $posicoes->count(),
            'posicoes' => $posicoes->map(fn($p) => [
                'timestamp' => $p->received_at->toIso8601String(),
                'latitude' => (float) $p->latitude,
                'longitude' => (float) $p->longitude,
                'velocidade' => $p->speed ? (float) $p->speed : null,
                'rumo' => $p->course ? (float) $p->course : null,
                'heading' => $p->heading,
            ])
        ]);
    }

    /**
     * Busca embarcações por nome.
     * 
     * @param \Illuminate\Http\Request $request
     * @return JsonResponse
     * 
     * @query_param q string Termo de busca (mínimo 3 caracteres)
     */
    public function search(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['required', 'string', 'min:3', 'max:100'],
        ]);

        $termo = $request->get('q');

        // BLOCO: Busca com ILIKE para case-insensitive
        // 
        // PostgreSQL ILIKE é case-insensitive.
        // Limitado a 50 resultados para performance.
        $vessels = Vessel::where('name', 'ILIKE', "%{$termo}%")
            ->limit(50)
            ->get(['mmsi', 'name', 'vessel_type', 'flag', 'last_seen_at']);

        return response()->json([
            'termo' => $termo,
            'resultados' => $vessels->map(fn($v) => [
                'mmsi' => $v->mmsi,
                'nome' => $v->name,
                'tipo' => $v->vessel_type,
                'ultima_posicao' => $v->last_seen_at?->toIso8601String(),
            ])
        ]);
    }
}
```

### 3.3 Analysis API

| Método | Endpoint | Descrição |
|--------|----------|-----------|
| GET | `/api/v1/analysis` | Lista análises |
| GET | `/api/v1/analysis/{id}` | Detalhes de uma análise |
| GET | `/api/v1/analysis/latest` | Última análise gerada |
| POST | `/api/v1/analysis/trigger` | Força geração de análise |

#### 3.3.1 AnalysisController

```php
<?php

namespace App\Http\Controllers\API\AIS;

use App\Http\Resources\AIS\AnalysisResource;
use App\Models\AnalysisSummary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Services\AIS\AnalysisTriggerService;

/**
 * Controller REST para operações com análises.
 * 
 * Este controller expõe endpoints para consulta de análises
 * geradas pelo sistema de IA, permitindo:
 * - Listagem de análises históricas
 * - Detalhes de análise específica
 * - Acionamento manual de análises
 * 
 * @package App\Http\Controllers\API\AIS
 */
class AnalysisController extends Controller
{
    /**
     * Lista análises com filtros.
     * 
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\Resources\Json\AnonymousResourceCollection
     * 
     * @query_param risco string Filtro por nível de risco
     * @query_param gatilho string Filtro por tipo de gatilho
     * @query_param data_inicio string Data inicial
     * @query_param data_fim string Data final
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'risco' => ['sometimes', 'string', 'in:BAIXO,MEDIO,ALTO,CRITICO'],
            'gatilho' => ['sometimes', 'string', 'in:interval,batch,manual'],
            'data_inicio' => ['sometimes', 'date'],
            'data_fim' => ['sometimes', 'date'],
        ]);

        $query = AnalysisSummary::query();

        if ($request->has('risco')) {
            $query->where('risk_level', $request->risco);
        }

        if ($request->has('gatilho')) {
            $query->where('trigger_type', $request->gatilho);
        }

        if ($request->has('data_inicio')) {
            $query->where('generated_at', '>=', $request->data_inicio);
        }

        if ($request->has('data_fim')) {
            $query->where('generated_at', '<=', $request->data_fim);
        }

        $query->orderBy('generated_at', 'desc');
        $query->paginate(20);

        return AnalysisResource::collection($query->paginate(20));
    }

    /**
     * Exibe detalhes de uma análise.
     * 
     * @param string $id UUID da análise
     * @return AnalysisResource
     */
    public function show(string $id): AnalysisResource
    {
        $analise = AnalysisSummary::findOrFail($id);
        
        return new AnalysisResource($analise);
    }

    /**
     * Retorna a análise mais recente.
     * 
     * @return AnalysisResource|JsonResponse
     */
    public function latest(): AnalysisResource|JsonResponse
    {
        $analise = AnalysisSummary::orderBy('generated_at', 'desc')->first();

        if (!$analise) {
            return response()->json([
                'erro' => 'Nenhuma análise disponível'
            ], 404);
        }

        return new AnalysisResource($analise);
    }

    /**
     * Aciona geração de análise manualmente.
     * 
     * @param \Illuminate\Http\Request $request
     * @param AnalysisTriggerService $trigger
     * @return JsonResponse
     * 
     * @response 202 {"mensagem": "Análise acionada", "analise_id": "uuid"}
     */
    public function trigger(Request $request, AnalysisTriggerService $trigger): JsonResponse
    {
        // BLOCO: Verificação de rate limiting
        // 
        // Impede acionamentos muito frequentes.
        // Mínimo de 30 segundos entre acionamentos manuais.
        $ultimaAnalise = AnalysisSummary::where('trigger_type', 'manual')
            ->orderBy('generated_at', 'desc')
            ->first();

        if ($ultimaAnalise && $ultimaAnalise->generated_at->diffInSeconds(now()) < 30) {
            return response()->json([
                'erro' => 'Aguarde 30 segundos entre acionamentos manuais',
                'proximo_disponivel_em' => 30 - $ultimaAnalise->generated_at->diffInSeconds(now())
            ], 429);
        }

        $trigger->forcarGatilho();

        return response()->json([
            'mensagem' => 'Análise acionada com sucesso',
            'status' => 'processando'
        ], 202);
    }
}
```

### 3.4 Antennas API

| Método | Endpoint | Descrição |
|--------|----------|-----------|
| GET | `/api/v1/antennas` | Lista antenas |
| GET | `/api/v1/antennas/{id}` | Detalhes de uma antena |
| GET | `/api/v1/antennas/{id}/stats` | Estatísticas de uma antena |
| POST | `/api/v1/antennas` | Cria nova antena (admin) |
| PUT | `/api/v1/antennas/{id}` | Atualiza antena (admin) |
| DELETE | `/api/v1/antennas/{id}` | Remove antena (admin) |

### 3.5 System API

| Método | Endpoint | Descrição |
|--------|----------|-----------|
| GET | `/api/v1/system/health` | Status de saúde da API |
| GET | `/api/v1/system/stats` | Estatísticas gerais |
| GET | `/api/v1/system/config` | Configurações públicas |

## 4. API Resources

### 4.1 MessageResource

```php
<?php

namespace App\Http\Resources\AIS;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Resource para formatação de mensagem AIS na API.
 * 
 * Este Resource transforma o modelo AISMessage para
 * formato JSON consistente para a API, incluindo:
 * - Campos essenciais sempre presentes
 * - Campos opcionais quando disponíveis
 * - Links para recursos relacionados
 * 
 * @package App\Http\Resources\AIS
 */
class MessageResource extends JsonResource
{
    /**
     * Transforma o recurso para array.
     * 
     * @param \Illuminate\Http\Request $request
     * @return array
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'mmsi' => $this->mmsi,
            'tipo_mensagem' => $this->message_type,
            'recebida_em' => $this->received_at->toIso8601String(),
            
            // Dados de posição (opcionais)
            'posicao' => $this->when($this->latitude && $this->longitude, [
                'latitude' => (float) $this->latitude,
                'longitude' => (float) $this->longitude,
            ]),
            
            // Dados de navegação (opcionais)
            'navegacao' => $this->when(
                $this->speed !== null || $this->course !== null || $this->heading !== null,
                fn() => [
                    'velocidade' => $this->speed ? (float) $this->speed : null,
                    'rumo' => $this->course ? (float) $this->course : null,
                    'heading' => $this->heading,
                ]
            ),
            
            'status_navegacao' => $this->when($this->nav_status !== null, [
                'codigo' => $this->nav_status,
                'descricao' => $this->getNavStatusDescription($this->nav_status),
            ]),
            
            // Payload completo (opcional, apenas para admins)
            'payload_completo' => $this->when(
                $request->user()?->can('view-full-payload'),
                $this->payload
            ),
            
            // Links para recursos relacionados
            '_links' => [
                'self' => route('api.v1.messages.show', $this->id),
                'vessel' => route('api.v1.vessels.show', $this->mmsi),
            ],
        ];
    }

    /**
     * Obtém descrição do status de navegação.
     * 
     * @param int $status Código do status
     * @return string|null
     */
    private function getNavStatusDescription(int $status): ?string
    {
        $statuses = [
            0 => 'Underway using engine',
            1 => 'At anchor',
            2 => 'Not under command',
            3 => 'Restricted maneuverability',
            4 => 'Constrained by her draught',
            5 => 'Moored',
            6 => 'Aground',
            7 => 'Fishing',
            8 => 'Underway sailing',
            9 => 'Reserved for future use',
            10 => 'Reserved for future use',
            11 => 'Reserved for future use',
            12 => 'Reserved for future use',
            13 => 'Reserved for future use',
            14 => 'Reserved for future use',
            15 => 'Not defined',
        ];

        return $statuses[$status] ?? null;
    }
}
```

## 5. WebSocket Events

### 5.1 Channel Configuration

```php
<?php

use Illuminate\Support\Facades\Broadcast;

/**
 * Configuração de canais WebSocket para o sistema AIS.
 * 
 * Os canais WebSocket permitem transmissão em tempo real de:
 * - Novas mensagens recebidas
 * - Análises completadas
 * - Status de receptores
 * - Alertas críticos
 * 
 * Autenticação via Laravel Sanctum para segurança.
 * 
 * @package App\Broadcasting
 */

return [
    /**
     * Canal para mensagens em tempo real.
     * Assinado por operadores e dashboard.
     */
    'ais-messages' => [
        'driver' => 'pusher',
        'key' => env('PUSHER_APP_KEY'),
        'secret' => env('PUSHER_APP_SECRET'),
        'app_id' => env('PUSHER_APP_ID'),
        'options' => [
            'cluster' => env('PUSHER_CLUSTER'),
            'useTLS' => true,
        ],
        'channel_prefix' => env('PUSHER_CHANNEL_PREFIX', 'ais_'),
    ],

    /**
     * Canal para eventos de análise.
     * Usado para notificar novas análises completadas.
     */
    'ais-analysis' => [
        'driver' => 'pusher',
        'key' => env('PUSHER_APP_KEY'),
        'secret' => env('PUSHER_APP_SECRET'),
        'app_id' => env('PUSHER_APP_ID'),
        'options' => [
            'cluster' => env('PUSHER_CLUSTER'),
            'useTLS' => true,
        ],
        'channel_prefix' => env('PUSHER_CHANNEL_PREFIX', 'ais_'),
    ],

    /**
     * Canal para status de receptores.
     * Monitoramento de antenas em tempo real.
     */
    'ais-status' => [
        'driver' => 'pusher',
        'key' => env('PUSHER_APP_KEY'),
        'secret' => env('PUSHER_APP_SECRET'),
        'app_id' => env('PUSHER_APP_ID'),
        'options' => [
            'cluster' => env('PUSHER_CLUSTER'),
            'useTLS' => true,
        ],
        'channel_prefix' => env('PUSHER_CHANNEL_PREFIX', 'ais_'),
    ],
];
```

### 5.2 MessageReceived Event

```php
<?php

namespace App\Events\AIS;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Evento emitido quando nova mensagem AIS é recebida e processada.
 * 
 * Este evento é disparado pelo MessageBufferService após o flush
 * de mensagens para o banco de dados. Permite atualização em
 * tempo real do dashboard e clientes conectados.
 * 
 * Dados transmitidos:
 * - Quantidade de mensagens no batch
 * - Timestamp do evento
 * - Status do processamento
 * 
 * Frequência de emissão:
 * - A cada flush do buffer (50 msgs ou 2 segundos)
 * - Máximo de ~25 eventos por segundo em pico
 * 
 * @package App\Events\AIS
 */
class MessageReceived implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * Quantidade de mensagens no batch.
     */
    public int $count;

    /**
     * Timestamp do evento.
     */
    public string $timestamp;

    /**
     * Identificador do batch.
     */
    public string $batchId;

    /**
     * Criar novo evento de mensagem recebida.
     * 
     * @param int $count Quantidade de mensagens
     * @param string|null $batchId ID do batch (opcional)
     */
    public function __construct(int $count, ?string $batchId = null)
    {
        $this->count = $count;
        $this->timestamp = now()->toIso8601String();
        $this->batchId = $batchId ?? (string) now()->timestamp;
    }

    /**
     * Canais onde o evento será transmitido.
     * 
     * O canal 'ais-messages' é público e pode ser
     * assinado por qualquer cliente autenticado.
     * 
     * @return \Illuminate\Broadcasting\Channel[]
     */
    public function broadcastOn(): array
    {
        return [
            new Channel('ais-messages'),
        ];
    }

    /**
     * Nome do evento para o cliente JavaScript.
     * 
     * @return string
     */
    public function broadcastAs(): string
    {
        return 'message.received';
    }

    /**
     * Dados adicionais para o cliente.
     * 
     * @return array
     */
    public function broadcastWith(): array
    {
        return [
            'count' => $this->count,
            'timestamp' => $this->timestamp,
            'batch_id' => $this->batchId,
        ];
    }
}
```

### 5.3 AnalysisCompleted Event

```php
<?php

namespace App\Events\AIS;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;

/**
 * Evento emitido quando nova análise é completada pelo LLM.
 * 
 * Este evento é disparado pelo AnalysisService após a conclusão
 * da análise, permitindo atualização em tempo real do dashboard
 * com os resultados gerados.
 * 
 * Dados transmitidos:
 * - ID da análise
 * - Resumo executivo
 * - Nível de risco
 * - Contagem de eventos
 * - Timestamp
 * 
 * @package App\Events\AIS
 */
class AnalysisCompleted implements ShouldBroadcast
{
    use \Illuminate\Foundation\Events\Dispatchable;
    use \Illuminate\Broadcasting\InteractsWithSockets;
    use \Illuminate\Queue\SerializesModels;

    /**
     * ID da análise.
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
     * Timestamp de geração.
     */
    public string $generatedAt;

    /**
     * Tipos de eventos mais frequentes.
     */
    public array $tiposEventos;

    /**
     * Criar novo evento.
     * 
     * @param array $dados Dados da análise
     */
    public function __construct(array $dados)
    {
        $this->analysisId = $dados['id'];
        $this->resumoExecutivo = $dados['resumo_executivo'];
        $this->nivelRisco = $dados['nivel_risco'];
        $this->eventosCount = count($dados['eventos'] ?? []);
        $this->generatedAt = $dados['generated_at'];
        $this->tiposEventos = $this->extrairTiposEventos($dados['eventos'] ?? []);
    }

    /**
     * Canais de transmissão.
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
     * Nome do evento.
     * 
     * @return string
     */
    public function broadcastAs(): string
    {
        return 'analysis.completed';
    }

    /**
     * Dados para o cliente.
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
            'tipos_eventos' => $this->tiposEventos,
            'generated_at' => $this->generatedAt,
        ];
    }

    /**
     * Extrai contagem por tipo de evento.
     * 
     * @param array $eventos
     * @return array
     */
    private function extrairTiposEventos(array $eventos): array
    {
        $tipos = [];
        foreach ($eventos as $evento) {
            $tipo = $evento['tipo_evento'] ?? 'DESCONHECIDO';
            $tipos[$tipo] = ($tipos[$tipo] ?? 0) + 1;
        }
        return $tipos;
    }
}
```

## 6. Authentication

### 6.1 Sanctum Configuration

```php
<?php

/**
 * Configuração de autenticação para a API AIS.
 * 
 * A API usa Laravel Sanctum para autenticação:
 * - Tokens de API para acesso programático
 * - Session tokens para aplicações SPA
 * - Rate limiting por token/usuário
 * 
 * Middlewares aplicados:
 * - auth:sanctum - Verifica token válido
 * - throttle - Limita requisições por minuto
 * 
 * @package App\Http\Middleware
 */

return [
    /*
    |--------------------------------------------------------------------------
    | Stateful Domains
    |--------------------------------------------------------------------------
    |
    | Requests from the following domains / hosts will receive stateful API
    | authentication cookies. Typically, these should include your local
    | and production domains which access your API via a frontend SPA.
    |
    */
    'stateful' => explode(',', env('SANCTUM_STATEFUL_DOMAINS', 'localhost,127.0.0.1')),

    /*
    |--------------------------------------------------------------------------
    | Sanctum Guards
    |--------------------------------------------------------------------------
    |
    | This array contains the authentication guards that will be checked when
    | Sanctum is attempting to authenticate a request. If one of these guards
    | is able to authenticate the request, Sanctum will authorize the request.
    |
    */
    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],
        'api' => [
            'driver' => 'sanctum',
            'provider' => 'users',
            'hash' => false,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Token Expiration
    |--------------------------------------------------------------------------
    |
    | The duration of the requested token. By default, Sanctum will create
    | an API token that lasts for one year. You may customize this duration.
    |
    */
    'token_expiration' => env('API_TOKEN_EXPIRATION', 31536000), // 1 ano

    /*
    |--------------------------------------------------------------------------
    | Token Prefix
    |--------------------------------------------------------------------------
    |
    | Sanctum can prefix new tokens in order to take advantage of the
    | new "abilities" / "token can" feature. The default is "Token".
    |
    */
    'token_prefix' => env('API_TOKEN_PREFIX', 'ais_'),
];
```

## 7. Rate Limiting

### 7.1 Route Service Provider

```php
<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

/**
 * Configuração de rate limiting para a API AIS.
 * 
 * O rate limiting protege a API contra:
 * - Abuso de recursos
 * - Ataques de força bruta
 * - Consumo excessivo de API externa
 * 
 * Limites configurados:
 * - Global: 60 req/min por IP
 * - Messages: 120 req/min
     * - Vessels: 60 req/min
     * - Analysis: 30 req/min
 * 
 * @package App\Providers
 */
class RouteServiceProvider extends ServiceProvider
{
    /**
     * Define as rotas da aplicação.
     * 
     * @return void
     */
    public function boot(): void
    {
        $this->configureRateLimiting();

        $this->routes(function () {
            Route::prefix('api/v1')
                ->middleware(['api', 'auth:sanctum', 'throttle:api'])
                ->group(base_path('routes/api.php'));
        });
    }

    /**
     * Configura os rate limiters da API.
     * 
     * @return void
     */
    protected function configureRateLimiting(): void
    {
        // Rate limiter global (fallback)
        // Aplica a todas as rotas que usam o middleware 'throttle:api'
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // Rate limiter específico para mensagens
        // Mais alto porque é o endpoint mais consultado
        RateLimiter::for('messages', function (Request $request) {
            return Limit::perMinute(120)->by($request->user()?->id ?: $request->ip());
        });

        // Rate limiter para vessels
        RateLimiter::for('vessels', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // Rate limiter para análise
        // Mais restritivo porque envolve chamada de API externa (custo)
        RateLimiter::for('analysis', function (Request $request) {
            return Limit::perMinute(30)->by($request->user()?->id ?: $request->ip());
        });

        // Rate limiter para busca
        // Busca em texto pode ser pesada (LIKE queries)
        RateLimiter::for('search', function (Request $request) {
            return Limit::perMinute(20)->by($request->user()?->id ?: $request->ip());
        });
    }
}
```

## 8. API Documentation (OpenAPI)

### 8.1 OpenAPI Specification

```yaml
openapi: 3.0.3
info:
  title: AIS Real-Time Processing API
  description: API RESTful para consulta e gestão do sistema AIS de monitoramento marítimo
  version: 1.0.0
  contact:
    name: Equipe AIS
    email: suporte@ais.local

servers:
  - url: https://api.ais.local/api/v1
    description: API de produção
  - url: http://localhost:8000/api/v1
    description: API de desenvolvimento

tags:
  - name: Messages
    description: Operações com mensagens AIS
  - name: Vessels
    description: Operações com embarcações
  - name: Analysis
    description: Operações com análises de IA
  - name: Antennas
    description: Operações com antenas receptoras

paths:
  /messages:
    get:
      tags:
        - Messages
      summary: Lista mensagens AIS
      description: Retorna lista paginada de mensagens com filtros opcionais
      parameters:
        - name: mmsi
          in: query
          schema:
            type: string
            pattern: '^[0-9]{9}$'
          description: Filtro por MMSI
        - name: tipos
          in: query
          schema:
            type: array
            items:
              type: integer
              minimum: 1
              maximum: 27
          description: Filtro por tipos de mensagem
        - name: pagina
          in: query
          schema:
            type: integer
            default: 1
          description: Número da página
        - name: por_pagina
          in: query
          schema:
            type: integer
            minimum: 1
            maximum: 100
            default: 50
          description: Itens por página
      responses:
        '200':
          description: Lista de mensagens
          content:
            application/json:
              schema:
                type: object
                properties:
                  data:
                    type: array
                    items:
                      $ref: '#/components/schemas/Message'
                  meta:
                    $ref: '#/components/schemas/PaginationMeta'

  /vessels/{mmsi}:
    get:
      tags:
        - Vessels
      summary: Detalhes de uma embarcação
      parameters:
        - name: mmsi
          in: path
          required: true
          schema:
            type: string
          description: MMSI da embarcação (9 dígitos)
      responses:
        '200':
          description: Detalhes da embarcação
          content:
            application/json:
              schema:
                $ref: '#/components/schemas/Vessel'

components:
  schemas:
    Message:
      type: object
      properties:
        id:
          type: string
          format: uuid
        mmsi:
          type: string
          pattern: '^[0-9]{9}$'
        tipo_mensagem:
          type: integer
          minimum: 1
          maximum: 27
        recebida_em:
          type: string
          format: date-time
        posicao:
          type: object
          properties:
            latitude:
              type: number
              format: float
            longitude:
              type: number
              format: float
        navegacao:
          type: object
          properties:
            velocidade:
              type: number
              format: float
            rumo:
              type: number
              format: float
            heading:
              type: integer

    Vessel:
      type: object
      properties:
        mmsi:
          type: string
        nome:
          type: string
        imo:
          type: string
        callsign:
          type: string
        tipo:
          type: integer
        dimensoes:
          type: object
          properties:
            comprimento:
              type: number
            largura:
              type: number
        ultima_posicao:
          type: object
          properties:
            latitude:
              type: number
            longitude:
              type: number
            velocidade:
              type: number
            rumo:
              type: number
            timestamp:
              type: string
              format: date-time

    PaginationMeta:
      type: object
      properties:
        current_page:
          type: integer
        last_page:
          type: integer
        per_page:
          type: integer
        total:
          type: integer
        from:
          type: integer
        to:
          type: integer

  securitySchemes:
    bearerAuth:
      type: http
      scheme: bearer
      bearerFormat: JWT
      description: Token de API no header Authorization: Bearer {token}

security:
  - bearerAuth: []
```

## 9. Integration Tests

### 9.1 MessagesEndpointTest

```php
<?php

namespace Tests\Feature\API;

use Tests\TestCase;
use App\Models\User;

/**
 * Testes de integração para endpoints de mensagens.
 * 
 * Estes testes verificam o comportamento completo da API:
 * - Autenticação
 * - Validação de entrada
 * - Filtros e paginação
 * - Respostas corretas
 * 
 * @package Tests\Feature\API
 */
class MessagesEndpointTest extends TestCase
{
    private User $usuario;

    protected function setUp(): void
    {
        parent::setUp();
        
        // Cria usuário para testes
        $this->usuario = User::factory()->create();
    }

    /** @test */
    public function deveRetornarMensagensComAutenticacao(): void
    {
        // Arrange
        $token = $this->usuario->createToken('test')->plainTextToken;

        // Act
        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/messages');

        // Assert
        $response->assertStatus(200);
        $response->assertJsonStructure([
            'data' => [
                '*' => ['id', 'mmsi', 'tipo_mensagem', 'recebida_em']
            ],
            'meta'
        ]);
    }

    /** @test */
    public function deveRequisicaoSemToken(): void
    {
        // Act
        $response = $this->getJson('/api/v1/messages');

        // Assert
        $response->assertStatus(401);
    }

    /** @test */
    public function deveFiltrarPorMMSI(): void
    {
        // Arrange
        $token = $this->usuario->createToken('test')->plainTextToken;
        $mmsi = '227006760';

        // Cria mensagens de teste
        AISMessage::factory()->count(5)->create(['mmsi' => $mmsi]);
        AISMessage::factory()->count(10)->create();

        // Act
        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/v1/messages?mmsi={$mmsi}");

        // Assert
        $response->assertStatus(200);
        $response->assertJsonPath('meta.total', 5);
        
        // Verifica que todas as mensagens têm o MMSI correto
        collect($response->json('data'))->each(function ($msg) use ($mmsi) {
            $this->assertEquals($mmsi, $msg['mmsi']);
        });
    }

    /** @test */
    public function deveValidarMMSIInvalido(): void
    {
        // Arrange
        $token = $this->usuario->createToken('test')->plainTextToken;

        // Act
        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/messages?mmsi=123'); // MMSI inválido (3 dígitos)

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['mmsi']);
    }

    /** @test */
    public function devePaginacaoFuncionar(): void
    {
        // Arrange
        $token = $this->usuario->createToken('test')->plainTextToken;
        AISMessage::factory()->count(50)->create();

        // Act - Página 1
        $response1 = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/messages?por_pagina=20&pagina=1');

        // Assert
        $response1->assertStatus(200);
        $response1->assertJsonPath('meta.current_page', 1);
        $response1->assertJsonPath('meta.per_page', 20);
        $response1->assertJsonPath('data', 20);

        // Act - Página 2
        $response2 = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/messages?por_pagina=20&pagina=2');

        // Assert
        $response2->assertStatus(200);
        $response2->assertJsonPath('meta.current_page', 2);
        $response2->assertJsonPath('data', 20);
    }

    /** @test */
    public function deveRateLimitingAplicado(): void
    {
        // Arrange
        $token = $this->usuario->createToken('test')->plainTextToken;

        // Act - Faz 61 requisições (limite é 60)
        for ($i = 0; $i < 61; $i++) {
            $response = $this->withHeader('Authorization', "Bearer {$token}")
                ->getJson('/api/v1/messages');
        }

        // Assert
        $response->assertStatus(429);
        $response->assertJsonPath('message', 'Too Many Attempts.');
    }
}
```

---

## 10. Acceptance Criteria

- [ ] API retorna dados paginados corretamente
- [ ] Filtros funcionam como especificado
- [ ] Autenticação nega acesso não autorizado
- [ ] Rate limiting protege endpoints
- [ ] WebSocket transmite eventos em tempo real
- [ ] Testes de integração passam 100%
- [ ] Documentação OpenAPI está completa
- [ ] Resources transformam dados corretamente

---

## 11. Configuration

### 11.1 Environment Variables

```env
# API
API_TOKEN_EXPIRATION=31536000
API_TOKEN_PREFIX=ais_

# Sanctum
SANCTUM_STATEFUL_DOMAINS=localhost,127.0.0.1

# Reverb / Pusher
REVERB_APP_ID=your_app_id
REVERB_APP_KEY=your_app_key
REVERB_APP_SECRET=your_app_secret
REVERB_HOST=localhost
REVERB_PORT=8080
REVERB_SCHEME=http
PUSHER_APP_KEY=your_pusher_key
PUSHER_APP_SECRET=your_pusher_secret
PUSHER_CLUSTER=mt1
```

### 11.2 Routes File

```php
<?php

use App\Http\Controllers\API\AIS\AnalysisController;
use App\Http\Controllers\API\AIS\AntennaController;
use App\Http\Controllers\API\AIS\MessageController;
use App\Http\Controllers\API\AIS\VesselController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes - AIS System
|--------------------------------------------------------------------------
*/

Route::middleware(['auth:sanctum'])->group(function () {
    // Messages
    Route::prefix('messages')->group(function () {
        Route::get('/', [MessageController::class, 'index'])->middleware('throttle:messages');
        Route::get('/statistics', [MessageController::class, 'statistics']);
        Route::get('/{id}', [MessageController::class, 'show']);
    });

    // Vessels
    Route::prefix('vessels')->group(function () {
        Route::get('/', [VesselController::class, 'index'])->middleware('throttle:vessels');
        Route::get('/{mmsi}', [VesselController::class, 'show']);
        Route::get('/{mmsi}/positions', [VesselController::class, 'positions']);
        Route::get('/search', [VesselController::class, 'search'])->middleware('throttle:search');
    });

    // Analysis
    Route::prefix('analysis')->group(function () {
        Route::get('/', [AnalysisController::class, 'index'])->middleware('throttle:analysis');
        Route::get('/latest', [AnalysisController::class, 'latest']);
        Route::get('/{id}', [AnalysisController::class, 'show']);
        Route::post('/trigger', [AnalysisController::class, 'trigger']);
    });

    // Antennas (admin only in production)
    Route::prefix('antennas')->group(function () {
        Route::get('/', [AntennaController::class, 'index']);
        Route::get('/{id}', [AntennaController::class, 'show']);
        Route::get('/{id}/stats', [AntennaController::class, 'stats']);
        
        // Admin routes
        Route::post('/', [AntennaController::class, 'store'])->can('admin');
        Route::put('/{id}', [AntennaController::class, 'update'])->can('admin');
        Route::delete('/{id}', [AntennaController::class, 'destroy'])->can('admin');
    });

    // System
    Route::prefix('system')->group(function () {
        Route::get('/health', fn() => response()->json(['status' => 'ok']));
        Route::get('/stats', fn() => response()->json(['status' => 'ok']));
    });
});
```

---

## Related Documents
- SPEC-00: AIS Real-Time Processing System
- SPEC-01: Database Schema & Migrations
- SPEC-04: Receiver & Message Buffer
- SPEC-05: Analysis Engine & LLM Integration
- CODE-STYLE.md: Padrões de Código TDD/PHPDoc