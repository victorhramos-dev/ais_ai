<?php

declare(strict_types=1);

namespace App\Services\AIS;

use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use JsonException;
use RuntimeException;
use Throwable;

/**
 * Servico de parsing AIS usando workers Python (pyais).
 *
 * Gerencia pool de subprocessos Python para decodificacao
 * de mensagens AIS/NMEA via protocolo JSON IPC.
 *
 * Usa proc_open para comunicacao bidirecional via STDIN/STDOUT.
 */
class ParserService implements ParserServiceInterface
{
    /** Prefixo para logs do servico */
    private const LOG_PREFIX = 'AIS Parser';

    /** Tempo maximo de espera por resposta (segundos) */
    private const DEFAULT_TIMEOUT = 5;

    /** Numero padrao de workers */
    private const DEFAULT_WORKER_COUNT = 2;

    /** Intervalo de polling para resposta (microsegundos) */
    private const POLL_INTERVAL_US = 1000;

    /** @var array<int, array{proc: resource, pipes: array, index: int, busy: bool, requests: int, started_at: Carbon}> */
    private array $workers = [];

    /** @var int Numero de workers a manter */
    private int $workerCount;

    /** @var string Caminho para script Python */
    private string $pythonScript;

    /** @var string Caminho para executavel Python */
    private string $pythonPath;

    /** @var int Timeout para comandos IPC */
    private int $timeout;

    /** @var int Indice do proximo worker (round-robin) */
    private int $currentWorker = 0;

    /** @var bool Flag indicando se servico foi inicializado */
    private bool $initialized = false;

    /**
     * Construtor do servico de parser.
     *
     * Inicializa parametros de configuracao do arquivo config/ais.php:
     * - ais.parser.worker_count: numero de workers Python
     * - ais.parser.python_path: caminho do executavel Python
     * - ais.parser.script_path: caminho do script ais_parser.py
     * - ais.parser.timeout: timeout para comandos IPC (segundos)
     */
    public function __construct()
    {
        $this->workerCount = (int) config('ais.parser.worker_count', self::DEFAULT_WORKER_COUNT);
        $this->pythonPath = (string) config('ais.parser.python_path', 'python3');
        $this->pythonScript = (string) config('ais.parser.script_path', base_path('python/ais_parser.py'));
        $this->timeout = (int) config('ais.parser.timeout', self::DEFAULT_TIMEOUT);
    }

    /**
     * Destrutor - encerra workers quando servico e destruido.
     */
    public function __destruct()
    {
        $this->shutdown();
    }

    /**
     * {@inheritdoc}
     */
    public function parse(string $rawNmea): array
    {
        $worker = $this->getAvailableWorker();

        return $this->sendCommand($worker['index'], [
            'command' => 'parse',
            'data'    => ['raw' => $rawNmea],
        ]);
    }

    /**
     * {@inheritdoc}
     */
    public function parseBatch(array $messages): array
    {
        $worker = $this->getAvailableWorker();

        return $this->sendCommand($worker['index'], [
            'command' => 'batch',
            'data'    => ['messages' => $messages],
        ]);
    }

    /**
     * {@inheritdoc}
     */
    public function getWorkersHealth(): array
    {
        $this->ensureInitialized();
        $health = [];

        /**
         * BLOCO: Verificação de saúde de cada worker
         *
         * Para cada worker verificamos:
         * - Processo está rodando?
         * - Quantas requisições processou?
         * - Quando foi iniciado?
         *
         * Workers que não estão rodando são marcados
         * como 'running' => false com reason do erro.
         */
        foreach ($this->workers as $index => $worker) {
            $isRunning = $this->isProcRunning($worker['proc']);

            if ($isRunning) {
                $response = $this->sendCommand($index, [
                    'command' => 'health',
                    'data'    => [],
                ]);

                $health[$index] = [
                    'running'      => true,
                    'pid'          => $this->getProcPid($worker['proc']),
                    'requests'     => $worker['requests'],
                    'started_at'   => $worker['started_at']->toIso8601String(),
                    'python_stats' => $response['data'] ?? null,
                ];
            } else {
                $health[$index] = [
                    'running'    => false,
                    'pid'        => null,
                    'requests'   => $worker['requests'],
                    'started_at' => $worker['started_at']->toIso8601String(),
                    'error'      => 'Process not running',
                ];
            }
        }

        return $health;
    }

    /**
     * {@inheritdoc}
     */
    public function shutdown(): void
    {
        if (! $this->initialized) {
            return;
        }

        // Verifica se logging está disponível (pode não estar durante teardown de testes)
        $canLog = app()->bound('log');

        if ($canLog) {
            Log::info(self::LOG_PREFIX . ': Encerrando todos os workers');
        }

        /**
         * BLOCO: Encerramento gracioso de todos os workers
         *
         * Para cada worker:
         * 1. Enviamos comando 'shutdown' via IPC
         * 2. Aguardamos 100ms para encerramento gracioso
         * 3. Se não encerrou, forçamos parada
         *
         * O shutdown gracioso permite que o Python
         * limpe recursos e encerre corretamente.
         */
        foreach ($this->workers as $index => $worker) {
            if ($this->isProcRunning($worker['proc'])) {
                try {
                    // Envia comando shutdown
                    $this->sendCommand($index, [
                        'command' => 'shutdown',
                        'data'    => [],
                    ]);

                    // Aguarda breve para encerramento gracioso
                    usleep(100000); // 100ms
                } catch (Throwable $e) {
                    if ($canLog) {
                        Log::warning(self::LOG_PREFIX . ": Forcando parada do worker {$index}");
                    }
                }
            }

            $this->closeWorker($index);
        }

        $this->workers = [];
        $this->initialized = false;

        if ($canLog) {
            Log::info(self::LOG_PREFIX . ': Todos os workers encerrados');
        }
    }

    /**
     * {@inheritdoc}
     */
    public function isAvailable(): bool
    {
        $this->ensureInitialized();

        foreach ($this->workers as $worker) {
            if ($this->isProcRunning($worker['proc']) && ! $worker['busy']) {
                return true;
            }
        }

        return false;
    }

    /**
     * {@inheritdoc}
     */
    public function getActiveWorkerCount(): int
    {
        if (! $this->initialized) {
            return 0;
        }

        $count = 0;
        foreach ($this->workers as $worker) {
            if ($this->isProcRunning($worker['proc'])) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Inicializa pool de workers sob demanda (lazy initialization).
     */
    private function ensureInitialized(): void
    {
        if ($this->initialized) {
            return;
        }

        $this->initializeWorkers();
        $this->initialized = true;
    }

    /**
     * Cria todos os workers do pool.
     */
    private function initializeWorkers(): void
    {
        for ($i = 0; $i < $this->workerCount; $i++) {
            $this->workers[$i] = $this->createWorker($i);
        }

        Log::info(self::LOG_PREFIX . ': Pool inicializado', [
            'worker_count' => $this->workerCount,
            'python_path'  => $this->pythonPath,
            'script_path'  => $this->pythonScript,
        ]);
    }

    /**
     * Cria um novo worker Python usando proc_open para IPC bidirecional.
     *
     * @param int $index Indice do worker no pool
     *
     * @return array{proc: resource|false, pipes: array, index: int, busy: bool, requests: int, started_at: Carbon}
     */
    private function createWorker(int $index): array
    {
        $descriptorspec = [
            0 => ['pipe', 'r'],  // STDIN - pipe para escrita
            1 => ['pipe', 'w'],  // STDOUT - pipe para leitura
            2 => ['pipe', 'w'],  // STDERR - pipe para leitura (logs de erro)
        ];

        $command = escapeshellcmd($this->pythonPath) . ' ' . escapeshellarg($this->pythonScript);

        $proc = proc_open($command, $descriptorspec, $pipes);

        if (is_resource($proc)) {
            // Configura pipes como non-blocking para leitura
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);

            Log::info(self::LOG_PREFIX . ": Worker {$index} iniciado", [
                'pid' => $this->getProcPid($proc),
            ]);
        } else {
            Log::error(self::LOG_PREFIX . ": Falha ao iniciar worker {$index}");
            $pipes = [];
        }

        return [
            'proc'       => $proc,
            'pipes'      => $pipes,
            'index'      => $index,
            'busy'       => false,
            'requests'   => 0,
            'started_at' => Carbon::now(),
        ];
    }

    /**
     * Obtem PID do processo.
     */
    private function getProcPid($proc): ?int
    {
        if (! is_resource($proc)) {
            return null;
        }
        $status = proc_get_status($proc);

        return $status['pid'] ?? null;
    }

    /**
     * Verifica se processo esta rodando.
     */
    private function isProcRunning($proc): bool
    {
        if (! is_resource($proc)) {
            return false;
        }
        $status = proc_get_status($proc);

        return $status['running'] ?? false;
    }

    /**
     * Obtem proximo worker disponivel usando round-robin.
     *
     * Reinicia workers mortos automaticamente. Se todos estiverem
     * ocupados, retorna o proximo na fila (esperara liberacao).
     *
     * @return array{proc: resource, pipes: array, index: int, busy: bool, requests: int, started_at: Carbon}
     */
    private function getAvailableWorker(): array
    {
        $this->ensureInitialized();

        for ($i = 0; $i < $this->workerCount; $i++) {
            $index = ($this->currentWorker + $i) % $this->workerCount;

            if (! $this->isProcRunning($this->workers[$index]['proc'])) {
                Log::warning(self::LOG_PREFIX . ": Worker {$index} morto, reiniciando");
                $this->closeWorker($index);
                $this->workers[$index] = $this->createWorker($index);
            }

            if (! $this->workers[$index]['busy']) {
                $this->workers[$index]['busy'] = true;
                $this->currentWorker = ($index + 1) % $this->workerCount;

                return $this->workers[$index];
            }
        }

        Log::debug(self::LOG_PREFIX . ': Todos workers ocupados, aguardando');
        $index = $this->currentWorker;
        $this->currentWorker = ($index + 1) % $this->workerCount;

        return $this->workers[$index];
    }

    /**
     * Fecha worker e seus pipes.
     */
    private function closeWorker(int $index): void
    {
        if (! isset($this->workers[$index])) {
            return;
        }

        $worker = $this->workers[$index];

        // Fecha pipes
        foreach ($worker['pipes'] as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }

        // Encerra processo
        if (is_resource($worker['proc'])) {
            proc_terminate($worker['proc']);
            proc_close($worker['proc']);
        }
    }

    /**
     * BLOCO: Envio de comando JSON para worker Python
     *
     * Implementa protocolo IPC bidirecional:
     * 1. Envia comando JSON via STDIN do worker
     * 2. Aguarda resposta via STDOUT com timeout
     * 3. Retorna resposta parseada ou erro
     *
     * O protocolo usa request ID para correlacionar
     * requests e responses (race condition protection).
     */
    private function sendCommand(int $workerIndex, array $command): array
    {
        $worker = &$this->workers[$workerIndex];
        $requestId = $command['id'] ?? Str::uuid()->toString();
        $command['id'] = $requestId;

        try {
            /**
             * BLOCO: Verificação de saúde do worker
             *
             * Antes de enviar, verificamos se:
             * - Processo ainda está rodando
             * - Pipes estão disponíveis
             *
             * Se qualquer condição falhar, lançamos exceção.
             */
            if (! is_resource($worker['proc']) || ! $this->isProcRunning($worker['proc'])) {
                throw new RuntimeException('Worker process not running');
            }

            $stdin = $worker['pipes'][0] ?? null;
            $stdout = $worker['pipes'][1] ?? null;

            if (! is_resource($stdin) || ! is_resource($stdout)) {
                throw new RuntimeException('Worker pipes not available');
            }

            // Envia comando via STDIN
            $json = json_encode($command, JSON_THROW_ON_ERROR) . "\n";
            fwrite($stdin, $json);
            fflush($stdin);

            // Aguarda resposta com timeout
            $startTime = microtime(true);
            $buffer = '';

            /**
             * BLOCO: Loop de leitura de resposta
             *
             * Lemos do STDOUT em chunks de 64KB até:
             * - Receber resposta completa (delimitada por \n)
             * - Timeout atingido
             *
             * O buffer acumula dados até encontrar newline,
             * então parseamos a resposta JSON.
             */
            while ((microtime(true) - $startTime) < $this->timeout) {
                $output = fread($stdout, 65536);
                if ($output !== false && $output !== '') {
                    $buffer .= $output;
                }

                if (str_contains($buffer, "\n")) {
                    $lines = explode("\n", $buffer);

                    /**
                     * BLOCO: Processamento de linhas recebidas
                     *
                     * Pode haver múltiplas linhas no buffer
                     * (outros requests, logs, etc).
                     * Procuramos pela resposta do nosso request ID.
                     */
                    foreach ($lines as $line) {
                        $line = trim($line);
                        if (empty($line)) {
                            continue;
                        }

                        try {
                            $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);

                            if (($decoded['id'] ?? null) === $requestId) {
                                $worker['requests']++;

                                return $decoded;
                            }
                        } catch (JsonException $e) {
                            continue;
                        }
                    }
                }

                usleep(self::POLL_INTERVAL_US);
            }

            throw new RuntimeException("Timeout apos {$this->timeout}s aguardando resposta");
        } catch (Throwable $e) {
            Log::error(self::LOG_PREFIX . ': Comando falhou', [
                'worker'  => $workerIndex,
                'command' => $command['command'] ?? 'unknown',
                'error'   => $e->getMessage(),
            ]);

            return [
                'id'         => $requestId,
                'success'    => false,
                'error'      => $e->getMessage(),
                'error_code' => 'PHP_ERROR',
            ];
        } finally {
            $worker['busy'] = false;
        }
    }
}
