<?php

declare(strict_types=1);

namespace App\Services\AIS;

/**
 * Interface para servico de parsing de mensagens AIS.
 *
 * Define contrato para comunicacao com parser Python (pyais)
 * via IPC JSON sobre STDIN/STDOUT.
 */
interface ParserServiceInterface
{
    /**
     * Decodifica uma unica mensagem AIS/NMEA.
     *
     * Envia mensagem para worker Python e aguarda resposta
     * com campos decodificados ou erro.
     *
     * @param string $rawNmea Sentenca NMEA crua (ex: !AIVDM,1,1,,A,...)
     *
     * @return array{
     *     id: string,
     *     success: bool,
     *     data?: array{
     *         msg_type: int,
     *         mmsi: string,
     *         lat?: float,
     *         lon?: float,
     *         speed?: float,
     *         course?: float,
     *         heading?: int,
     *         status?: int,
     *         shipname?: string,
     *         destination?: string,
     *         ...
     *     },
     *     error?: string,
     *     error_code?: string
     * }
     */
    public function parse(string $rawNmea): array;

    /**
     * Decodifica multiplas mensagens AIS em batch.
     *
     * Mais eficiente que chamar parse() multiplas vezes
     * pois usa uma unica requisicao IPC.
     *
     * @param array<array{id: string, raw: string}> $messages Lista de mensagens
     *
     * @return array{
     *     id: string,
     *     success: bool,
     *     data: array{
     *         results: array<array{
     *             id: string,
     *             success: bool,
     *             data?: array,
     *             error?: string
     *         }>,
     *         processed: int,
     *         succeeded: int,
     *         failed: int
     *     }
     * }
     */
    public function parseBatch(array $messages): array;

    /**
     * Retorna status de saude dos workers Python.
     *
     * Util para monitoramento e debugging do pool de workers.
     *
     * @return array<int, array{
     *     running: bool,
     *     pid: int|null,
     *     requests: int,
     *     started_at: string,
     *     python_stats?: array{
     *         status: string,
     *         pid: int,
     *         uptime_seconds: int,
     *         messages_processed: int,
     *         messages_failed: int
     *     },
     *     error?: string
     * }>
     */
    public function getWorkersHealth(): array;

    /**
     * Encerra todos os workers Python graciosamente.
     *
     * Envia comando 'shutdown' para cada worker e aguarda
     * finalizacao. Workers que nao respondem sao forcados a parar.
     */
    public function shutdown(): void;

    /**
     * Verifica se ao menos um worker esta disponivel.
     *
     * @return bool True se ha worker pronto para processar
     */
    public function isAvailable(): bool;

    /**
     * Retorna contagem de workers ativos.
     *
     * @return int Numero de workers rodando
     */
    public function getActiveWorkerCount(): int;
}
