<?php

declare(strict_types=1);

namespace App\Http\Resources\AIS;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Resource para formatação de antena na API.
 */
class AntennaResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'        => $this->id,
            'nome'      => $this->name,
            'endpoint'  => $this->endpoint,
            'protocolo' => $this->protocol,
            'porta'     => $this->port,
            'status'    => $this->status,
            'ativo'     => $this->is_active,

            'localizacao' => $this->when($this->latitude && $this->longitude, [
                'latitude'  => (float) $this->latitude,
                'longitude' => (float) $this->longitude,
            ]),

            'configuracao' => $this->when($this->config, $this->config),

            'ultima_conexao' => $this->last_connected_at?->toIso8601String(),
            'criada_em'      => $this->created_at?->toIso8601String(),
            'atualizada_em'  => $this->updated_at?->toIso8601String(),

            '_links' => [
                'self'  => "/api/v1/antennas/{$this->id}",
                'stats' => "/api/v1/antennas/{$this->id}/stats",
            ],
        ];
    }
}
