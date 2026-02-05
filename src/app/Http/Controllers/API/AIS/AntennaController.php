<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\AIS;

use App\Http\Controllers\Controller;
use App\Http\Resources\AIS\AntennaResource;
use App\Models\Antenna;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

/**
 * Controller REST para operações com antenas receptoras.
 */
class AntennaController extends Controller
{
    /**
     * Lista todas as antenas.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'status'     => ['sometimes', 'string', 'in:connected,disconnected,error'],
            'ativo'      => ['sometimes', 'boolean'],
            'pagina'     => ['sometimes', 'integer', 'min:1'],
            'por_pagina' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Antenna::query();

        // BLOCO: Filtros de consulta de antenas
        //
        // Filtros disponiveis:
        // - status: estado atual (connected/disconnected/error)
        // - ativo: se a antena esta ativa para recepcacao
        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        if ($request->has('ativo')) {
            $query->where('is_active', $request->boolean('ativo'));
        }

        $query->orderBy('name');

        $porPagina = min($request->get('por_pagina', 50), 100);
        $pagina = $request->get('pagina', 1);

        return AntennaResource::collection($query->paginate($porPagina, ['*'], 'pagina', $pagina));
    }

    /**
     * Exibe detalhes de uma antena.
     *
     *
     * @response 200 {"data": {"id": "uuid", "name": "Antena 1", ...}}
     * @response 404 {"erro": "Antena não encontrada"}
     */
    public function show(string $id): AntennaResource
    {
        $antenna = Antenna::findOrFail($id);

        return new AntennaResource($antenna);
    }

    /**
     * Cria nova antena.
     *
     *
     * @response 201 {"mensagem": "Antena criada com sucesso", "data": {...}}
     * @response 422 {"erro": "Validação falhou", "detalhes": {...}}
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name'      => ['required', 'string', 'max:100'],
            'endpoint'  => ['required', 'string', 'max:255'],
            'protocol'  => ['required', 'string', 'in:tcp,udp'],
            'port'      => ['required', 'integer', 'min:1', 'max:65535'],
            'is_active' => ['sometimes', 'boolean'],
            'config'    => ['sometimes', 'array'],
        ]);

        $antenna = Antenna::create($validated);

        return response()->json([
            'mensagem' => 'Antena criada com sucesso',
            'data'     => new AntennaResource($antenna),
        ], 201);
    }

    /**
     * Atualiza uma antena.
     *
     *
     * @response 200 {"data": {...}}
     * @response 404 {"erro": "Antena não encontrada"}
     * @response 422 {"erro": "Validação falhou"}
     */
    public function update(Request $request, string $id): AntennaResource
    {
        $antenna = Antenna::findOrFail($id);

        $validated = $request->validate([
            'name'      => ['sometimes', 'string', 'max:100'],
            'endpoint'  => ['sometimes', 'string', 'max:255'],
            'protocol'  => ['sometimes', 'string', 'in:tcp,udp'],
            'port'      => ['sometimes', 'integer', 'min:1', 'max:65535'],
            'is_active' => ['sometimes', 'boolean'],
            'config'    => ['sometimes', 'array'],
        ]);

        $antenna->update($validated);

        return new AntennaResource($antenna->fresh());
    }

    /**
     * Remove uma antena.
     *
     *
     * @response 200 {"mensagem": "Antena removida com sucesso"}
     * @response 404 {"erro": "Antena não encontrada"}
     */
    public function destroy(string $id): JsonResponse
    {
        $antenna = Antenna::findOrFail($id);
        $antenna->delete();

        return response()->json([
            'mensagem' => 'Antena removida com sucesso',
        ]);
    }

    /**
     * Retorna estatísticas de uma antena.
     *
     *
     * @response 200 {"antenna_id": "uuid", "total_mensagens": 1234, ...}
     * @response 404 {"erro": "Antena não encontrada"}
     */
    public function stats(string $id, Request $request): JsonResponse
    {
        $antenna = Antenna::findOrFail($id);

        $validated = $request->validate([
            'periodo' => ['sometimes', 'string', 'in:today,week,month'],
        ]);

        $periodo = $request->get('periodo', 'today');

        // BLOCO: Calculo do periodo de estatisticas
        //
        // Definimos data inicial baseada no periodo solicitado:
        // - today: inicio do dia atual
        // - week: inicio da semana atual
        // - month: inicio do mes atual
        $inicio = match ($periodo) {
            'today' => now()->startOfDay(),
            'week'  => now()->startOfWeek(),
            'month' => now()->startOfMonth(),
            default => now()->startOfDay()
        };

        $stats = DB::connection('ais')
            ->table('ais_messages')
            ->where('antenna_id', $antenna->id)
            ->where('received_at', '>=', $inicio)
            ->selectRaw('COUNT(*) as total_mensagens')
            ->selectRaw('COUNT(DISTINCT mmsi) as navios_unicos')
            ->first();

        return response()->json([
            'antenna_id'      => $antenna->id,
            'antenna_name'    => $antenna->name,
            'periodo'         => $periodo,
            'inicio'          => $inicio->toIso8601String(),
            'total_mensagens' => $stats->total_mensagens ?? 0,
            'navios_unicos'   => $stats->navios_unicos ?? 0,
            'gerado_em'       => now()->toIso8601String(),
        ]);
    }
}
