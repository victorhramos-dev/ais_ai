<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\AIS;

use App\Http\Controllers\Controller;
use App\Http\Resources\AIS\VesselResource;
use App\Models\AISMessage;
use App\Models\Vessel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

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
 */
class VesselController extends Controller
{
    /**
     * Lista todas as embarcações conhecidas.
     *
     *
     * @query_param ativos boolean Apenas navios ativos (vista nas últimas 24h)
     * @query_param tipo int Filtro por tipo de navio (código AIS)
     * @query_param pagina int Página atual
     * @query_param por_pagina int Itens por página (padrão: 50)
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'ativos'     => ['sometimes', 'boolean'],
            'tipo'       => ['sometimes', 'integer', 'min:0', 'max:100'],
            'pagina'     => ['sometimes', 'integer', 'min:1'],
            'por_pagina' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Vessel::query();

        // BLOCO: Filtro por navios ativos
        //
        // Navios ativos sao aqueles vista nas ultimas 24 horas.
        // Usamos last_seen_at como referencia temporal.
        if ($request->boolean('ativos')) {
            $query->where('last_seen_at', '>=', now()->subHours(24));
        }

        // BLOCO: Filtro por tipo de navio
        //
        // Tipos de navio seguem codigo AIS (0-100).
        // Exemplos: 70 = carga geral, 80 = tanque, etc.
        if ($request->has('tipo')) {
            $query->where('vessel_type', $request->tipo);
        }

        // Ordenacao por ultimo avistamento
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
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException
     *
     * @response 200 {"data": {"mmsi": "227006760", "name": "NAVIO...", ...}}
     * @response 404 {"erro": "Embarcação não encontrada"}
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
     *
     * @query_param limite int Limite de posições (padrão: 100, máx: 1000)
     * @query_param data_inicio string Data inicial
     * @query_param data_fim string Data final
     *
     * @response 200 {"mmsi": "227006760", "total_posicoes": 50, "posicoes": [...]}
     */
    public function positions(string $mmsi, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'limite'      => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'data_inicio' => ['sometimes', 'date'],
            'data_fim'    => ['sometimes', 'date', 'after_or_equal:data_inicio'],
        ]);

        $query = AISMessage::where('mmsi', $mmsi)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->orderBy('received_at', 'desc');

        // BLOCO: Filtros opcionais de periodo
        //
        // Permite buscar posicoes em um intervalo especifico.
        // Se nao fornecido, retorna todas as posicoes disponiveis.
        if ($request->has('data_inicio')) {
            $query->where('received_at', '>=', $request->data_inicio);
        }

        if ($request->has('data_fim')) {
            $query->where('received_at', '<=', $request->data_fim);
        }

        $limite = min($request->get('limite', 100), 1000);

        $posicoes = $query->limit($limite)->get(['received_at', 'latitude', 'longitude', 'speed', 'course', 'heading']);

        return response()->json([
            'mmsi'           => $mmsi,
            'total_posicoes' => $posicoes->count(),
            'posicoes'       => $posicoes->map(fn ($p) => [
                'timestamp'  => $p->received_at->toIso8601String(),
                'latitude'   => (float) $p->latitude,
                'longitude'  => (float) $p->longitude,
                'velocidade' => $p->speed ? (float) $p->speed : null,
                'rumo'       => $p->course ? (float) $p->course : null,
                'heading'    => $p->heading,
            ]),
        ]);
    }

    /**
     * Busca embarcações por nome.
     *
     *
     * @query_param q string Termo de busca (mínimo 3 caracteres)
     *
     * @response 200 {"termo": "CONTAINER", "resultados": [...]}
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
            'termo'      => $termo,
            'resultados' => $vessels->map(fn ($v) => [
                'mmsi'           => $v->mmsi,
                'nome'           => $v->name,
                'tipo'           => $v->vessel_type,
                'bandeira'       => $v->flag,
                'ultima_posicao' => $v->last_seen_at?->toIso8601String(),
            ]),
        ]);
    }
}
