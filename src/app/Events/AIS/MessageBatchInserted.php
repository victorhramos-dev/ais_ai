<?php

declare(strict_types=1);

namespace App\Events\AIS;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;

/**
 * Evento disparado quando um batch de mensagens e inserido no banco.
 */
class MessageBatchInserted implements ShouldBroadcast
{
    /**
     * @param int $count Numero de mensagens inseridas no batch
     */
    public function __construct(
        public int $count,
    ) {}

    public function broadcastOn(): array
    {
        return [new Channel('ais-messages')];
    }
}
