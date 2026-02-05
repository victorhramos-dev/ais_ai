<?php

declare(strict_types=1);

namespace App\Http\Resources\AIS;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Resource para formatação de mensagem AIS na API.
 */
class MessageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'            => $this->id,
            'mmsi'          => $this->mmsi,
            'tipo_mensagem' => $this->message_type,
            'recebida_em'   => $this->received_at->toIso8601String(),

            'posicao' => $this->when($this->latitude && $this->longitude, [
                'latitude'  => (float) $this->latitude,
                'longitude' => (float) $this->longitude,
            ]),

            'navegacao' => $this->when(
                $this->speed !== null || $this->course !== null || $this->heading !== null,
                fn () => [
                    'velocidade' => $this->speed ? (float) $this->speed : null,
                    'rumo'       => $this->course ? (float) $this->course : null,
                    'heading'    => $this->heading,
                ],
            ),

            'status_navegacao' => $this->when($this->nav_status !== null, [
                'codigo'    => $this->nav_status,
                'descricao' => $this->getNavStatusDescription($this->nav_status),
            ]),

            '_links' => [
                'self'   => "/api/v1/messages/{$this->id}",
                'vessel' => "/api/v1/vessels/{$this->mmsi}",
            ],
        ];
    }

    /**
     * Retorna descricao do status de navegacao AIS.
     *
     * @param int|null $status Codigo do status de navegacao (0-15)
     *
     * @return string|null Descricao em ingles do status
     */
    private function getNavStatusDescription(?int $status): ?string
    {
        if ($status === null) {
            return null;
        }

        $statuses = [
            0  => 'Underway using engine',
            1  => 'At anchor',
            2  => 'Not under command',
            3  => 'Restricted maneuverability',
            4  => 'Constrained by her draught',
            5  => 'Moored',
            6  => 'Aground',
            7  => 'Fishing',
            8  => 'Underway sailing',
            15 => 'Not defined',
        ];

        return $statuses[$status] ?? null;
    }
}
