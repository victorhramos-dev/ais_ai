<?php

declare(strict_types=1);

namespace App\Services\AIS;

use Exception;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

class DeduplicationService implements DeduplicationServiceInterface
{
    private const RECENT_KEY_PREFIX = 'ais:dedup:';

    private const BLOOM_KEY = 'ais:bloom:messages';

    private const STATS_KEY = 'ais:dedup:stats';

    private int $recentTtl;

    private int $bloomCapacity;

    private float $bloomErrorRate;

    public function __construct()
    {
        $this->recentTtl = (int) config('ais.dedup.recent_ttl', 300);
        $this->bloomCapacity = (int) config('ais.dedup.bloom_capacity', 5000000);
        $this->bloomErrorRate = (float) config('ais.dedup.bloom_error_rate', 0.0001);
    }

    public function generateHash(string $rawNmea): string
    {
        $normalized = trim($rawNmea);
        $normalized = strtolower($normalized);

        /**
         * BLOCO: Remoção de tag block da mensagem NMEA
         *
         * Tag blocks são metadados opcionais que precedem a sentença AIS.
         * Exemplo: \s:2573135,c:1671620143*0B\!AIVDM,1,1,,A,13HOI...
         *
         * O tag block deve ser removido porque:
         * - Contém timestamps que variam entre pods
         * - Gera hashes diferentes para mesma mensagem
         * - Não faz parte do payload AIS original
         *
         * Passos:
         * 1. Verifica se começa com \
         * 2. Procura posição do ! ou $ (início da sentença AIS)
         * 3. Extrai substring a partir dessa posição
         */
        if (str_starts_with($normalized, '\\')) {
            $pos = strpos($normalized, '!');
            if ($pos === false) {
                $pos = strpos($normalized, '$');
            }
            if ($pos !== false) {
                $normalized = substr($normalized, $pos);
            }
        }

        return substr(hash('sha256', $normalized), 0, 32);
    }

    public function isDuplicate(string $messageHash): bool
    {
        Redis::hincrby(self::STATS_KEY, 'checked', 1);

        $key = self::RECENT_KEY_PREFIX . $messageHash;

        /**
         * BLOCO: Verificação de duplicata na Camada 1 (Redis SET NX)
         *
         * Redis SET NX retorna:
         * - OK (null em modo Status) para chave nova -> não é duplicata
         * - null para chave existente -> é duplicata
         *
         * O comportamento varia entre drivers Redis:
         * - predis: retorna Status("OK") para novo, null para existente
         * - phpredis: retorna true para novo, false para existente
         *
         * Tratamos ambos os casos para compatibilidade.
         */
        $result = Redis::command('set', [$key, '1', 'EX', $this->recentTtl, 'NX']);

        // Verifica se a chave já existia (é duplicata)
        // predis: $result === null | phpredis: $result === false
        if ($result === null || $result === false) {
            // Chave já existia - é duplicata
            Redis::hincrby(self::STATS_KEY, 'duplicates_layer1', 1);
            Log::debug('AIS Dedup: Layer 1 duplicate', ['hash' => $messageHash]);

            return true;
        }

        /**
         * BLOCO: Camada 2 - Bloom Filter para histórico estendido
         *
         * O Bloom Filter armazena hashes de mensagens antigas (> TTL do Redis).
         * Permite detectar duplicatas mesmo após o TTL do Redis expirar.
         *
         * BF.ADD retorna:
         * - 1: item adicionado recentemente (nova mensagem)
         * - 0: item provavelmente já existia (possível duplicata histórica)
         *
         * Nota: Bloom Filter tem taxa de falsos positivos (~0.01%).
         * Por isso informamos como "probable duplicate" nos logs.
         */
        try {
            $bloomResult = Redis::rawCommand('BF.ADD', self::BLOOM_KEY, $messageHash);

            if ($bloomResult === 0) {
                Redis::hincrby(self::STATS_KEY, 'bloom_probable_dups', 1);
                Log::debug('AIS Dedup: Bloom filter hit (possible historical dup)', [
                    'hash' => $messageHash,
                ]);
            }
        } catch (Exception $e) {
            Log::warning('AIS Dedup: Bloom filter error', ['error' => $e->getMessage()]);
        }

        return false;
    }

    public function initializeBloomFilter(): void
    {
        /**
         * BLOCO: Inicialização do Bloom Filter (idempotente)
         *
         * O Bloom Filter é inicializado apenas uma vez.
         * Verificamos se já existe antes de criar.
         *
         * RF.RESERVE configura:
         * - error_rate: taxa de falsos positivos (0.0001 = 0.01%)
         * - capacity: número máximo de itens (5M padrão)
         *
         * Error rate mais baixo requer mais memória.
         * Escolhemos 0.01% como compromisso entre memória e precisão.
         */
        try {
            $exists = Redis::rawCommand('EXISTS', self::BLOOM_KEY);

            if (! $exists) {
                Redis::rawCommand(
                    'BF.RESERVE',
                    self::BLOOM_KEY,
                    (string) $this->bloomErrorRate,
                    (string) $this->bloomCapacity,
                );

                Log::info('AIS Dedup: Bloom filter initialized', [
                    'capacity'   => $this->bloomCapacity,
                    'error_rate' => $this->bloomErrorRate,
                ]);
            }
        } catch (Exception $e) {
            /**
             * BLOCO: Tratamento de erro na inicialização
             *
             * Alguns drivers Redis podem lançar exceção se o filtro
             * já existe (KEYSUITE). Tratamos como warning, não erro.
             */
            if (! str_contains($e->getMessage(), 'item exists')) {
                Log::error('AIS Dedup: Failed to initialize bloom filter', [
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    public function getStats(): array
    {
        $stats = Redis::hgetall(self::STATS_KEY);

        /**
         * BLOCO: Coleta de estatísticas do Bloom Filter
         *
         * BF.INFO retorna array com métricas do filtro:
         * - Capacity: capacidade máxima
         * - Number of items inserted: itens atuais
         * - Expansions: número de expansões
         *
         * Nem todos os drivers Redis retornam essas informações.
         * Tratamos gracefully quando a info não está disponível.
         */
        $bloomInfo = [];

        try {
            $info = Redis::rawCommand('BF.INFO', self::BLOOM_KEY);
            if (is_array($info)) {
                $bloomInfo = $this->parseBloomInfo($info);
            }
        } catch (Exception $e) {
            // Bloom filter pode não estar inicializado - ignoramos
        }

        return [
            'checked'             => (int) ($stats['checked'] ?? 0),
            'duplicates_layer1'   => (int) ($stats['duplicates_layer1'] ?? 0),
            'bloom_probable_dups' => (int) ($stats['bloom_probable_dups'] ?? 0),
            'bloom_capacity'      => $bloomInfo['Capacity'] ?? $this->bloomCapacity,
            'bloom_size'          => $bloomInfo['Number of items inserted'] ?? 0,
        ];
    }

    private function parseBloomInfo(array $info): array
    {
        $result = [];
        for ($i = 0; $i < count($info); $i += 2) {
            if (isset($info[$i + 1])) {
                $result[$info[$i]] = $info[$i + 1];
            }
        }

        return $result;
    }
}
