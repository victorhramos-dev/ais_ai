<?php

declare(strict_types=1);

namespace App\Http\Resources\AIS;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Resource para formatação de análise na API.
 */
class AnalysisResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'               => $this->id,
            'resumo_executivo' => $this->executive_summary,
            'nivel_risco'      => $this->risk_level,
            'gatilho'          => $this->trigger_type,

            'eventos' => $this->when($this->events, function () {
                return collect($this->events)->map(fn ($evento) => [
                    'tipo'       => $evento['tipo_evento'] ?? null,
                    'descricao'  => $evento['descricao'] ?? null,
                    'mmsi'       => $evento['mmsi'] ?? null,
                    'severidade' => $evento['severidade'] ?? null,
                ]);
            }),

            'estatisticas' => [
                'mensagens_analisadas' => $this->messages_analyzed,
                'navios_unicos'        => $this->vessels_unique,
                'total_eventos'        => is_array($this->events) ? count($this->events) : 0,
            ],

            'periodo' => [
                'inicio' => $this->period_start?->toIso8601String(),
                'fim'    => $this->period_end?->toIso8601String(),
            ],

            'gerada_em' => $this->generated_at?->toIso8601String(),

            'metadados' => $this->when($this->metadata, $this->metadata),

            '_links' => [
                'self' => "/api/v1/analysis/{$this->id}",
            ],
        ];
    }
}
