<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Events\AIS\ReceiverStatusChanged;
use App\Models\Antenna;
use App\Models\Vessel;
use App\Services\AIS\AnalysisTriggerServiceInterface;
use App\Services\AIS\DeduplicationServiceInterface;
use App\Services\AIS\MessageBufferServiceInterface;
use App\Services\AIS\ParserServiceInterface;
use App\Services\AIS\ReceiverServiceInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Redis;

class AISListenCommand extends Command
{
    private const STATUS_KEY = 'ais:receiver:status';

    private const PAUSE_KEY = 'ais:receiver:paused';

    private const STATS_INTERVAL = 10;

    protected $signature = 'ais:listen
        {--antenna= : Antenna UUID}
        {--host= : Override antenna host}
        {--port= : Override antenna port}
        {--protocol=TCP : Protocol (TCP/UDP)}';

    protected $description = 'Listen for AIS messages from antenna';

    private bool $shouldRun = true;

    private ?Antenna $antenna = null;

    private int $messagesProcessed = 0;

    private int $duplicatesSkipped = 0;

    private int $parseErrors = 0;

    public function __construct(
        private ReceiverServiceInterface $receiver,
        private DeduplicationServiceInterface $dedup,
        private ParserServiceInterface $parser,
        private MessageBufferServiceInterface $buffer,
        private AnalysisTriggerServiceInterface $analysisTrigger,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->registerSignalHandlers();
        $this->loadAntennaConfig();

        $this->dedup->initializeBloomFilter();

        $this->connect();

        $this->info('AIS Receiver started. Press Ctrl+C to stop.');
        $this->updateStatus('online');

        $this->receiveLoop();

        $this->shutdown();

        return 0;
    }

    private function loadAntennaConfig(): void
    {
        $antennaId = $this->option('antenna');

        if ($antennaId) {
            $this->antenna = Antenna::find($antennaId);

            if (! $this->antenna) {
                $this->error("Antenna not found: {$antennaId}");
                exit(1);
            }
        }
    }

    private function connect(): void
    {
        $host = $this->option('host')
            ?? $this->antenna?->host
            ?? config('ais.antenna.host', '127.0.0.1');

        $port = $this->option('port')
            ?? $this->antenna?->port
            ?? config('ais.antenna.port', 5001);

        $protocol = $this->option('protocol')
            ?? $this->antenna?->protocol
            ?? 'TCP';

        $this->info("Connecting to {$host}:{$port} ({$protocol})...");

        $this->receiver->connect($host, (int) $port, $protocol);

        $this->info('Connected!');
    }

    private function receiveLoop(): void
    {
        $lastStatsTime = time();

        /**
         * BLOCO: Loop principal de recebimento de mensagens
         *
         * Este loop executa continuamente até receber sinal de parada.
         * A cada iteração:
         *
         * 1. Verifica se está em pausa (Redis flag)
         *    Útil para manutenção sem parar o receiver
         *
         * 2. Verifica se buffer precisa de flush
         *    Garante latência máxima (~2s) mesmo sem mensagens
         *
         * 3. Tenta receber mensagem do socket
         *    Timeout de 10ms para manter responsividade
         *
         * 4. Processa mensagem recebida
         *    Pipeline: dedup → parse → buffer → trigger
         *
         * 5. Log de estatísticas a cada 10 segundos
         *    Monitoramento operacional
         */
        while ($this->shouldRun) {
            if ($this->isPaused()) {
                $this->line('<comment>Receiver paused...</comment>');
                sleep(1);
                continue;
            }

            if ($this->buffer->shouldFlush()) {
                $this->buffer->flush();
            }

            $rawMessage = $this->receiver->receive();

            if ($rawMessage === null) {
                usleep(10000);
                continue;
            }

            $this->processMessage($rawMessage);

            if (time() - $lastStatsTime >= self::STATS_INTERVAL) {
                $this->printStats();
                $lastStatsTime = time();
            }
        }
    }

    private function processMessage(string $rawMessage): void
    {
        /**
         * BLOCO: Pipeline de processamento de mensagem AIS
         *
         * Fluxo completo:
         * 1. Gerar hash determinístico (para deduplicação)
         * 2. Verificar se é duplicata (Redis + Bloom)
         * 3. Parser mensagem (workers Python)
         * 4. Validar resultado do parser
         * 5. Criar estrutura de dados para inserção
         * 6. Adicionar ao buffer
         * 7. Disparar trigger de análise (se aplicável)
         * 8. Atualizar cache de vessel (tipos 5 e 24)
         * 9. Atualizar métricas da antenna
         */
        $hash = $this->dedup->generateHash($rawMessage);

        if ($this->dedup->isDuplicate($hash)) {
            $this->duplicatesSkipped++;

            return;
        }

        $parsed = $this->parser->parse($rawMessage);

        if (! $parsed['success']) {
            $this->parseErrors++;
            $this->line("<comment>Parse error: {$parsed['error']}</comment>");

            return;
        }

        $data = $parsed['data'];

        $message = [
            'hash'       => $hash,
            'raw'        => $rawMessage,
            'type'       => $data['msg_type'] ?? 0,
            'mmsi'       => $data['mmsi'] ?? '000000000',
            'payload'    => $data,
            'latitude'   => $data['lat'] ?? null,
            'longitude'  => $data['lon'] ?? null,
            'speed'      => $data['speed'] ?? null,
            'course'     => $data['course'] ?? null,
            'heading'    => $data['heading'] ?? null,
            'nav_status' => $data['status'] ?? null,
            'antenna_id' => $this->antenna?->id,
        ];

        $this->buffer->add($message);

        $this->analysisTrigger->onMessage();

        /**
         * BLOCO: Atualização de cache de vessel
         *
         * Mensagens tipos 5 (Static Data) e 24 (Class B Static)
         * contêm informações fixas do navio:
         * - Nome, callsign, tipo, IMO, destino
         *
         * Atualizamos o cache assincronamente para
         * não bloquear o pipeline de mensagens.
         */
        if (in_array($message['type'], [5, 24])) {
            $this->updateVesselCache($data);
        }

        $this->messagesProcessed++;

        /**
         * BLOCO: Atualização periódica de métricas da antenna
         *
         * A cada 100 mensagens processadas:
         * - Incrementamos contador messages_today
         * - Atualizamos timestamp last_message_at
         *
         * Útil para monitoring e health checks.
         */
        if ($this->antenna && $this->messagesProcessed % 100 === 0) {
            $this->antenna->increment('messages_today');
            $this->antenna->update(['last_message_at' => now()]);
        }
    }

    /**
     * BLOCO: Atualização assíncrona de cache de vessel
     *
     * Usa job assíncrono para não bloquear o receiver.
     * Dados do vessel são opcionais, então null é aceito.
     *
     * Campos atualizados:
     * - name: nome do navio
     * - callsign: sinal de identificação
     * - vessel_type: tipo/categoria do navio (código AIS)
     * - imo: número IMO (identificador único)
     * - destination: destino declarado
     * - last_seen_at: última vez que o vessel foi visto
     */
    private function updateVesselCache(array $data): void
    {
        dispatch(function () use ($data) {
            Vessel::updateOrCreate(
                ['mmsi' => $data['mmsi']],
                [
                    'name'         => $data['shipname'] ?? null,
                    'callsign'     => $data['callsign'] ?? null,
                    'vessel_type'  => $data['shiptype'] ?? null,
                    'imo'          => isset($data['imo']) ? (string) $data['imo'] : null,
                    'destination'  => $data['destination'] ?? null,
                    'last_seen_at' => now(),
                ],
            );
        })->onQueue('ais-vessels');
    }

    private function isPaused(): bool
    {
        return Redis::get(self::PAUSE_KEY) === 'true';
    }

    private function updateStatus(string $status): void
    {
        Redis::setex(self::STATUS_KEY, 3600, $status);

        if ($this->antenna) {
            $this->antenna->update([
                'status'            => $status,
                'last_heartbeat_at' => now(),
            ]);
        }

        event(new ReceiverStatusChanged($status, $this->antenna?->id));
    }

    private function printStats(): void
    {
        $bufferStats = $this->buffer->getStats();

        $this->line(sprintf(
            '<info>[%s]</info> Processed: %d | Duplicates: %d | Errors: %d | Buffer: %d/%d',
            now()->format('H:i:s'),
            $this->messagesProcessed,
            $this->duplicatesSkipped,
            $this->parseErrors,
            $bufferStats['buffer_size'],
            $bufferStats['max_size'],
        ));
    }

    /**
     * BLOCO: Registro de handlers de sinal
     *
     * Definimos comportamento para sinais do sistema:
     *
     * SIGTERM (15): Graceful shutdown
     * - Encerra o loop principal
     * - Faz flush do buffer
     * - Desconecta do socket
     * - Encerra graciosamente
     *
     * SIGINT (2): Ctrl+C
     * - Mesmo comportamento que SIGTERM
     * - Interrupção pelo usuário
     *
     * SIGHUP (1): Reload de configuração
     * - Recarrega configuração da antenna
     * - Reconecta se necessário
     *
     * pcntl_async_signals permite tratamento assíncrono.
     * pcntl_signal registra o handler para cada sinal.
     */
    private function registerSignalHandlers(): void
    {
        if (! extension_loaded('pcntl')) {
            return;
        }

        pcntl_async_signals(true);

        pcntl_signal(SIGTERM, function () {
            $this->info("\nReceived SIGTERM, shutting down...");
            $this->shouldRun = false;
        });

        pcntl_signal(SIGINT, function () {
            $this->info("\nReceived SIGINT, shutting down...");
            $this->shouldRun = false;
        });

        pcntl_signal(SIGHUP, function () {
            $this->info("\nReceived SIGHUP, reloading config...");
            $this->loadAntennaConfig();
        });
    }

    private function shutdown(): void
    {
        $this->info('Shutting down...');

        $flushed = $this->buffer->forceFlush();
        $this->info("Flushed {$flushed} remaining messages");

        $this->receiver->disconnect();

        $this->parser->shutdown();

        $this->updateStatus('offline');

        $this->printStats();

        $this->info('Shutdown complete.');
    }
}
