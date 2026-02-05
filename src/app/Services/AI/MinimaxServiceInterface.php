<?php

declare(strict_types=1);

namespace App\Services\AI;

use RuntimeException;

/**
 * Interface para serviço de integração com API Minimax.io.
 *
 * Define contrato para comunicação com LLM para análise
 * de tráfego marítimo AIS.
 */
interface MinimaxServiceInterface
{
    /**
     * Envia prompt para análise e retorna resposta processada.
     *
     * @param string $prompt Prompt formatado com contexto AIS
     *
     * @throws RuntimeException Se todas as tentativas falharem
     *
     * @return array{
     *     dados: array,
     *     resposta_bruta: string,
     *     tempo_ms: int,
     *     modelo_usado: string
     * }
     */
    public function analisar(string $prompt): array;

    /**
     * Retorna o modelo sendo utilizado.
     */
    public function getModel(): string;
}
