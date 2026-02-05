<?php

declare(strict_types=1);

namespace App\Services\AIS;

use App\Events\AIS\MessageBatchInserted;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Servico de buffer para acumulacao de mensagens AIS.
 *
 * Implementa estrategia de batch processing:
 * - Acumula mensagens ate limite de tamanho (50) OU
 * - Acumula mensagens ate limite de tempo (2 segundos)
 * - Faz flush automatico quando condicoes sao atingidas
 */
class MessageBufferService implements MessageBufferServiceInterface
{
    private const DEFAULT_MAX_SIZE = 50;

    private const DEFAULT_MAX_AGE_SECONDS = 2.0;

    private array $buffer = [];

    private int $maxSize;

    private float $maxAgeSeconds;

    private float $lastFlushTime;

    private int $totalFlushed = 0;

    private int $totalInserted = 0;

    private int $totalDuplicates = 0;

    /**
     * Construtor do servico de buffer.
     *
     * Inicializa parametros de configuracao:
     * - ais.receiver.buffer_size: maximo de mensagens antes do flush
     * - ais.receiver.buffer_timeout: maximo de segundos antes do flush
     */
    public function __construct()
    {
        $this->maxSize = (int) config('ais.receiver.buffer_size', self::DEFAULT_MAX_SIZE);
        $this->maxAgeSeconds = (float) config('ais.receiver.buffer_timeout', self::DEFAULT_MAX_AGE_SECONDS);
        $this->lastFlushTime = microtime(true);
    }

    /**
     * Adiciona mensagem ao buffer.
     *
     * @param array $message Mensagem AIS formatada
     *
     * @return bool True se flush foi executado, false se so adicionou
     */
    public function add(array $message): bool
    {
        $this->buffer[] = $message;

        if ($this->shouldFlush()) {
            $this->flush();

            return true;
        }

        return false;
    }

    public function shouldFlush(): bool
    {
        /**
         * BLOCO: Condições para flush do buffer
         *
         * O flush é disparado quando QUALQUER condição for satisfeita:
         *
         * 1. Buffer vazio: Não há dados para flush (early return)
         *
         * 2. Limite de tamanho: Atingiu máximo configurado (50 msgs).
         *    Batch insert é mais eficiente com mais mensagens.
         *
         * 3. Timeout: Tempo máximo atingido desde último flush.
         *    Garante latência máxima de ~2 segundos para dados.
         *
         * A verificação de buffer vazio primeiro otimiza o caso comum
         * (buffer vazio = nenhum cálculo necessário).
         */
        if (empty($this->buffer)) {
            return false;
        }

        if (count($this->buffer) >= $this->maxSize) {
            return true;
        }

        $age = microtime(true) - $this->lastFlushTime;
        if ($age >= $this->maxAgeSeconds) {
            return true;
        }

        return false;
    }

    public function flush(): int
    {
        if (empty($this->buffer)) {
            return 0;
        }

        $messages = $this->buffer;
        $this->buffer = [];
        $this->lastFlushTime = microtime(true);
        $this->totalFlushed++;

        try {
            $inserted = $this->batchInsert($messages);
            $this->totalInserted += $inserted;
            $this->totalDuplicates += (count($messages) - $inserted);

            Log::debug('AIS Buffer: Flushed', [
                'total'      => count($messages),
                'inserted'   => $inserted,
                'duplicates' => count($messages) - $inserted,
            ]);

            /**
             * BLOCO: Disparo de evento para listeners
             *
             * O evento MessageBatchInserted notifica subscribers
             * (WebSocket, outros serviços) sobre novas mensagens.
             *
             * Só disparamos se houve inserção real (> 0).
             * Evita eventos vazios que podem poluir logs.
             */
            if ($inserted > 0) {
                event(new MessageBatchInserted($inserted));
            }

            return $inserted;
        } catch (Exception $e) {
            /**
             * BLOCO: Recuperação de erro no flush
             *
             * Se o batch insert falhar:
             * 1. Logamos o erro para investigação
             * 2. Recolocamos mensagens no buffer (frente da fila)
             * 3. Re-lançamos exceção para caller decidir retry
             *
             * Recolocar no início preserva a ordem das mensagens
             * e garante que serão processadas novamente.
             */
            Log::error('AIS Buffer: Flush failed', [
                'error'         => $e->getMessage(),
                'message_count' => count($messages),
            ]);

            $this->buffer = array_merge($messages, $this->buffer);

            throw $e;
        }
    }

    public function forceFlush(): int
    {
        return $this->flush();
    }

    public function getStats(): array
    {
        return [
            'buffer_size'         => count($this->buffer),
            'max_size'            => $this->maxSize,
            'max_age_seconds'     => $this->maxAgeSeconds,
            'seconds_since_flush' => microtime(true) - $this->lastFlushTime,
            'total_flushes'       => $this->totalFlushed,
            'total_inserted'      => $this->totalInserted,
            'total_duplicates'    => $this->totalDuplicates,
        ];
    }

    public function clear(): void
    {
        $this->buffer = [];
    }

    private function batchInsert(array $messages): int
    {
        if (empty($messages)) {
            return 0;
        }

        $values = [];
        $bindings = [];

        /**
         * BLOCO: Construção de bindings para batch insert
         *
         * Para cada mensagem, criamos placeholders (?) e bindings.
         * Usamos prepared statements para:
         * - Prevenir SQL injection
         * - Otimizar performance (parse uma vez, exec muitas)
         *
         * Os bindings incluem todos os campos da mensagem AIS:
         * - hash, raw, type, mmsi (identificação)
         * - payload (dados parseados em JSONB)
         * - posição e navegação (opcionais)
         * - antenna_id (origem da mensagem)
         */
        foreach ($messages as $msg) {
            $values[] = '(?, ?, ?, ?, ?::jsonb, ?, ?, ?, ?, ?, ?, ?)';

            $bindings = array_merge($bindings, [
                $msg['hash'],
                $msg['raw'],
                $msg['type'],
                $msg['mmsi'],
                json_encode($msg['payload']),
                $msg['latitude'] ?? null,
                $msg['longitude'] ?? null,
                $msg['speed'] ?? null,
                $msg['course'] ?? null,
                $msg['heading'] ?? null,
                $msg['nav_status'] ?? null,
                $msg['antenna_id'] ?? null,
            ]);
        }

        /*
         * BLOCO: SQL batch insert com deduplicação PostgreSQL
         *
         * ON CONFLICT (message_hash, received_at) DO NOTHING:
         *
         * - message_hash: identifica mensagem única (deduplicação 3ª camada)
         * - received_at: particiona dados por mês automaticamente
         * - DO NOTHING: ignora duplicatas sem erro
         *
         * PostgreSQL retorna apenas linhas realmente inseridas,
         * permitindo contar duplicatas: total - inserted.
         *
         * Benefits do batch insert:
         * - Reduz overhead de rede (1 query vs N queries)
         * - Diminui locks e contention no banco
         * - Melhora throughput de insert significativamente
         */
        $sql = '
            INSERT INTO ais_messages (
                message_hash, raw_message, message_type, mmsi, parsed_data,
                latitude, longitude, speed, course, heading, navigation_status, antenna_id
            )
            VALUES ' . implode(', ', $values) . '
            ON CONFLICT (message_hash, received_at) DO NOTHING
        ';

        $affected = DB::connection('ais')->affectingStatement($sql, $bindings);

        return $affected;
    }
}
