<?php

declare(strict_types=1);

namespace App\Events\AIS;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;

/**
 * Evento disparado quando o status do receiver muda.
 */
class ReceiverStatusChanged implements ShouldBroadcast
{
    /**
     * @param string      $status    Novo status do receiver
     * @param string|null $antennaId Identificador da antena (opcional)
     */
    public function __construct(
        public string $status,
        public ?string $antennaId = null,
    ) {}

    public function broadcastOn(): array
    {
        return [new Channel('ais-status')];
    }
}
