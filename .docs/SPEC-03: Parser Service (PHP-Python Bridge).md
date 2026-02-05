# SPEC-03: Parser Service (PHP-Python Bridge)

## Document Metadata
- **Version**: 1.0.0
- **Status**: APPROVED
- **Depends On**: SPEC-00

---

## 1. Overview

PHP service that manages Python subprocess workers running pyais for AIS message decoding. Uses JSON-based IPC via STDIN/STDOUT.

## 2. Architecture

```
┌─────────────────────────────────────────────────────────────────┐
│                      ParserService (PHP)                        │
│  ┌───────────────────────────────────────────────────────────┐ │
│  │                     Worker Pool Manager                    │ │
│  │  ┌─────────┐  ┌─────────┐  ┌─────────┐  ┌─────────┐      │ │
│  │  │Worker 0 │  │Worker 1 │  │Worker 2 │  │Worker 3 │      │ │
│  │  │ (busy)  │  │ (idle)  │  │ (idle)  │  │ (dead)  │      │ │
│  │  └────┬────┘  └────┬────┘  └────┬────┘  └────┬────┘      │ │
│  │       │            │            │            │            │ │
│  └───────┼────────────┼────────────┼────────────┼────────────┘ │
│          │            │            │            │              │
│          ▼            ▼            ▼            ▼              │
│  ┌───────────────────────────────────────────────────────────┐ │
│  │                   Python Subprocesses                      │ │
│  │                                                            │ │
│  │  ┌─────────────┐  ┌─────────────┐  ┌─────────────┐        │ │
│  │  │ ais_parser  │  │ ais_parser  │  │ ais_parser  │        │ │
│  │  │   .py       │  │   .py       │  │   .py       │        │ │
│  │  │  (pyais)    │  │  (pyais)    │  │  (pyais)    │        │ │
│  │  └─────────────┘  └─────────────┘  └─────────────┘        │ │
│  │         ▲               ▲               ▲                  │ │
│  │         │               │               │                  │ │
│  │    STDIN/STDOUT    STDIN/STDOUT    STDIN/STDOUT           │ │
│  │      (JSON)          (JSON)          (JSON)               │ │
│  └───────────────────────────────────────────────────────────┘ │
└─────────────────────────────────────────────────────────────────┘
```

## 3. IPC Protocol

### 3.1 Request Format (PHP → Python)

```json
{
  "id": "uuid-string",
  "command": "parse|batch|health|shutdown",
  "data": { ... }
}
```

### 3.2 Commands

#### `parse` - Single Message
```json
// Request
{
  "id": "550e8400-e29b-41d4-a716-446655440000",
  "command": "parse",
  "data": {
    "raw": "!AIVDM,1,1,,A,13HOI:0P00`SstvFnFbeGH6L088h,0*44"
  }
}

// Response (success)
{
  "id": "550e8400-e29b-41d4-a716-446655440000",
  "success": true,
  "data": {
    "msg_type": 1,
    "mmsi": "227006760",
    "status": 0,
    "turn": -128,
    "speed": 0.0,
    "accuracy": false,
    "lon": 0.13138,
    "lat": 49.47557666666667,
    "course": 36.7,
    "heading": 511,
    "second": 14,
    "maneuver": 0,
    "raim": false,
    "radio": 22136
  }
}

// Response (error)
{
  "id": "550e8400-e29b-41d4-a716-446655440000",
  "success": false,
  "error": "Invalid checksum",
  "error_code": "CHECKSUM_ERROR"
}
```

#### `batch` - Multiple Messages
```json
// Request
{
  "id": "batch-001",
  "command": "batch",
  "data": {
    "messages": [
      {"id": "msg-1", "raw": "!AIVDM,1,1,,A,..."},
      {"id": "msg-2", "raw": "!AIVDM,1,1,,B,..."}
    ]
  }
}

// Response
{
  "id": "batch-001",
  "success": true,
  "data": {
    "results": [
      {"id": "msg-1", "success": true, "data": {...}},
      {"id": "msg-2", "success": false, "error": "Parse error"}
    ],
    "processed": 2,
    "succeeded": 1,
    "failed": 1
  }
}
```

#### `health` - Health Check
```json
// Request
{"id": "health-1", "command": "health", "data": {}}

// Response
{
  "id": "health-1",
  "success": true,
  "data": {
    "status": "healthy",
    "pid": 12345,
    "uptime_seconds": 3600,
    "messages_processed": 50000
  }
}
```

#### `shutdown` - Graceful Shutdown
```json
// Request
{"id": "shutdown-1", "command": "shutdown", "data": {}}

// Response
{"id": "shutdown-1", "success": true, "data": {"status": "shutting_down"}}
```

## 4. Python Parser Script

### 4.1 File: `python/ais_parser.py`

```python
#!/usr/bin/env python3
"""
AIS Parser Bridge - PHP/Python IPC via JSON over STDIN/STDOUT

Usage:
    python3 ais_parser.py

Protocol:
    - Reads JSON commands from STDIN (one per line)
    - Writes JSON responses to STDOUT (one per line)
    - Commands: parse, batch, health, shutdown
"""

import sys
import json
import signal
import time
import os
from typing import Dict, Any, Optional
from pyais import decode
from pyais.exceptions import InvalidNMEAMessageException

class AISParser:
    def __init__(self):
        self.running = True
        self.start_time = time.time()
        self.messages_processed = 0
        
        # Register signal handlers
        signal.signal(signal.SIGTERM, self._handle_signal)
        signal.signal(signal.SIGINT, self._handle_signal)
    
    def _handle_signal(self, signum, frame):
        """Handle termination signals"""
        self.running = False
    
    def parse_single(self, raw_message: str) -> Dict[str, Any]:
        """Parse a single AIS message"""
        try:
            decoded = decode(raw_message)
            
            # Convert to dict, handling different message types
            if hasattr(decoded, 'asdict'):
                data = decoded.asdict()
            else:
                # Fallback for multi-sentence messages
                data = {
                    'msg_type': getattr(decoded, 'msg_type', None),
                    'mmsi': str(getattr(decoded, 'mmsi', '')),
                    'raw_decoded': str(decoded)
                }
            
            # Ensure MMSI is string and padded
            if 'mmsi' in data:
                data['mmsi'] = str(data['mmsi']).zfill(9)
            
            # Convert enum values to their numeric representation
            for key, value in data.items():
                if hasattr(value, 'value'):
                    data[key] = value.value
            
            self.messages_processed += 1
            return {'success': True, 'data': data}
            
        except InvalidNMEAMessageException as e:
            return {
                'success': False,
                'error': str(e),
                'error_code': 'INVALID_NMEA'
            }
        except Exception as e:
            return {
                'success': False,
                'error': str(e),
                'error_code': 'PARSE_ERROR'
            }
    
    def parse_batch(self, messages: list) -> Dict[str, Any]:
        """Parse multiple messages"""
        results = []
        succeeded = 0
        failed = 0
        
        for msg in messages:
            msg_id = msg.get('id', 'unknown')
            raw = msg.get('raw', '')
            
            result = self.parse_single(raw)
            result['id'] = msg_id
            results.append(result)
            
            if result['success']:
                succeeded += 1
            else:
                failed += 1
        
        return {
            'success': True,
            'data': {
                'results': results,
                'processed': len(messages),
                'succeeded': succeeded,
                'failed': failed
            }
        }
    
    def health_check(self) -> Dict[str, Any]:
        """Return health status"""
        return {
            'success': True,
            'data': {
                'status': 'healthy',
                'pid': os.getpid(),
                'uptime_seconds': int(time.time() - self.start_time),
                'messages_processed': self.messages_processed
            }
        }
    
    def handle_command(self, request: Dict[str, Any]) -> Dict[str, Any]:
        """Route command to appropriate handler"""
        cmd = request.get('command', '')
        request_id = request.get('id', 'unknown')
        data = request.get('data', {})
        
        if cmd == 'parse':
            result = self.parse_single(data.get('raw', ''))
        elif cmd == 'batch':
            result = self.parse_batch(data.get('messages', []))
        elif cmd == 'health':
            result = self.health_check()
        elif cmd == 'shutdown':
            self.running = False
            result = {'success': True, 'data': {'status': 'shutting_down'}}
        else:
            result = {
                'success': False,
                'error': f'Unknown command: {cmd}',
                'error_code': 'UNKNOWN_COMMAND'
            }
        
        result['id'] = request_id
        return result
    
    def run(self):
        """Main processing loop"""
        # Disable output buffering
        sys.stdout.reconfigure(line_buffering=True)
        
        while self.running:
            try:
                line = sys.stdin.readline()
                
                if not line:
                    # EOF - parent process closed pipe
                    break
                
                line = line.strip()
                if not line:
                    continue
                
                # Parse request
                try:
                    request = json.loads(line)
                except json.JSONDecodeError as e:
                    response = {
                        'id': 'unknown',
                        'success': False,
                        'error': f'Invalid JSON: {e}',
                        'error_code': 'JSON_ERROR'
                    }
                    print(json.dumps(response), flush=True)
                    continue
                
                # Handle command and respond
                response = self.handle_command(request)
                print(json.dumps(response), flush=True)
                
            except Exception as e:
                # Unexpected error - log and continue
                error_response = {
                    'id': 'unknown',
                    'success': False,
                    'error': f'Unexpected error: {e}',
                    'error_code': 'INTERNAL_ERROR'
                }
                print(json.dumps(error_response), flush=True)


if __name__ == '__main__':
    parser = AISParser()
    parser.run()
```

## 5. PHP Service Interface

### 5.1 File: `app/Services/AIS/ParserServiceInterface.php`

```php
<?php

namespace App\Services\AIS;

interface ParserServiceInterface
{
    /**
     * Parse a single AIS message
     * 
     * @param string $rawNmea Raw NMEA sentence
     * @return array{success: bool, data?: array, error?: string}
     */
    public function parse(string $rawNmea): array;

    /**
     * Parse multiple messages in batch
     * 
     * @param array<array{id: string, raw: string}> $messages
     * @return array{success: bool, data: array{results: array, processed: int}}
     */
    public function parseBatch(array $messages): array;

    /**
     * Get health status of parser workers
     * 
     * @return array<int, array{running: bool, pid: int, uptime: int}>
     */
    public function getWorkersHealth(): array;

    /**
     * Shutdown all parser workers gracefully
     */
    public function shutdown(): void;
}
```

### 5.2 File: `app/Services/AIS/ParserService.php`

```php
<?php

namespace App\Services\AIS;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

class ParserService implements ParserServiceInterface
{
    private array $workers = [];
    private int $workerCount;
    private string $pythonScript;
    private int $timeout;
    private int $currentWorker = 0;

    public function __construct()
    {
        $this->workerCount = (int) config('ais.parser.worker_count', 2);
        $this->pythonScript = base_path('python/ais_parser.py');
        $this->timeout = (int) config('ais.parser.timeout', 5);
        
        $this->initializeWorkers();
    }

    private function initializeWorkers(): void
    {
        for ($i = 0; $i < $this->workerCount; $i++) {
            $this->workers[$i] = $this->createWorker($i);
        }
    }

    private function createWorker(int $index): array
    {
        $process = new Process([
            config('ais.parser.python_path', 'python3'),
            $this->pythonScript
        ]);
        
        $process->setTimeout(null); // No timeout for long-running process
        $process->setIdleTimeout(null);
        $process->start();
        
        Log::info("AIS Parser: Worker {$index} started", ['pid' => $process->getPid()]);
        
        return [
            'process' => $process,
            'index' => $index,
            'busy' => false,
            'requests' => 0,
            'started_at' => now(),
        ];
    }

    private function getAvailableWorker(): ?array
    {
        // Round-robin with availability check
        for ($i = 0; $i < $this->workerCount; $i++) {
            $index = ($this->currentWorker + $i) % $this->workerCount;
            $worker = &$this->workers[$index];
            
            // Check if process is still running
            if (!$worker['process']->isRunning()) {
                Log::warning("AIS Parser: Worker {$index} died, restarting");
                $this->workers[$index] = $this->createWorker($index);
                $worker = &$this->workers[$index];
            }
            
            if (!$worker['busy']) {
                $worker['busy'] = true;
                $this->currentWorker = ($index + 1) % $this->workerCount;
                return $worker;
            }
        }
        
        // All workers busy, wait for first one
        Log::debug("AIS Parser: All workers busy, waiting...");
        return $this->workers[$this->currentWorker];
    }

    private function sendCommand(array &$worker, array $command): array
    {
        $process = $worker['process'];
        $requestId = $command['id'] ?? Str::uuid()->toString();
        $command['id'] = $requestId;
        
        try {
            // Write command to STDIN
            $json = json_encode($command) . "\n";
            $process->getInput()->write($json);
            
            // Read response with timeout
            $startTime = microtime(true);
            $response = '';
            
            while ((microtime(true) - $startTime) < $this->timeout) {
                $output = $process->getIncrementalOutput();
                $response .= $output;
                
                // Check if we have a complete JSON response
                if (str_contains($response, "\n")) {
                    $lines = explode("\n", $response);
                    foreach ($lines as $line) {
                        $line = trim($line);
                        if (empty($line)) continue;
                        
                        $decoded = json_decode($line, true);
                        if ($decoded && ($decoded['id'] ?? null) === $requestId) {
                            $worker['requests']++;
                            return $decoded;
                        }
                    }
                }
                
                usleep(1000); // 1ms sleep
            }
            
            throw new \RuntimeException("Parser timeout after {$this->timeout}s");
            
        } catch (\Exception $e) {
            Log::error("AIS Parser: Command failed", [
                'worker' => $worker['index'],
                'error' => $e->getMessage()
            ]);
            
            return [
                'id' => $requestId,
                'success' => false,
                'error' => $e->getMessage(),
                'error_code' => 'PHP_ERROR'
            ];
        } finally {
            $worker['busy'] = false;
        }
    }

    public function parse(string $rawNmea): array
    {
        $worker = $this->getAvailableWorker();
        
        return $this->sendCommand($worker, [
            'command' => 'parse',
            'data' => ['raw' => $rawNmea]
        ]);
    }

    public function parseBatch(array $messages): array
    {
        $worker = $this->getAvailableWorker();
        
        return $this->sendCommand($worker, [
            'command' => 'batch',
            'data' => ['messages' => $messages]
        ]);
    }

    public function getWorkersHealth(): array
    {
        $health = [];
        
        foreach ($this->workers as $index => $worker) {
            $isRunning = $worker['process']->isRunning();
            
            if ($isRunning) {
                // Request health from worker
                $response = $this->sendCommand(
                    $this->workers[$index],
                    ['command' => 'health', 'data' => []]
                );
                
                $health[$index] = [
                    'running' => true,
                    'pid' => $worker['process']->getPid(),
                    'requests' => $worker['requests'],
                    'started_at' => $worker['started_at']->toIso8601String(),
                    'python_stats' => $response['data'] ?? null
                ];
            } else {
                $health[$index] = [
                    'running' => false,
                    'pid' => null,
                    'error' => 'Process not running'
                ];
            }
        }
        
        return $health;
    }

    public function shutdown(): void
    {
        Log::info("AIS Parser: Shutting down all workers");
        
        foreach ($this->workers as $index => $worker) {
            if ($worker['process']->isRunning()) {
                try {
                    $this->sendCommand(
                        $this->workers[$index],
                        ['command' => 'shutdown', 'data' => []]
                    );
                    $worker['process']->wait();
                } catch (\Exception $e) {
                    $worker['process']->stop(3);
                }
            }
        }
        
        $this->workers = [];
    }

    public function __destruct()
    {
        $this->shutdown();
    }
}
```

## 6. Configuration

### 6.1 File: `config/ais.php` (parser section)

```php
<?php

return [
    'parser' => [
        'worker_count' => env('AIS_PARSER_WORKERS', 2),
        'python_path' => env('AIS_PYTHON_PATH', 'python3'),
        'timeout' => env('AIS_PARSER_TIMEOUT', 5),
    ],
];
```

## 7. Python Dependencies

### 7.1 File: `python/requirements.txt`

```
pyais>=2.0.0
```

### 7.2 Installation

```bash
pip3 install -r python/requirements.txt
```

## 8. Extracted Data Fields by Message Type

### Message Types 1, 2, 3 (Position Report Class A)
| Field | Type | Description |
|-------|------|-------------|
| msg_type | int | 1, 2, or 3 |
| mmsi | string | 9-digit MMSI |
| status | int | Navigation status (0-15) |
| turn | int | Rate of turn (-128 to 127) |
| speed | float | Speed over ground (knots) |
| accuracy | bool | Position accuracy |
| lon | float | Longitude |
| lat | float | Latitude |
| course | float | Course over ground |
| heading | int | True heading |
| second | int | UTC second |
| maneuver | int | Maneuver indicator |

### Message Type 5 (Static and Voyage Data)
| Field | Type | Description |
|-------|------|-------------|
| msg_type | int | 5 |
| mmsi | string | 9-digit MMSI |
| imo | int | IMO number |
| callsign | string | Radio callsign |
| shipname | string | Vessel name |
| shiptype | int | Ship type code |
| to_bow | int | Dimension to bow (m) |
| to_stern | int | Dimension to stern (m) |
| to_port | int | Dimension to port (m) |
| to_starboard | int | Dimension to starboard (m) |
| destination | string | Destination |
| draught | float | Draught (m) |
| eta | object | ETA {month, day, hour, minute} |

### Message Types 18, 19 (Position Report Class B)
Similar to types 1-3 but for Class B transponders.

### Message Type 24 (Class B Static Data)
| Field | Type | Description |
|-------|------|-------------|
| msg_type | int | 24 |
| mmsi | string | 9-digit MMSI |
| partno | int | Part number (0 or 1) |
| shipname | string | Vessel name (part 0) |
| shiptype | int | Ship type (part 1) |
| callsign | string | Callsign (part 1) |

## 9. Unit Tests

### 9.1 File: `tests/Unit/Services/AIS/ParserServiceTest.php`

```php
<?php

namespace Tests\Unit\Services\AIS;

use Tests\TestCase;
use App\Services\AIS\ParserService;

class ParserServiceTest extends TestCase
{
    private ParserService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new ParserService();
    }

    protected function tearDown(): void
    {
        $this->service->shutdown();
        parent::tearDown();
    }

    /** @test */
    public function it_parses_position_report_type_1(): void
    {
        $result = $this->service->parse(
            '!AIVDM,1,1,,A,13HOI:0P00`SstvFnFbeGH6L088h,0*44'
        );

        $this->assertTrue($result['success']);
        $this->assertEquals(1, $result['data']['msg_type']);
        $this->assertArrayHasKey('mmsi', $result['data']);
        $this->assertArrayHasKey('lat', $result['data']);
        $this->assertArrayHasKey('lon', $result['data']);
    }

    /** @test */
    public function it_handles_invalid_message(): void
    {
        $result = $this->service->parse('INVALID_MESSAGE');

        $this->assertFalse($result['success']);
        $this->assertArrayHasKey('error', $result);
    }

    /** @test */
    public function it_parses_batch_of_messages(): void
    {
        $messages = [
            ['id' => 'msg-1', 'raw' => '!AIVDM,1,1,,A,13HOI:0P00`SstvFnFbeGH6L088h,0*44'],
            ['id' => 'msg-2', 'raw' => '!AIVDM,1,1,,B,15M67FC000G?q7fK>g:o7@1:0L3S,0*5C'],
        ];

        $result = $this->service->parseBatch($messages);

        $this->assertTrue($result['success']);
        $this->assertEquals(2, $result['data']['processed']);
    }

    /** @test */
    public function it_reports_worker_health(): void
    {
        $health = $this->service->getWorkersHealth();

        $this->assertNotEmpty($health);
        $this->assertTrue($health[0]['running']);
    }
}
```

## 10. Acceptance Criteria

- [ ] Python script runs as persistent subprocess
- [ ] JSON IPC protocol handles parse/batch/health/shutdown commands
- [ ] Worker pool manages 2+ Python processes
- [ ] Dead workers are automatically restarted
- [ ] Batch processing handles 50+ messages efficiently
- [ ] All 27 AIS message types are supported
- [ ] Error handling for malformed messages
- [ ] Graceful shutdown stops all workers
- [ ] Unit tests achieve 90%+ coverage