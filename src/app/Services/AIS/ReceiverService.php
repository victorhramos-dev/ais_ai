<?php

declare(strict_types=1);

namespace App\Services\AIS;

use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Servico de conexao com antenas AIS via TCP/UDP.
 *
 * Gerencia conexoes socket com antenas receptoras de mensagens
 * NMEA/AIVDM, incluindo reconexao automatica com backoff exponencial.
 */
class ReceiverService implements ReceiverServiceInterface
{
    private const LOG_PREFIX = 'AIS Receiver';

    private const DEFAULT_TIMEOUT = 5;

    private const MAX_LINE_LENGTH = 1024;

    private const DEFAULT_MAX_RECONNECT = 10;

    private const DEFAULT_RECONNECT_DELAY = 5;

    private const MAX_RECONNECT_DELAY = 300;

    /** @var resource|null */
    private $socket = null;

    private ?string $host = null;

    private ?int $port = null;

    private ?string $protocol = null;

    private int $reconnectAttempts = 0;

    private int $maxReconnectAttempts;

    private int $baseReconnectDelay;

    private int $bytesReceived = 0;

    private int $messagesReceived = 0;

    /**
     * Construtor do servico de receiver.
     *
     * Inicializa parametros de configuracao do arquivo config/ais.php:
     * - ais.receiver.max_reconnect_attempts: limite de tentativas de reconexao
     * - ais.receiver.reconnect_delay: delay base entre tentativas (segundos)
     */
    public function __construct()
    {
        $this->maxReconnectAttempts = (int) config(
            'ais.receiver.max_reconnect_attempts',
            self::DEFAULT_MAX_RECONNECT,
        );
        $this->baseReconnectDelay = (int) config(
            'ais.receiver.reconnect_delay',
            self::DEFAULT_RECONNECT_DELAY,
        );
    }

    public function __destruct()
    {
        $this->close();
    }

    public function connect(string $host, int $port, string $protocol = 'TCP'): void
    {
        $this->host = $host;
        $this->port = $port;
        $this->protocol = strtoupper($protocol);

        $this->createSocket();
    }

    public function receive(): ?string
    {
        if (! $this->socket) {
            return null;
        }

        $line = @fgets($this->socket, self::MAX_LINE_LENGTH);

        /**
         * BLOCO: Tratamento de diferentes resultados de leitura
         *
         * fgets pode retornar:
         * - string: dados recebidos com sucesso
         * - false: erro ou EOF
         * - null: timeout (quando non-blocking)
         *
         * Em modo blocking, false indica EOF ou erro.
         * Precisamos distinguir usando stream_get_meta_data.
         */
        if ($line === false) {
            $meta = stream_get_meta_data($this->socket);

            /**
             * BLOCO: Análise de meta dados do socket
             *
             * timed_out: timeout de leitura atingido (não é erro, só sem dados)
             * eof: conexão fechada pelo servidor (encerra receiver)
             * other: erro desconhecido (trata como desconexão)
             */
            if ($meta['timed_out']) {
                return null;
            }

            if ($meta['eof']) {
                Log::warning(self::LOG_PREFIX . ': Conexao fechada pelo servidor');
                $this->handleDisconnect();

                return null;
            }

            return null;
        }

        $line = trim($line);

        /**
         * BLOCO: Validação de linha não-vazia
         *
         * Linhas vazias podem ocorrer em alguns servidores AIS.
         * Ignoramos para evitar processamento desnecessário.
         */
        if (empty($line)) {
            return null;
        }

        /**
         * BLOCO: Validação de formato NMEA
         *
         * Aceitamos dois formatos:
         * 1. !AIVDM ou !AIVDO: sentenças AIS padrão
         * 2. Tag blocks: \s:...\!AIVDM (com metadados)
         *
         * Qualquer outro formato é considerado inválido e ignorado.
         */
        if (! $this->isValidNmea($line)) {
            Log::debug(self::LOG_PREFIX . ': NMEA invalido ignorado', [
                'line' => substr($line, 0, 50),
            ]);

            return null;
        }

        $this->bytesReceived += strlen($line);
        $this->messagesReceived++;

        return $line;
    }

    public function disconnect(): void
    {
        $this->close();
        Log::info(self::LOG_PREFIX . ': Desconectado');
    }

    public function isConnected(): bool
    {
        return $this->socket !== null;
    }

    public function getStats(): array
    {
        return [
            'connected'          => $this->isConnected(),
            'host'               => $this->host,
            'port'               => $this->port,
            'protocol'           => $this->protocol,
            'bytes_received'     => $this->bytesReceived,
            'messages_received'  => $this->messagesReceived,
            'reconnect_attempts' => $this->reconnectAttempts,
        ];
    }

    public function resetStats(): void
    {
        $this->bytesReceived = 0;
        $this->messagesReceived = 0;
    }

    private function createSocket(): void
    {
        /**
         * BLOCO: Construção do endereço de conexão
         *
         * O formato do endereço varia conforme o protocolo:
         * - TCP: tcp://host:port (conexão orientada)
         * - UDP: udp://host:port (conexão datagrama)
         *
         * Usamos stream_socket_client que suporta ambos os protocolos.
         */
        $address = $this->protocol === 'UDP'
            ? "udp://{$this->host}"
            : "tcp://{$this->host}";

        /**
         * BLOCO: Configuração de socket com opções otimizadas
         *
         * TCP_NODELAY desabilita o algoritmo de Nagle,
         * reduzindo latência ao enviar pacotes imediatamente.
         * Útil para mensagens AIS que são pequenas e sensíveis a tempo.
         */
        $context = stream_context_create([
            'socket' => [
                'tcp_nodelay' => true,
            ],
        ]);

        $errno = 0;
        $errstr = '';

        /**
         * BLOCO: Criação do socket com timeout
         *
         * Timeout de 30 segundos para conexão inicial.
         * STREAM_CLIENT_CONNECT indica que deve estabelecer conexão.
         *
         * Em caso de falha, capturamos errno e errstr para logging.
         */
        $this->socket = @stream_socket_client(
            "{$address}:{$this->port}",
            $errno,
            $errstr,
            30,
            STREAM_CLIENT_CONNECT,
            $context,
        );

        if (! $this->socket) {
            Log::error(self::LOG_PREFIX . ': Conexao falhou', [
                'host'  => $this->host,
                'port'  => $this->port,
                'error' => "{$errstr} ({$errno})",
            ]);

            throw new RuntimeException("Conexao falhou: {$errstr}");
        }

        /**
         * BLOCO: Configuração pós-conexão
         *
         * stream_set_timeout: Define timeout de leitura (5s padrão).
         * stream_set_blocking: Modo blocking é mais simples para AIS.
         *
         * Para alta performance, poderíamos usar modo non-blocking
         * com polling, mas blocking é suficiente para ~50 msgs/s.
         */
        stream_set_timeout($this->socket, self::DEFAULT_TIMEOUT);
        stream_set_blocking($this->socket, true);

        $this->reconnectAttempts = 0;

        Log::info(self::LOG_PREFIX . ': Conectado', [
            'host'     => $this->host,
            'port'     => $this->port,
            'protocol' => $this->protocol,
        ]);
    }

    private function isValidNmea(string $line): bool
    {
        /**
         * BLOCO: Validação de formato AIVDM/AIVDO padrão
         *
         * Sentenças AIS padrão começam com !AIVDM (transmissor) ou !AIVDO (ODRE).
         * O padrão regex aceita opcionalmente ! ou $ no início.
         *
         * Exemplo válido: !AIVDM,1,1,,A,13HOI:0P00...,0*44
         */
        if (preg_match('/^[!\$]?AIVD[MO],/', $line)) {
            return true;
        }

        /**
         * BLOCO: Validação de formato com Tag Block
         *
         * Tag blocks são metadados opcionais que precedem a sentença.
         * Formato: \s:timestamp,c:timestamp*checksum\!AIVDM,...
         *
         * Exemplos:
         * \s:2573135,c:1671620143*0B\!AIVDM,1,1,,A,...
         * \c:1671620143*1A\!AIVDO,...
         */
        if (preg_match('/\\\\.*\\\\[!\$]?AIVD[MO],/', $line)) {
            return true;
        }

        return false;
    }

    private function handleDisconnect(): void
    {
        $this->close();

        /**
         * BLOCO: Verificação de limite de tentativas de reconexão
         *
         * Para evitar loops infinitos de reconexão,
         * limitamos o número de tentativas (padrão: 10).
         *
         * Após atingir o limite, lançamos exceção para
         * permitir tratamento externo (alertas, failover).
         */
        if ($this->reconnectAttempts >= $this->maxReconnectAttempts) {
            Log::error(self::LOG_PREFIX . ': Maximo de tentativas de reconexao atingido');

            throw new RuntimeException('Maximo de tentativas de reconexao excedido');
        }

        $this->reconnectAttempts++;

        $delay = $this->calculateBackoffDelay();

        Log::info(self::LOG_PREFIX . ': Reconectando', [
            'attempt' => $this->reconnectAttempts,
            'delay'   => $delay,
        ]);

        sleep($delay);
        $this->createSocket();
    }

    /**
     * BLOCO: Cálculo de delay com backoff exponencial
     *
     * Estratégia de retry:
     * - Primeira tentativa: 5s
     * - Segunda: 10s
     * - Terceira: 20s
     * - E assim por diante (2^n)
     *
     * Limitamos o delay máximo a 5 minutos (300s)
     * para evitar waits muito longos.
     */
    private function calculateBackoffDelay(): int
    {
        $delay = $this->baseReconnectDelay * pow(2, $this->reconnectAttempts - 1);

        return min((int) $delay, self::MAX_RECONNECT_DELAY);
    }

    private function close(): void
    {
        if ($this->socket) {
            @fclose($this->socket);
            $this->socket = null;
        }
    }
}
