# SPEC-02: Deduplication Service

## Document Metadata
- **Version**: 1.0.0
- **Status**: APPROVED
- **Depends On**: SPEC-00, SPEC-01
- **Priority**: CRITICAL

---

## 1. Overview

Three-layer deduplication system to ensure zero duplicate messages in the database when multiple pods receive identical AIS data from the same antenna.

## 2. Architecture

```
┌─────────────────────────────────────────────────────────────┐
│                     LAYER 1: REDIS SET NX                   │
│  ┌───────────────────────────────────────────────────────┐ │
│  │ Operation: SET key "1" NX EX 300                      │ │
│  │ Latency: < 1ms                                        │ │
│  │ TTL: 300 seconds (5 minutes)                          │ │
│  │ Key format: ais:dedup:{message_hash}                  │ │
│  │ Expected hit rate: 99% of duplicates caught here      │ │
│  └───────────────────────────────────────────────────────┘ │
│                           │                                 │
│              ┌────────────┴────────────┐                   │
│              │ NEW                     │ EXISTS            │
│              ▼                         ▼                    │
│        Continue to Layer 2        REJECT (duplicate)        │
└─────────────────────────────────────────────────────────────┘
                    │
                    ▼
┌─────────────────────────────────────────────────────────────┐
│                   LAYER 2: BLOOM FILTER                     │
│  ┌───────────────────────────────────────────────────────┐ │
│  │ Operation: BF.ADD ais:bloom:messages {hash}           │ │
│  │ Capacity: 5,000,000 items                             │ │
│  │ Error rate: 0.01% (1 in 10,000 false positives)       │ │
│  │ Memory: ~6MB (vs ~300MB for equivalent SET)           │ │
│  │ Purpose: Historical dedup (messages > 5 min old)      │ │
│  └───────────────────────────────────────────────────────┘ │
│                           │                                 │
│              ┌────────────┴────────────┐                   │
│              │ Returns 1 (new)         │ Returns 0         │
│              ▼                         ▼                    │
│        Continue to Layer 3        LOG (possible dup)        │
│                                   Continue to Layer 3       │
└─────────────────────────────────────────────────────────────┘
                    │
                    ▼
┌─────────────────────────────────────────────────────────────┐
│                 LAYER 3: POSTGRESQL UPSERT                  │
│  ┌───────────────────────────────────────────────────────┐ │
│  │ Operation: INSERT ... ON CONFLICT (message_hash)      │ │
│  │            DO NOTHING                                 │ │
│  │ Purpose: Final catch-all for race conditions          │ │
│  │ Expected: < 0.1% of messages reach this as duplicates │ │
│  └───────────────────────────────────────────────────────┘ │
└─────────────────────────────────────────────────────────────┘
```

## 3. Message Hash Specification

### 3.1 Requirements
- **Deterministic**: Same input ALWAYS produces same hash
- **Collision-resistant**: Different messages produce different hashes
- **NO TIMESTAMPS**: Hash must NOT include reception time

### 3.2 Algorithm

```
Input: Raw NMEA sentence (e.g., "!AIVDM,1,1,,A,13HOI:0P000...")

Step 1: Normalize
  - Trim whitespace
  - Convert to lowercase
  - Remove tag block prefix if present (e.g., "\s:123,c:456*0B\")

Step 2: Extract NMEA core
  - If starts with '\', extract content after last '\'
  - Result: "!aivdm,1,1,,a,13hoi:0p000..."

Step 3: Hash
  - Apply SHA256
  - Truncate to first 32 characters (128 bits)

Output: "a1b2c3d4e5f6..." (32 hex characters)
```

### 3.3 Tag Block Handling

AIS messages may have tag blocks with metadata:
```
\s:2573135,c:1671620143*0B\!AIVDM,1,1,,A,16:=?;0P00`SstvFnFbeGH6L088h,0*44
```

The tag block contains:
- `s:` - Source identifier
- `c:` - Unix timestamp (MUST BE REMOVED for deterministic hash)

## 4. Service Interface

### 4.1 File: `app/Services/AIS/DeduplicationService.php`

```php
<?php

namespace App\Services\AIS;

interface DeduplicationServiceInterface
{
    /**
     * Generate deterministic hash for AIS message
     * 
     * @param string $rawNmea Raw NMEA sentence
     * @return string 32-character hex hash
     */
    public function generateHash(string $rawNmea): string;

    /**
     * Check if message is duplicate (should be rejected)
     * 
     * @param string $messageHash Hash from generateHash()
     * @return bool TRUE if duplicate (reject), FALSE if new (process)
     */
    public function isDuplicate(string $messageHash): bool;

    /**
     * Initialize Bloom filter (call once on app boot)
     * 
     * @return void
     */
    public function initializeBloomFilter(): void;

    /**
     * Get deduplication statistics
     * 
     * @return array{checked: int, duplicates: int, bloom_size: int}
     */
    public function getStats(): array;
}
```

### 4.2 Implementation

```php
<?php

namespace App\Services\AIS;

use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Log;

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
        // Step 1: Trim whitespace
        $normalized = trim($rawNmea);
        
        // Step 2: Convert to lowercase for consistency
        $normalized = strtolower($normalized);
        
        // Step 3: Remove tag block if present
        // Tag blocks start with '\' and contain metadata like timestamps
        // Example: \s:2573135,c:1671620143*0B\!AIVDM,...
        if (str_starts_with($normalized, '\\')) {
            // Find the actual NMEA sentence (starts with ! or $)
            $pos = strpos($normalized, '!');
            if ($pos === false) {
                $pos = strpos($normalized, '$');
            }
            if ($pos !== false) {
                $normalized = substr($normalized, $pos);
            }
        }
        
        // Step 4: Generate SHA256 and truncate to 32 chars
        return substr(hash('sha256', $normalized), 0, 32);
    }

    public function isDuplicate(string $messageHash): bool
    {
        // Increment check counter
        Redis::hincrby(self::STATS_KEY, 'checked', 1);
        
        // LAYER 1: Redis SET NX (atomic, < 1ms)
        $key = self::RECENT_KEY_PREFIX . $messageHash;
        
        // SET returns true if key was created (new message)
        // Returns false if key already exists (duplicate)
        $isNew = Redis::set($key, '1', 'NX', 'EX', $this->recentTtl);
        
        if (!$isNew) {
            // Duplicate caught in Layer 1 (recent message)
            Redis::hincrby(self::STATS_KEY, 'duplicates_layer1', 1);
            Log::debug("AIS Dedup: Layer 1 duplicate", ['hash' => $messageHash]);
            return true;
        }
        
        // LAYER 2: Bloom Filter (historical check)
        try {
            // BF.ADD returns 1 if item is new, 0 if probably exists
            $bloomResult = Redis::rawCommand('BF.ADD', self::BLOOM_KEY, $messageHash);
            
            if ($bloomResult === 0) {
                // Bloom filter says it probably exists
                // This could be a false positive, so we log but continue
                Redis::hincrby(self::STATS_KEY, 'bloom_probable_dups', 1);
                Log::debug("AIS Dedup: Bloom filter hit (possible historical dup)", [
                    'hash' => $messageHash
                ]);
                // Note: We don't reject here because bloom has false positives
                // Layer 3 (PostgreSQL) will be the final arbiter
            }
        } catch (\Exception $e) {
            // Bloom filter might not be available, log and continue
            Log::warning("AIS Dedup: Bloom filter error", ['error' => $e->getMessage()]);
        }
        
        // Message passed Layer 1 and Layer 2, allow processing
        // Layer 3 (PostgreSQL UPSERT) will catch any remaining duplicates
        return false;
    }

    public function initializeBloomFilter(): void
    {
        try {
            // Check if bloom filter exists
            $exists = Redis::rawCommand('EXISTS', self::BLOOM_KEY);
            
            if (!$exists) {
                // Create bloom filter with specified capacity and error rate
                Redis::rawCommand(
                    'BF.RESERVE',
                    self::BLOOM_KEY,
                    (string) $this->bloomErrorRate,
                    (string) $this->bloomCapacity
                );
                
                Log::info("AIS Dedup: Bloom filter initialized", [
                    'capacity' => $this->bloomCapacity,
                    'error_rate' => $this->bloomErrorRate
                ]);
            }
        } catch (\Exception $e) {
            // BF.RESERVE fails if filter already exists, which is fine
            if (!str_contains($e->getMessage(), 'item exists')) {
                Log::error("AIS Dedup: Failed to initialize bloom filter", [
                    'error' => $e->getMessage()
                ]);
            }
        }
    }

    public function getStats(): array
    {
        $stats = Redis::hgetall(self::STATS_KEY);
        
        // Get bloom filter info if available
        $bloomInfo = [];
        try {
            $info = Redis::rawCommand('BF.INFO', self::BLOOM_KEY);
            if (is_array($info)) {
                $bloomInfo = $this->parseBloomInfo($info);
            }
        } catch (\Exception $e) {
            // Bloom filter might not exist yet
        }
        
        return [
            'checked' => (int) ($stats['checked'] ?? 0),
            'duplicates_layer1' => (int) ($stats['duplicates_layer1'] ?? 0),
            'bloom_probable_dups' => (int) ($stats['bloom_probable_dups'] ?? 0),
            'bloom_capacity' => $bloomInfo['Capacity'] ?? $this->bloomCapacity,
            'bloom_size' => $bloomInfo['Number of items inserted'] ?? 0,
            'bloom_filter_count' => $bloomInfo['Number of filters'] ?? 0,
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
```

## 5. Configuration

### 5.1 File: `config/ais.php`

```php
<?php

return [
    'dedup' => [
        // Layer 1: Redis SET NX TTL (seconds)
        'recent_ttl' => env('AIS_DEDUP_TTL', 300),
        
        // Layer 2: Bloom filter settings
        'bloom_capacity' => env('AIS_BLOOM_CAPACITY', 5000000),
        'bloom_error_rate' => env('AIS_BLOOM_ERROR_RATE', 0.0001),
    ],
];
```

### 5.2 Environment Variables

```env
# Deduplication Settings
AIS_DEDUP_TTL=300
AIS_BLOOM_CAPACITY=5000000
AIS_BLOOM_ERROR_RATE=0.0001
```

## 6. Service Provider Registration

### 6.1 File: `app/Providers/AISServiceProvider.php`

```php
<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use App\Services\AIS\DeduplicationService;
use App\Services\AIS\DeduplicationServiceInterface;

class AISServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(
            DeduplicationServiceInterface::class,
            DeduplicationService::class
        );
    }

    public function boot(): void
    {
        // Initialize bloom filter on boot
        if (!$this->app->runningInConsole() || $this->app->runningUnitTests()) {
            return;
        }
        
        try {
            $dedup = $this->app->make(DeduplicationServiceInterface::class);
            $dedup->initializeBloomFilter();
        } catch (\Exception $e) {
            // Log but don't fail boot
            \Log::warning('Failed to initialize bloom filter', ['error' => $e->getMessage()]);
        }
    }
}
```

## 7. Redis ReBloom Setup

### 7.1 Docker Compose Redis with ReBloom

```yaml
# docker-compose.yml
services:
  redis:
    image: redis/redis-stack-server:latest
    # or: redislabs/rebloom:latest
    ports:
      - "6379:6379"
    volumes:
      - redis_data:/data
    command: >
      redis-server
      --loadmodule /opt/redis-stack/lib/redisbloom.so
      --appendonly yes
```

### 7.2 Verify ReBloom is Loaded

```bash
redis-cli MODULE LIST
# Should show: name=bf (bloom filter module)
```

## 8. Unit Tests

### 8.1 File: `tests/Unit/Services/AIS/DeduplicationServiceTest.php`

```php
<?php

namespace Tests\Unit\Services\AIS;

use Tests\TestCase;
use App\Services\AIS\DeduplicationService;
use Illuminate\Support\Facades\Redis;

class DeduplicationServiceTest extends TestCase
{
    private DeduplicationService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new DeduplicationService();
        
        // Clean up test keys
        Redis::del('ais:dedup:test_hash');
        Redis::del('ais:dedup:stats');
    }

    /** @test */
    public function it_generates_deterministic_hash_for_same_message(): void
    {
        $message = '!AIVDM,1,1,,A,13HOI:0P00`SstvFnFbeGH6L088h,0*44';
        
        $hash1 = $this->service->generateHash($message);
        $hash2 = $this->service->generateHash($message);
        
        $this->assertEquals($hash1, $hash2);
        $this->assertEquals(32, strlen($hash1));
    }

    /** @test */
    public function it_generates_same_hash_regardless_of_case(): void
    {
        $message1 = '!AIVDM,1,1,,A,13HOI:0P00`SstvFnFbeGH6L088h,0*44';
        $message2 = '!aivdm,1,1,,a,13hoi:0p00`sstvfnfbegh6l088h,0*44';
        
        $hash1 = $this->service->generateHash($message1);
        $hash2 = $this->service->generateHash($message2);
        
        $this->assertEquals($hash1, $hash2);
    }

    /** @test */
    public function it_removes_tag_block_before_hashing(): void
    {
        $withTag = '\s:2573135,c:1671620143*0B\!AIVDM,1,1,,A,16:=?;0P00,0*44';
        $withoutTag = '!AIVDM,1,1,,A,16:=?;0P00,0*44';
        
        $hash1 = $this->service->generateHash($withTag);
        $hash2 = $this->service->generateHash($withoutTag);
        
        $this->assertEquals($hash1, $hash2);
    }

    /** @test */
    public function it_generates_different_hashes_for_different_messages(): void
    {
        $message1 = '!AIVDM,1,1,,A,13HOI:0P00`SstvFnFbeGH6L088h,0*44';
        $message2 = '!AIVDM,1,1,,B,15M67FC000G?q7fK>g:o7@1:0L3S,0*5C';
        
        $hash1 = $this->service->generateHash($message1);
        $hash2 = $this->service->generateHash($message2);
        
        $this->assertNotEquals($hash1, $hash2);
    }

    /** @test */
    public function it_detects_duplicate_on_second_check(): void
    {
        $hash = 'test_' . uniqid();
        
        // First check should return false (not duplicate)
        $firstCheck = $this->service->isDuplicate($hash);
        $this->assertFalse($firstCheck);
        
        // Second check should return true (duplicate)
        $secondCheck = $this->service->isDuplicate($hash);
        $this->assertTrue($secondCheck);
    }

    /** @test */
    public function it_tracks_statistics(): void
    {
        $hash1 = 'stats_test_' . uniqid();
        $hash2 = 'stats_test_' . uniqid();
        
        $this->service->isDuplicate($hash1);
        $this->service->isDuplicate($hash1); // duplicate
        $this->service->isDuplicate($hash2);
        
        $stats = $this->service->getStats();
        
        $this->assertGreaterThanOrEqual(3, $stats['checked']);
        $this->assertGreaterThanOrEqual(1, $stats['duplicates_layer1']);
    }
}
```

## 9. Acceptance Criteria

- [ ] `generateHash()` produces identical output for identical NMEA input
- [ ] `generateHash()` removes tag blocks containing timestamps
- [ ] `generateHash()` is case-insensitive
- [ ] `isDuplicate()` returns FALSE for first occurrence of hash
- [ ] `isDuplicate()` returns TRUE for subsequent occurrences within TTL
- [ ] Bloom filter initializes with correct capacity and error rate
- [ ] Statistics accurately track checked/duplicate counts
- [ ] Service works correctly with Redis ReBloom module
- [ ] Unit tests pass with 100% coverage of core methods

## 10. Performance Benchmarks

| Operation | Target | Measured |
|-----------|--------|----------|
| generateHash() | < 0.1ms | TBD |
| isDuplicate() - new | < 1ms | TBD |
| isDuplicate() - duplicate | < 0.5ms | TBD |
| Memory per 1M hashes (Bloom) | < 2MB | TBD |