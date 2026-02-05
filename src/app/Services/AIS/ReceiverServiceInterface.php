<?php

declare(strict_types=1);

namespace App\Services\AIS;

use RuntimeException;

/**
 * Interface para servico de conexao com antenas AIS.
 *
 * Define contrato para conexao TCP/UDP com antenas,
 * recebimento de mensagens NMEA e gerenciamento de conexao.
 */
interface ReceiverServiceInterface
{
    /**
     * @param string $host     Hostname ou IP da antena
     * @param int    $port     Porta de conexao
     * @param string $protocol Protocolo: 'TCP' ou 'UDP'
     *
     * @throws RuntimeException Se conexao falhar
     */
    public function connect(string $host, int $port, string $protocol = 'TCP'): void;

    /**
     * @return string|null Sentenca NMEA ou null se timeout/sem dados
     */
    public function receive(): ?string;

    public function disconnect(): void;

    public function isConnected(): bool;

    /**
     * @return array{
     *     connected: bool,
     *     host: string|null,
     *     port: int|null,
     *     protocol: string|null,
     *     bytes_received: int,
     *     messages_received: int,
     *     reconnect_attempts: int
     * }
     */
    public function getStats(): array;

    public function resetStats(): void;
}
