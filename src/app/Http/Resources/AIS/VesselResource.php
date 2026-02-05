<?php

declare(strict_types=1);

namespace App\Http\Resources\AIS;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Resource para formatação de vessel na API.
 */
class VesselResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'mmsi'     => $this->mmsi,
            'nome'     => $this->name,
            'imo'      => $this->imo,
            'callsign' => $this->callsign,
            'tipo'     => $this->vessel_type,
            'bandeira' => $this->flag,

            'dimensoes' => $this->when($this->length || $this->width, [
                'comprimento' => $this->length ? (float) $this->length : null,
                'largura'     => $this->width ? (float) $this->width : null,
                'calado'      => $this->draught ? (float) $this->draught : null,
            ]),

            'ultima_posicao' => $this->when($this->last_latitude && $this->last_longitude, [
                'latitude'   => (float) $this->last_latitude,
                'longitude'  => (float) $this->last_longitude,
                'velocidade' => $this->last_speed ? (float) $this->last_speed : null,
                'rumo'       => $this->last_course ? (float) $this->last_course : null,
                'timestamp'  => $this->last_seen_at?->toIso8601String(),
            ]),

            'destino' => $this->destination,
            'eta'     => $this->eta?->toIso8601String(),

            'primeiro_avistamento' => $this->first_seen_at?->toIso8601String(),
            'ultimo_avistamento'   => $this->last_seen_at?->toIso8601String(),

            '_links' => [
                'self'      => "/api/v1/vessels/{$this->mmsi}",
                'positions' => "/api/v1/vessels/{$this->mmsi}/positions",
            ],
        ];
    }
}
