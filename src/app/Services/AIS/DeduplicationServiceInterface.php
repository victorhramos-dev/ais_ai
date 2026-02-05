<?php

declare(strict_types=1);

namespace App\Services\AIS;

/**
 * Interface para servico de deduplicacao de mensagens AIS.
 *
 * Define contrato para verificacao e remocao de mensagens duplicadas
 * usando estrategia de 3 camadas: Redis SET NX, Bloom Filter, PostgreSQL.
 */
interface DeduplicationServiceInterface
{
    public function generateHash(string $rawNmea): string;

    public function isDuplicate(string $messageHash): bool;

    public function initializeBloomFilter(): void;

    /**
     * @return array{checked: int, duplicates_layer1: int, bloom_probable_dups: int, bloom_capacity: int, bloom_size: int}
     */
    public function getStats(): array;
}
