<?php

declare(strict_types=1);

namespace App\Services\AIS;

use Exception;

/**
 * Interface para serviço de buffer de mensagens AIS.
 *
 * O buffer acumula mensagens parsed e faz flush para o banco de dados
 * quando atinge o limite de tamanho (50 msgs) ou tempo (2 segundos).
 */
interface MessageBufferServiceInterface
{
    /**
     * Adiciona mensagem ao buffer.
     *
     * @param array $message Dados da mensagem parsed contendo:
     *                       - hash: string (hash único da mensagem)
     *                       - raw: string (mensagem NMEA original)
     *                       - type: int (tipo da mensagem AIS)
     *                       - mmsi: string (identificador do navio)
     *                       - payload: array (dados decodificados)
     *                       - latitude: float|null
     *                       - longitude: float|null
     *                       - speed: float|null
     *                       - course: float|null
     *                       - heading: int|null
     *                       - nav_status: int|null
     *                       - antenna_id: string|null
     *
     * @return bool True se o buffer foi flushado após adicionar
     */
    public function add(array $message): bool;

    /**
     * Verifica se o buffer deve ser flushado.
     *
     * Condições de flush:
     * - Buffer atingiu tamanho máximo (default: 50 mensagens)
     * - Tempo desde último flush excedeu limite (default: 2 segundos)
     *
     * @return bool True se deve fazer flush
     */
    public function shouldFlush(): bool;

    /**
     * Faz flush do buffer para o banco de dados.
     *
     * Utiliza batch INSERT com ON CONFLICT DO NOTHING para
     * evitar duplicatas e maximizar throughput.
     *
     * @throws Exception Se o insert falhar
     *
     * @return int Número de mensagens inseridas
     */
    public function flush(): int;

    /**
     * Força flush do buffer independente das condições.
     *
     * Útil para shutdown graceful e garantir que todas as
     * mensagens sejam persistidas.
     *
     * @return int Número de mensagens inseridas
     */
    public function forceFlush(): int;

    /**
     * Retorna estatísticas do buffer.
     *
     * @return array{
     *     buffer_size: int,
     *     max_size: int,
     *     max_age_seconds: float,
     *     seconds_since_flush: float,
     *     total_flushes: int,
     *     total_inserted: int,
     *     total_duplicates: int
     * }
     */
    public function getStats(): array;

    /**
     * Limpa o buffer sem fazer flush.
     *
     * ATENÇÃO: Mensagens no buffer serão perdidas.
     * Usar apenas em situações de emergência ou testes.
     */
    public function clear(): void;
}
