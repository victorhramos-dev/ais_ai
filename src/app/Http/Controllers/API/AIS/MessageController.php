<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\AIS;

use App\Http\Controllers\Controller;
use App\Http\Resources\AIS\MessageResource;
use App\Models\AISMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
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
            'mmsi'        => ['sometimes', 'string', 'size:9', 'regex:/^[0-9]{9}$/'],
            'tipos'       => ['sometimes', 'array'],
            'tipos.*'     => ['integer', 'min:1', 'max:27'],
            'data_inicio' => ['sometimes', 'date', 'before_or_equal:data_fim'],
            'data_fim'    => ['sometimes', 'date', 'after_or_equal:data_inicio'],
            'lat_min'     => ['sometimes', 'numeric', 'min:-90', 'max:90'],
            'lat_max'     => ['sometimes', 'numeric', 'min:-90', 'max:90'],
            'lon_min'     => ['sometimes', 'numeric', 'min:-180', 'max:180'],
            'lon_max'     => ['sometimes', 'numeric', 'min:-180', 'max:180'],
            'pagina'      => ['sometimes', 'integer', 'min:1'],
            'por_pagina'  => ['sometimes', 'integer', 'min:1', 'max:100'],
            'ordenar'     => ['sometimes', 'string', 'in:received_at,mmsi,message_type'],
            'direcao'     => ['sometimes', 'string', 'in:asc,desc'],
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
        // Limita items por página para evitar queries pesadas.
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
     *
     * @query_param periodo string Período: 'today'|'week'|'month' (padrão: today)
     *
     * @response 200 {"total": 1234, "por_tipo": {...}, "por_hora": {...}}
     */
    public function statistics(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'periodo' => ['sometimes', 'string', 'in:today,week,month'],
        ]);

        $periodo = $request->get('periodo', 'today');

        // BLOCO: Definição do período
        //
        // Calcula data inicial baseada no período solicitado.
        // Usar datas no fuso horário local (America/Sao_Paulo).
        $inicio = match ($periodo) {
            'today' => now()->startOfDay(),
            'week'  => now()->startOfWeek(),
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
                DB::raw('COUNT(*) as quantidade'),
            ])
            ->where('received_at', '>=', $inicio)
            ->groupBy('message_type')
            ->orderBy('tipo')
            ->get();

        return response()->json([
            'periodo'         => $periodo,
            'inicio'          => $inicio->toIso8601String(),
            'total'           => $estatisticas->total,
            'navios_unicos'   => $estatisticas->navios_unicos,
            'posicoes'        => $estatisticas->posicoes,
            'dados_estaticos' => $estatisticas->dados_estaticos,
            'por_tipo'        => $porTipo->keyBy('tipo')->map(fn ($t) => $t->quantidade),
            'gerado_em'       => now()->toIso8601String(),
        ]);
    }
}
