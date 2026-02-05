<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\AIS;

use App\Http\Controllers\Controller;
use App\Http\Resources\AIS\AnalysisResource;
use App\Models\AnalysisSummary;
use App\Services\AIS\AnalysisTriggerServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Controller REST para operações com análises.
 *
 * Este controller expõe endpoints para consulta de análises
 * geradas pelo sistema de IA, permitindo:
 * - Listagem de análises históricas
 * - Detalhes de análise específica
 * - Acionamento manual de análises
 */
class AnalysisController extends Controller
{
    /**
     * Lista análises com filtros.
     *
     *
     * @query_param risco string Filtro por nível de risco
     * @query_param gatilho string Filtro por tipo de gatilho
     * @query_param data_inicio string Data inicial
     * @query_param data_fim string Data final
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'risco'       => ['sometimes', 'string', 'in:BAIXO,MEDIO,ALTO,CRITICO'],
            'gatilho'     => ['sometimes', 'string', 'in:interval,batch,manual'],
            'data_inicio' => ['sometimes', 'date'],
            'data_fim'    => ['sometimes', 'date'],
            'pagina'      => ['sometimes', 'integer', 'min:1'],
            'por_pagina'  => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AnalysisSummary::query();

        // BLOCO: Filtros de consulta
        //
        // Aplicamos filtros opcionais de forma dinamica:
        // - risco: filtra por nivel de risco (BAIXO/MEDIO/ALTO/CRITICO)
        // - gatilho: filtra por tipo de gatilho (interval/batch/manual)
        // - data_inicio/data_fim: filtra por periodo de geracao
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

        $porPagina = min($request->get('por_pagina', 20), 100);
        $pagina = $request->get('pagina', 1);

        return AnalysisResource::collection($query->paginate($porPagina, ['*'], 'pagina', $pagina));
    }

    /**
     * Exibe detalhes de uma análise.
     *
     * @param string $id UUID da análise
     *
     * @response 200 {"data": {"id": "uuid", "risk_level": "BAIXO", ...}}
     * @response 404 {"erro": "Análise não encontrada"}
     */
    public function show(string $id): AnalysisResource
    {
        $analise = AnalysisSummary::findOrFail($id);

        return new AnalysisResource($analise);
    }

    /**
     * Retorna a análise mais recente.
     *
     *
     * @response 200 {"data": {...}}
     * @response 404 {"erro": "Nenhuma análise disponível"}
     */
    public function latest(): AnalysisResource|JsonResponse
    {
        $analise = AnalysisSummary::orderBy('generated_at', 'desc')->first();

        if (! $analise) {
            return response()->json([
                'erro' => 'Nenhuma análise disponível',
            ], 404);
        }

        return new AnalysisResource($analise);
    }

    /**
     * Aciona geração de análise manualmente.
     *
     *
     * @response 202 {"mensagem": "Análise acionada", "analise_id": "uuid"}
     */
    public function trigger(Request $request, AnalysisTriggerServiceInterface $trigger): JsonResponse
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
                'erro'                  => 'Aguarde 30 segundos entre acionamentos manuais',
                'proximo_disponivel_em' => 30 - $ultimaAnalise->generated_at->diffInSeconds(now()),
            ], 429);
        }

        $trigger->forceTrigger();

        return response()->json([
            'mensagem' => 'Análise acionada com sucesso',
            'status'   => 'processando',
        ], 202);
    }
}
