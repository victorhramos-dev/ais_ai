# SPEC-01: Database Schema & Migrations

## Document Metadata
- **Version**: 1.0.0
- **Status**: APPROVED
- **Depends On**: SPEC-00

---

## 1. Overview

PostgreSQL 15+ database schema with partitioning for time-series AIS data.

## 2. Connection Configuration

```php
// config/database.php - Add to 'connections' array
'ais' => [
    'driver' => 'pgsql',
    'host' => env('AIS_DB_HOST', '127.0.0.1'),
    'port' => env('AIS_DB_PORT', '5550'),
    'database' => env('AIS_DB_DATABASE', 'ais_db'),
    'username' => env('AIS_DB_USERNAME', 'ais_user'),
    'password' => env('AIS_DB_PASSWORD', ''),
    'charset' => 'utf8',
    'prefix' => '',
    'schema' => 'public',
    'sslmode' => 'prefer',
],
```

## 3. Tables Specification

### 3.1 Table: `ais_messages`

**Purpose**: Store all received AIS messages with deduplication.

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGSERIAL | PRIMARY KEY | Auto-increment ID |
| message_hash | CHAR(32) | NOT NULL, UNIQUE | SHA256 truncated hash |
| raw_message | TEXT | NOT NULL | Original NMEA sentence |
| message_type | SMALLINT | NOT NULL | AIS message type (1-27) |
| mmsi | CHAR(9) | NOT NULL | Maritime Mobile Service Identity |
| payload | JSONB | NOT NULL | Parsed AIS data |
| latitude | DECIMAL(9,6) | NULL | Extracted latitude |
| longitude | DECIMAL(9,6) | NULL | Extracted longitude |
| speed | DECIMAL(5,1) | NULL | Speed over ground (knots) |
| course | DECIMAL(5,1) | NULL | Course over ground (degrees) |
| heading | SMALLINT | NULL | True heading (degrees) |
| nav_status | SMALLINT | NULL | Navigation status code |
| antenna_id | UUID | FK → antennas.id | Source antenna |
| received_at | TIMESTAMPTZ | NOT NULL, DEFAULT NOW() | Reception timestamp |
| created_at | TIMESTAMPTZ | DEFAULT NOW() | Record creation |

**Partitioning**: BY RANGE (received_at) - Monthly partitions

**Indexes**:
```sql
CREATE INDEX idx_ais_messages_mmsi ON ais_messages(mmsi);
CREATE INDEX idx_ais_messages_type ON ais_messages(message_type);
CREATE INDEX idx_ais_messages_received ON ais_messages(received_at DESC);
CREATE INDEX idx_ais_messages_position ON ais_messages(latitude, longitude) 
    WHERE latitude IS NOT NULL;
CREATE INDEX idx_ais_messages_recent ON ais_messages(received_at DESC) 
    WHERE received_at > NOW() - INTERVAL '24 hours';
```

### 3.2 Table: `vessels`

**Purpose**: Cache vessel static information (from message types 5, 24).

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | UUID | PRIMARY KEY, DEFAULT gen_random_uuid() | Unique ID |
| mmsi | CHAR(9) | NOT NULL, UNIQUE | Vessel MMSI |
| imo | VARCHAR(10) | NULL | IMO number |
| name | VARCHAR(100) | NULL | Vessel name |
| callsign | VARCHAR(10) | NULL | Radio callsign |
| vessel_type | SMALLINT | NULL | Ship type code |
| vessel_type_name | VARCHAR(50) | NULL | Ship type description |
| length | DECIMAL(6,2) | NULL | Length in meters |
| width | DECIMAL(5,2) | NULL | Beam in meters |
| draught | DECIMAL(4,2) | NULL | Draught in meters |
| destination | VARCHAR(100) | NULL | Reported destination |
| eta | TIMESTAMPTZ | NULL | Estimated time of arrival |
| last_position | JSONB | NULL | {lat, lon, speed, course, timestamp} |
| message_count | INTEGER | DEFAULT 0 | Total messages received |
| first_seen_at | TIMESTAMPTZ | DEFAULT NOW() | First message timestamp |
| last_seen_at | TIMESTAMPTZ | DEFAULT NOW() | Last message timestamp |
| created_at | TIMESTAMPTZ | DEFAULT NOW() | Record creation |
| updated_at | TIMESTAMPTZ | DEFAULT NOW() | Last update |

**Indexes**:
```sql
CREATE INDEX idx_vessels_name ON vessels(name) WHERE name IS NOT NULL;
CREATE INDEX idx_vessels_type ON vessels(vessel_type);
CREATE INDEX idx_vessels_last_seen ON vessels(last_seen_at DESC);
```

### 3.3 Table: `analysis_summaries`

**Purpose**: Store LLM-generated analysis results.

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | UUID | PRIMARY KEY, DEFAULT gen_random_uuid() | Unique ID |
| trigger_type | VARCHAR(20) | NOT NULL | 'interval' or 'batch' |
| interval_minutes | INTEGER | NOT NULL | Analysis interval used |
| message_count | INTEGER | NOT NULL | Messages analyzed |
| period_start | TIMESTAMPTZ | NOT NULL | Analysis period start |
| period_end | TIMESTAMPTZ | NOT NULL | Analysis period end |
| prompt_sent | TEXT | NOT NULL | Prompt sent to LLM |
| raw_response | TEXT | NOT NULL | Raw LLM response |
| parsed_response | JSONB | NULL | Parsed JSON response |
| events | JSONB | DEFAULT '[]' | Extracted events array |
| risk_level | VARCHAR(10) | NULL | LOW/MEDIUM/HIGH/CRITICAL |
| executive_summary | TEXT | NULL | Extracted summary |
| processing_time_ms | INTEGER | NULL | LLM response time |
| model_used | VARCHAR(50) | NULL | LLM model identifier |
| generated_at | TIMESTAMPTZ | DEFAULT NOW() | Generation timestamp |
| created_at | TIMESTAMPTZ | DEFAULT NOW() | Record creation |

**Indexes**:
```sql
CREATE INDEX idx_analysis_generated ON analysis_summaries(generated_at DESC);
CREATE INDEX idx_analysis_risk ON analysis_summaries(risk_level);
CREATE INDEX idx_analysis_events ON analysis_summaries USING GIN(events);
```

### 3.4 Table: `antennas`

**Purpose**: Antenna/receiver configuration and status.

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | UUID | PRIMARY KEY, DEFAULT gen_random_uuid() | Unique ID |
| name | VARCHAR(100) | NOT NULL | Friendly name |
| host | VARCHAR(255) | NOT NULL | Hostname or IP |
| port | INTEGER | NOT NULL | TCP/UDP port |
| protocol | VARCHAR(10) | NOT NULL, DEFAULT 'TCP' | TCP or UDP |
| status | VARCHAR(20) | DEFAULT 'offline' | online/offline/paused/error |
| last_message_at | TIMESTAMPTZ | NULL | Last message received |
| last_heartbeat_at | TIMESTAMPTZ | NULL | Last health check |
| messages_today | INTEGER | DEFAULT 0 | Daily message counter |
| error_message | TEXT | NULL | Last error if any |
| config | JSONB | DEFAULT '{}' | Additional config |
| is_active | BOOLEAN | DEFAULT true | Enable/disable flag |
| created_at | TIMESTAMPTZ | DEFAULT NOW() | Record creation |
| updated_at | TIMESTAMPTZ | DEFAULT NOW() | Last update |

**Constraints**:
```sql
ALTER TABLE antennas ADD CONSTRAINT uq_antenna_endpoint 
    UNIQUE (host, port, protocol);
```

### 3.5 Table: `system_config`

**Purpose**: Runtime configuration storage.

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | SERIAL | PRIMARY KEY | Auto-increment ID |
| key | VARCHAR(100) | NOT NULL, UNIQUE | Configuration key |
| value | JSONB | NOT NULL | Configuration value |
| description | TEXT | NULL | Human-readable description |
| updated_at | TIMESTAMPTZ | DEFAULT NOW() | Last update |

**Default Values**:
```sql
INSERT INTO system_config (key, value, description) VALUES
('analysis_interval_minutes', '3', 'Minutes between LLM analyses'),
('analysis_batch_size', '100', 'Messages to trigger batch analysis'),
('dedup_bloom_capacity', '5000000', 'Bloom filter capacity'),
('dedup_bloom_error_rate', '0.0001', 'Bloom filter error rate'),
('dedup_recent_ttl_seconds', '300', 'Redis SET NX TTL'),
('parser_worker_count', '2', 'Python parser processes'),
('buffer_max_size', '50', 'Message buffer max size'),
('buffer_max_age_seconds', '2', 'Message buffer max age');
```

## 4. Laravel Migrations

### 4.1 Migration: create_ais_messages_table.php

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'ais';

    public function up(): void
    {
        // Create partitioned table
        DB::statement("
            CREATE TABLE ais_messages (
                id BIGSERIAL,
                message_hash CHAR(32) NOT NULL,
                raw_message TEXT NOT NULL,
                message_type SMALLINT NOT NULL,
                mmsi CHAR(9) NOT NULL,
                payload JSONB NOT NULL,
                latitude DECIMAL(9,6),
                longitude DECIMAL(9,6),
                speed DECIMAL(5,1),
                course DECIMAL(5,1),
                heading SMALLINT,
                nav_status SMALLINT,
                antenna_id UUID,
                received_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                created_at TIMESTAMPTZ DEFAULT NOW(),
                PRIMARY KEY (id, received_at),
                CONSTRAINT uq_message_hash UNIQUE (message_hash, received_at)
            ) PARTITION BY RANGE (received_at)
        ");

        // Create initial partitions (current month + next month)
        $currentMonth = now()->format('Y_m');
        $nextMonth = now()->addMonth()->format('Y_m');
        $currentStart = now()->startOfMonth()->toDateString();
        $nextStart = now()->addMonth()->startOfMonth()->toDateString();
        $afterNext = now()->addMonths(2)->startOfMonth()->toDateString();

        DB::statement("
            CREATE TABLE ais_messages_{$currentMonth} 
            PARTITION OF ais_messages 
            FOR VALUES FROM ('{$currentStart}') TO ('{$nextStart}')
        ");

        DB::statement("
            CREATE TABLE ais_messages_{$nextMonth} 
            PARTITION OF ais_messages 
            FOR VALUES FROM ('{$nextStart}') TO ('{$afterNext}')
        ");

        // Create indexes
        DB::statement('CREATE INDEX idx_ais_messages_mmsi ON ais_messages(mmsi)');
        DB::statement('CREATE INDEX idx_ais_messages_type ON ais_messages(message_type)');
        DB::statement('CREATE INDEX idx_ais_messages_received ON ais_messages(received_at DESC)');
        DB::statement('CREATE INDEX idx_ais_messages_position ON ais_messages(latitude, longitude) WHERE latitude IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS ais_messages CASCADE');
    }
};
```

### 4.2 Migration: create_vessels_table.php

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'ais';

    public function up(): void
    {
        Schema::create('vessels', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->char('mmsi', 9)->unique();
            $table->string('imo', 10)->nullable();
            $table->string('name', 100)->nullable();
            $table->string('callsign', 10)->nullable();
            $table->smallInteger('vessel_type')->nullable();
            $table->string('vessel_type_name', 50)->nullable();
            $table->decimal('length', 6, 2)->nullable();
            $table->decimal('width', 5, 2)->nullable();
            $table->decimal('draught', 4, 2)->nullable();
            $table->string('destination', 100)->nullable();
            $table->timestampTz('eta')->nullable();
            $table->jsonb('last_position')->nullable();
            $table->integer('message_count')->default(0);
            $table->timestampTz('first_seen_at')->useCurrent();
            $table->timestampTz('last_seen_at')->useCurrent();
            $table->timestampsTz();

            $table->index('name');
            $table->index('vessel_type');
            $table->index('last_seen_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vessels');
    }
};
```

### 4.3 Migration: create_analysis_summaries_table.php

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'ais';

    public function up(): void
    {
        Schema::create('analysis_summaries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('trigger_type', 20);
            $table->integer('interval_minutes');
            $table->integer('message_count');
            $table->timestampTz('period_start');
            $table->timestampTz('period_end');
            $table->text('prompt_sent');
            $table->text('raw_response');
            $table->jsonb('parsed_response')->nullable();
            $table->jsonb('events')->default('[]');
            $table->string('risk_level', 10)->nullable();
            $table->text('executive_summary')->nullable();
            $table->integer('processing_time_ms')->nullable();
            $table->string('model_used', 50)->nullable();
            $table->timestampTz('generated_at')->useCurrent();
            $table->timestampTz('created_at')->useCurrent();

            $table->index('generated_at');
            $table->index('risk_level');
        });

        // GIN index for JSONB events
        DB::statement('CREATE INDEX idx_analysis_events ON analysis_summaries USING GIN(events)');
    }

    public function down(): void
    {
        Schema::dropIfExists('analysis_summaries');
    }
};
```

### 4.4 Migration: create_antennas_table.php

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'ais';

    public function up(): void
    {
        Schema::create('antennas', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 100);
            $table->string('host', 255);
            $table->integer('port');
            $table->string('protocol', 10)->default('TCP');
            $table->string('status', 20)->default('offline');
            $table->timestampTz('last_message_at')->nullable();
            $table->timestampTz('last_heartbeat_at')->nullable();
            $table->integer('messages_today')->default(0);
            $table->text('error_message')->nullable();
            $table->jsonb('config')->default('{}');
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();

            $table->unique(['host', 'port', 'protocol'], 'uq_antenna_endpoint');
            $table->index('status');
            $table->index('is_active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('antennas');
    }
};
```

### 4.5 Migration: create_system_config_table.php

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'ais';

    public function up(): void
    {
        Schema::create('system_config', function (Blueprint $table) {
            $table->id();
            $table->string('key', 100)->unique();
            $table->jsonb('value');
            $table->text('description')->nullable();
            $table->timestampTz('updated_at')->useCurrent();
        });

        // Insert default values
        DB::table('system_config')->insert([
            ['key' => 'analysis_interval_minutes', 'value' => '3', 'description' => 'Minutes between LLM analyses'],
            ['key' => 'analysis_batch_size', 'value' => '100', 'description' => 'Messages to trigger batch analysis'],
            ['key' => 'dedup_bloom_capacity', 'value' => '5000000', 'description' => 'Bloom filter capacity'],
            ['key' => 'dedup_bloom_error_rate', 'value' => '0.0001', 'description' => 'Bloom filter error rate'],
            ['key' => 'dedup_recent_ttl_seconds', 'value' => '300', 'description' => 'Redis SET NX TTL'],
            ['key' => 'parser_worker_count', 'value' => '2', 'description' => 'Python parser processes'],
            ['key' => 'buffer_max_size', 'value' => '50', 'description' => 'Message buffer max size'],
            ['key' => 'buffer_max_age_seconds', 'value' => '2', 'description' => 'Message buffer max age'],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('system_config');
    }
};
```

## 5. Eloquent Models

### 5.1 Model Traits

```php
// app/Models/Concerns/UsesAisConnection.php
<?php

namespace App\Models\Concerns;

trait UsesAisConnection
{
    public function getConnectionName()
    {
        return 'ais';
    }
}
```

### 5.2 Model Stubs

Each model MUST:
- Use `UsesAisConnection` trait
- Define `$connection = 'ais'`
- Use appropriate casts for JSONB fields
- Define relationships

---

## 6. Acceptance Criteria

- [ ] All migrations run without errors on PostgreSQL 15+
- [ ] Partitioned table creates monthly partitions automatically
- [ ] Unique constraint on message_hash prevents duplicates
- [ ] JSONB indexes support efficient querying
- [ ] Foreign key from ais_messages to antennas works correctly
- [ ] Default system_config values are inserted