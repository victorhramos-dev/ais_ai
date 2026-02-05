# SPEC-04: Receiver & Message Buffer

## Document Metadata
- **Version**: 1.0.0
- **Status**: APPROVED
- **Depends On**: SPEC-02, SPEC-03

---

## 1. Overview

Artisan command that connects to AIS antenna via TCP/UDP, receives NMEA sentences, deduplicates, parses, buffers, and batch-inserts into PostgreSQL.

## 2. Component Flow

```
┌─────────────────────────────────────────────────────────────────┐
│                     AIS:LISTEN COMMAND                          │
│                                                                 │
│  ┌─────────────┐    ┌─────────────┐    ┌─────────────┐        │
│  │   Socket    │───▶│  Receiver   │───▶│ Raw NMEA    │        │
│  │   Client    │    │  Service    │    │ Sentence    │        │
│  └─────────────┘    └─────────────┘    └──────┬──────┘        │
│                                               │                │
│                                               ▼                │
│  ┌─────────────────────────────────────────────────────────┐  │
│  │              DEDUPLICATION SERVICE                       │  │
│  │  generateHash() → isDuplicate() → reject/continue       │  │
│  └──────────────────────────────┬──────────────────────────┘  │
│                                 │                              │
│                                 ▼ (if not duplicate)          │
│  ┌─────────────────────────────────────────────────────────┐  │
│  │                PARSER SERVICE                            │  │
│  │  parse() → extract fields → create ParsedMessage        │  │
│  └──────────────────────────────┬──────────────────────────┘  │
│                                 │                              │
│                                 ▼                              │
│  ┌─────────────────────────────────────────────────────────┐  │
│  │              MESSAGE BUFFER                              │  │
│  │  add() → [buffer fills] → flush() → batch insert        │  │
│  │  Triggers: 50 messages OR 2 seconds                     │  │
│  └──────────────────────────────┬──────────────────────────┘  │
│                                 │                              │
│                                 ▼                              │
│  ┌─────────────────────────────────────────────────────────┐  │
│  │              POSTGRESQL (Batch Insert)                   │  │
│  │  INSERT ... ON CONFLICT DO NOTHING                      │  │
│  └──────────────────────────────┬──────────────────────────┘  │
│                                 │                              │
│                                 ▼                              │
│  ┌─────────────────────────────────────────────────────────┐  │
│  │              EVENT DISPATCH                              │  │
│  │  MessageReceived → WebSocket → Dashboard                │  │
│  └─────────────────────────────────────────────────────────┘  │
└─────────────────────────────────────────────────────────────────┘
```

## 3. Receiver Service

### 3.1 File: `app/Services/AIS/ReceiverService.php`

```php
<?php

namespace App\Services\AIS;

use Illuminate\Support\Facades\Log;

class ReceiverService
{
    private $socket = null;
    private string $host;
    private int $port;
    private string $protocol;
    
    private int $reconnectAttempts = 0;
    private int $maxReconnectAttempts;
    private int $baseReconnectDelay;
    
    private int $bytesReceived = 0;
    private int $messagesReceived = 0;

    public function __construct()
    {
        $this->maxReconnectAttempts = (int) config('ais.receiver.max_reconnect', 10);
        $this->baseReconnectDelay = (int) config('ais.receiver.reconnect_delay', 5);
    }

    /**
     * Connect to AIS antenna
     */
    public function connect(string $host, int $port, string $protocol = 'TCP'): void
    {
        $this->host = $host;
        $this->port = $port;
        $this->protocol = strtoupper($protocol);
        
        $this->createSocket();
    }

    private function createSocket(): void
    {
        $address = $this->protocol === 'UDP' 
            ? "udp://{$this->host}" 
            : "tcp://{$this->host}";
        
        $context = stream_context_create([
            'socket' => [
                'tcp_nodelay' => true,
            ]
        ]);
        
        $this->socket = @stream_socket_client(
            "{$address}:{$this->port}",
            $errno,
            $errstr,
            30, // Connection timeout
            STREAM_CLIENT_CONNECT,
            $context
        );
        
        if (!$this->socket) {
            Log::error("AIS Receiver: Connection failed", [
                'host' => $this->host,
                'port' => $this->port,
                'error' => "{$errstr} ({$errno})"
            ]);
            throw new \RuntimeException("Connection failed: {$errstr}");
        }
        
        // Set stream options
        stream_set_timeout($this->socket, 5);
        stream_set_blocking($this->socket, true);
        
        $this->reconnectAttempts = 0;
        
        Log::info("AIS Receiver: Connected", [
            'host' => $this->host,
            'port' => $this->port,
            'protocol' => $this->protocol
        ]);
    }

    /**
     * Receive next NMEA sentence
     * Returns null on connection loss
     */
    public function receive(): ?string
    {
        if (!$this->socket) {
            return null;
        }
        
        $line = @fgets($this->socket, 1024);
        
        if ($line === false) {
            $meta = stream_get_meta_data($this->socket);
            
            if ($meta['timed_out']) {
                // Timeout is normal, just return null and let caller retry
                return null;
            }
            
            if ($meta['eof']) {
                Log::warning("AIS Receiver: Connection closed by server");
                $this->handleDisconnect();
                return null;
            }
            
            return null;
        }
        
        $line = trim($line);
        
        if (empty($line)) {
            return null;
        }
        
        // Validate NMEA format (starts with ! or $ for AIS)
        if (!$this->isValidNmea($line)) {
            Log::debug("AIS Receiver: Invalid NMEA skipped", ['line' => substr($line, 0, 50)]);
            return null;
        }
        
        $this->bytesReceived += strlen($line);
        $this->messagesReceived++;
        
        return $line;
    }

    private function isValidNmea(string $line): bool
    {
        // Standard NMEA: starts with ! or $
        // AIVDM/AIVDO are the AIS sentence types
        // Also handle tag blocks: \s:...\!AIVDM
        
        if (preg_match('/^[!\$]?AIVD[MO],/', $line)) {
            return true;
        }
        
        // Tag block format
        if (preg_match('/\\\\.*\\\\[!\$]?AIVD[MO],/', $line)) {
            return true;
        }
        
        return false;
    }

    private function handleDisconnect(): void
    {
        $this->close();
        
        if ($this->reconnectAttempts >= $this->maxReconnectAttempts) {
            Log::error("AIS Receiver: Max reconnect attempts reached");
            throw new \RuntimeException("Max reconnect attempts exceeded");
        }
        
        $this->reconnectAttempts++;
        
        // Exponential backoff
        $delay = $this->baseReconnectDelay * pow(2, $this->reconnectAttempts - 1);
        $delay = min($delay, 300); // Max 5 minutes
        
        Log::info("AIS Receiver: Reconnecting", [
            'attempt' => $this->reconnectAttempts,
            'delay' => $delay
        ]);
        
        sleep($delay);
        $this->createSocket();
    }

    /**
     * Disconnect from antenna
     */
    public function disconnect(): void
    {
        $this->close();
        Log::info("AIS Receiver: Disconnected");
    }

    private function close(): void
    {
        if ($this->socket) {
            @fclose($this->socket);
            $this->socket = null;
        }
    }

    public function isConnected(): bool
    {
        return $this->socket !== null;
    }

    public function getStats(): array
    {
        return [
            'connected' => $this->isConnected(),
            'host' => $this->host ?? null,
            'port' => $this->port ?? null,
            'protocol' => $this->protocol ?? null,
            'bytes_received' => $this->bytesReceived,
            'messages_received' => $this->messagesReceived,
            'reconnect_attempts' => $this->reconnectAttempts,
        ];
    }
}
```

## 4. Message Buffer Service

### 4.1 File: `app/Services/AIS/MessageBufferService.php`

```php
<?php

namespace App\Services\AIS;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Events\AIS\MessageBatchInserted;

class MessageBufferService
{
    private array $buffer = [];
    private int $maxSize;
    private float $maxAgeSeconds;
    private float $lastFlushTime;
    
    private int $totalFlushed = 0;
    private int $totalInserted = 0;
    private int $totalDuplicates = 0;

    public function __construct()
    {
        $this->maxSize = (int) config('ais.buffer.max_size', 50);
        $this->maxAgeSeconds = (float) config('ais.buffer.max_age', 2.0);
        $this->lastFlushTime = microtime(true);
    }

    /**
     * Add message to buffer
     * 
     * @param array $message Parsed message data
     * @return bool True if buffer was flushed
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

    /**
     * Check if buffer should be flushed
     */
    public function shouldFlush(): bool
    {
        if (empty($this->buffer)) {
            return false;
        }
        
        // Size trigger
        if (count($this->buffer) >= $this->maxSize) {
            return true;
        }
        
        // Age trigger
        $age = microtime(true) - $this->lastFlushTime;
        if ($age >= $this->maxAgeSeconds) {
            return true;
        }
        
        return false;
    }

    /**
     * Flush buffer to database
     */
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
            
            Log::debug("AIS Buffer: Flushed", [
                'total' => count($messages),
                'inserted' => $inserted,
                'duplicates' => count($messages) - $inserted
            ]);
            
            // Dispatch event for real-time updates
            if ($inserted > 0) {
                event(new MessageBatchInserted($inserted));
            }
            
            return $inserted;
            
        } catch (\Exception $e) {
            Log::error("AIS Buffer: Flush failed", [
                'error' => $e->getMessage(),
                'message_count' => count($messages)
            ]);
            
            // Re-add messages to buffer for retry
            $this->buffer = array_merge($messages, $this->buffer);
            
            throw $e;
        }
    }

    /**
     * Batch insert with ON CONFLICT handling
     */
    private function batchInsert(array $messages): int
    {
        if (empty($messages)) {
            return 0;
        }
        
        $values = [];
        $bindings = [];
        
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
        
        $sql = "
            INSERT INTO ais_messages (
                message_hash, raw_message, message_type, mmsi, payload,
                latitude, longitude, speed, course, heading, nav_status, antenna_id
            )
            VALUES " . implode(', ', $values) . "
            ON CONFLICT (message_hash, received_at) DO NOTHING
        ";
        
        // Execute and get affected rows
        $affected = DB::connection('ais')->affectingStatement($sql, $bindings);
        
        return $affected;
    }

    /**
     * Force flush any remaining messages
     */
    public function forceFlush(): int
    {
        return $this->flush();
    }

    /**
     * Get buffer statistics
     */
    public function getStats(): array
    {
        return [
            'buffer_size' => count($this->buffer),
            'max_size' => $this->maxSize,
            'max_age_seconds' => $this->maxAgeSeconds,
            'seconds_since_flush' => microtime(true) - $this->lastFlushTime,
            'total_flushes' => $this->totalFlushed,
            'total_inserted' => $this->totalInserted,
            'total_duplicates' => $this->totalDuplicates,
        ];
    }

    /**
     * Clear buffer without flushing
     */
    public function clear(): void
    {
        $this->buffer = [];
    }
}
```

## 5. Artisan Command

### 5.1 File: `app/Console/Commands/AISListenCommand.php`

```php
<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Redis;
use App\Services\AIS\ReceiverService;
use App\Services\AIS\DeduplicationService;
use App\Services\AIS\ParserService;
use App\Services\AIS\MessageBufferService;
use App\Services\AIS\AnalysisTriggerService;
use App\Models\Antenna;
use App\Events\AIS\ReceiverStatusChanged;

class AISListenCommand extends Command
{
    protected $signature = 'ais:listen
        {--antenna= : Antenna UUID}
        {--host= : Override antenna host}
        {--port= : Override antenna port}
        {--protocol=TCP : Protocol (TCP/UDP)}';
    
    protected $description = 'Listen for AIS messages from antenna';

    private const STATUS_KEY = 'ais:receiver:status';
    private const PAUSE_KEY = 'ais:receiver:paused';
    
    private bool $shouldRun = true;
    private ?Antenna $antenna = null;
    private int $messagesProcessed = 0;
    private int $duplicatesSkipped = 0;
    private int $parseErrors = 0;

    public function __construct(
        private ReceiverService $receiver,
        private DeduplicationService $dedup,
        private ParserService $parser,
        private MessageBufferService $buffer,
        private AnalysisTriggerService $analysisTrigger
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->registerSignalHandlers();
        $this->loadAntennaConfig();
        
        // Initialize bloom filter
        $this->dedup->initializeBloomFilter();
        
        // Connect to antenna
        $this->connect();
        
        $this->info("AIS Receiver started. Press Ctrl+C to stop.");
        $this->updateStatus('online');
        
        // Main receive loop
        $this->receiveLoop();
        
        // Cleanup
        $this->shutdown();
        
        return 0;
    }

    private function loadAntennaConfig(): void
    {
        $antennaId = $this->option('antenna');
        
        if ($antennaId) {
            $this->antenna = Antenna::find($antennaId);
            
            if (!$this->antenna) {
                $this->error("Antenna not found: {$antennaId}");
                exit(1);
            }
        }
    }

    private function connect(): void
    {
        $host = $this->option('host') 
            ?? $this->antenna?->host 
            ?? config('ais.antenna.host');
            
        $port = $this->option('port') 
            ?? $this->antenna?->port 
            ?? config('ais.antenna.port');
            
        $protocol = $this->option('protocol') 
            ?? $this->antenna?->protocol 
            ?? 'TCP';
        
        $this->info("Connecting to {$host}:{$port} ({$protocol})...");
        
        $this->receiver->connect($host, (int) $port, $protocol);
        
        $this->info("Connected!");
    }

    private function receiveLoop(): void
    {
        $lastStatsTime = time();
        
        while ($this->shouldRun) {
            // Check pause state
            if ($this->isPaused()) {
                $this->line('<comment>Receiver paused...</comment>');
                sleep(1);
                continue;
            }
            
            // Check buffer age
            if ($this->buffer->shouldFlush()) {
                $this->buffer->flush();
            }
            
            // Receive message
            $rawMessage = $this->receiver->receive();
            
            if ($rawMessage === null) {
                // Timeout or no data, continue
                usleep(10000); // 10ms
                continue;
            }
            
            // Process message
            $this->processMessage($rawMessage);
            
            // Stats every 10 seconds
            if (time() - $lastStatsTime >= 10) {
                $this->printStats();
                $lastStatsTime = time();
            }
        }
    }

    private function processMessage(string $rawMessage): void
    {
        // Step 1: Generate hash
        $hash = $this->dedup->generateHash($rawMessage);
        
        // Step 2: Check duplicate
        if ($this->dedup->isDuplicate($hash)) {
            $this->duplicatesSkipped++;
            return;
        }
        
        // Step 3: Parse message
        $parsed = $this->parser->parse($rawMessage);
        
        if (!$parsed['success']) {
            $this->parseErrors++;
            $this->line("<comment>Parse error: {$parsed['error']}</comment>");
            return;
        }
        
        $data = $parsed['data'];
        
        // Step 4: Build message record
        $message = [
            'hash' => $hash,
            'raw' => $rawMessage,
            'type' => $data['msg_type'] ?? 0,
            'mmsi' => $data['mmsi'] ?? '000000000',
            'payload' => $data,
            'latitude' => $data['lat'] ?? null,
            'longitude' => $data['lon'] ?? null,
            'speed' => $data['speed'] ?? null,
            'course' => $data['course'] ?? null,
            'heading' => $data['heading'] ?? null,
            'nav_status' => $data['status'] ?? null,
            'antenna_id' => $this->antenna?->id,
        ];
        
        // Step 5: Add to buffer
        $this->buffer->add($message);
        
        // Step 6: Trigger analysis check
        $this->analysisTrigger->onMessage();
        
        // Step 7: Update vessel cache (for type 5, 24)
        if (in_array($message['type'], [5, 24])) {
            $this->updateVesselCache($data);
        }
        
        $this->messagesProcessed++;
        
        // Update antenna stats
        if ($this->antenna && $this->messagesProcessed % 100 === 0) {
            $this->antenna->increment('messages_today');
            $this->antenna->update(['last_message_at' => now()]);
        }
    }

    private function updateVesselCache(array $data): void
    {
        // Dispatch job to update vessel table
        // This is async to not slow down message processing
        dispatch(function () use ($data) {
            \App\Models\Vessel::updateOrCreate(
                ['mmsi' => $data['mmsi']],
                [
                    'name' => $data['shipname'] ?? null,
                    'callsign' => $data['callsign'] ?? null,
                    'vessel_type' => $data['shiptype'] ?? null,
                    'imo' => isset($data['imo']) ? (string) $data['imo'] : null,
                    'destination' => $data['destination'] ?? null,
                    'last_seen_at' => now(),
                ]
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
                'status' => $status,
                'last_heartbeat_at' => now(),
            ]);
        }
        
        event(new ReceiverStatusChanged($status, $this->antenna?->id));
    }

    private function printStats(): void
    {
        $bufferStats = $this->buffer->getStats();
        $dedupStats = $this->dedup->getStats();
        
        $this->line(sprintf(
            "<info>[%s]</info> Processed: %d | Duplicates: %d | Errors: %d | Buffer: %d/%d",
            now()->format('H:i:s'),
            $this->messagesProcessed,
            $this->duplicatesSkipped,
            $this->parseErrors,
            $bufferStats['buffer_size'],
            $bufferStats['max_size']
        ));
    }

    private function registerSignalHandlers(): void
    {
        if (!extension_loaded('pcntl')) {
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
        $this->info("Shutting down...");
        
        // Flush remaining buffer
        $flushed = $this->buffer->forceFlush();
        $this->info("Flushed {$flushed} remaining messages");
        
        // Disconnect
        $this->receiver->disconnect();
        
        // Shutdown parser
        $this->parser->shutdown();
        
        // Update status
        $this->updateStatus('offline');
        
        // Final stats
        $this->printStats();
        
        $this->info("Shutdown complete.");
    }
}
```

## 6. Analysis Trigger Service

### 6.1 File: `app/Services/AIS/AnalysisTriggerService.php`

```php
<?php

namespace App\Services\AIS;

use Illuminate\Support\Facades\Redis;
use App\Jobs\AIS\RunAnalysis;

class AnalysisTriggerService
{
    private const COUNTER_KEY = 'ais:analysis:message_counter';
    private const LAST_ANALYSIS_KEY = 'ais:analysis:last_run';
    
    private int $intervalMinutes;
    private int $batchSize;

    public function __construct()
    {
        $this->intervalMinutes = (int) config('ais.analysis.interval_minutes', 3);
        $this->batchSize = (int) config('ais.analysis.batch_size', 100);
    }

    /**
     * Called on each new message
     */
    public function onMessage(): void
    {
        // Increment counter
        $count = Redis::incr(self::COUNTER_KEY);
        
        // Check batch trigger
        if ($count >= $this->batchSize) {
            $this->triggerAnalysis('batch');
            Redis::set(self::COUNTER_KEY, 0);
            return;
        }
        
        // Check time trigger
        $lastRun = Redis::get(self::LAST_ANALYSIS_KEY);
        $lastRunTime = $lastRun ? (int) $lastRun : 0;
        
        if (time() - $lastRunTime >= ($this->intervalMinutes * 60)) {
            $this->triggerAnalysis('interval');
        }
    }

    private function triggerAnalysis(string $type): void
    {
        // Set last run time
        Redis::set(self::LAST_ANALYSIS_KEY, time());
        
        // Dispatch analysis job
        RunAnalysis::dispatch($type);
    }

    /**
     * Force trigger analysis
     */
    public function forceTrigger(): void
    {
        $this->triggerAnalysis('manual');
    }
}
```

## 7. Configuration

### 7.1 File: `config/ais.php` (complete)

```php
<?php

return [
    // Antenna defaults
    'antenna' => [
        'host' => env('AIS_ANTENNA_HOST', '127.0.0.1'),
        'port' => env('AIS_ANTENNA_PORT', 5001),
        'protocol' => env('AIS_ANTENNA_PROTOCOL', 'TCP'),
    ],
    
    // Receiver settings
    'receiver' => [
        'max_reconnect' => env('AIS_MAX_RECONNECT', 10),
        'reconnect_delay' => env('AIS_RECONNECT_DELAY', 5),
    ],
    
    // Deduplication
    'dedup' => [
        'recent_ttl' => env('AIS_DEDUP_TTL', 300),
        'bloom_capacity' => env('AIS_BLOOM_CAPACITY', 5000000),
        'bloom_error_rate' => env('AIS_BLOOM_ERROR_RATE', 0.0001),
    ],
    
    // Parser
    'parser' => [
        'worker_count' => env('AIS_PARSER_WORKERS', 2),
        'python_path' => env('AIS_PYTHON_PATH', 'python3'),
        'timeout' => env('AIS_PARSER_TIMEOUT', 5),
    ],
    
    // Buffer
    'buffer' => [
        'max_size' => env('AIS_BUFFER_SIZE', 50),
        'max_age' => env('AIS_BUFFER_AGE', 2.0),
    ],
    
    // Analysis
    'analysis' => [
        'interval_minutes' => env('AIS_ANALYSIS_INTERVAL', 3),
        'batch_size' => env('AIS_ANALYSIS_BATCH', 100),
    ],
];
```

## 8. Events

### 8.1 File: `app/Events/AIS/ReceiverStatusChanged.php`

```php
<?php

namespace App\Events\AIS;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;

class ReceiverStatusChanged implements ShouldBroadcast
{
    public function __construct(
        public string $status,
        public ?string $antennaId = null
    ) {}

    public function broadcastOn(): array
    {
        return [new Channel('ais-status')];
    }
}
```

### 8.2 File: `app/Events/AIS/MessageBatchInserted.php`

```php
<?php

namespace App\Events\AIS;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;

class MessageBatchInserted implements ShouldBroadcast
{
    public function __construct(
        public int $count
    ) {}

    public function broadcastOn(): array
    {
        return [new Channel('ais-messages')];
    }
}
```

## 9. Supervisor Configuration

### 9.1 File: `supervisor/ais-receiver.conf`

```ini
[program:ais-receiver]
process_name=%(program_name)s_%(process_num)02d
command=php /var/www/artisan ais:listen --antenna=%(ENV_ANTENNA_ID)s
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
user=www-data
numprocs=1
redirect_stderr=true
stdout_logfile=/var/www/storage/logs/ais-receiver.log
stopwaitsecs=30
stopsignal=SIGTERM
```

## 10. Acceptance Criteria

- [ ] Command connects to antenna via TCP/UDP
- [ ] Automatic reconnection with exponential backoff
- [ ] Deduplication prevents same message from multiple pods
- [ ] Parser extracts all relevant AIS fields
- [ ] Buffer flushes at 50 messages OR 2 seconds
- [ ] Batch insert uses ON CONFLICT DO NOTHING
- [ ] Graceful shutdown flushes remaining buffer
- [ ] Signal handlers (SIGTERM, SIGINT) work correctly
- [ ] Stats printed every 10 seconds
- [ ] Analysis triggered on interval/batch thresholds
- [ ] Vessel cache updated for static messages