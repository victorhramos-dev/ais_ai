<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\UsesAisConnection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Modelo para resultados de analise LLM.
 *
 * @property string              $id
 * @property string              $trigger_type
 * @property int|null            $interval_minutes
 * @property int                 $message_count
 * @property \Carbon\Carbon|null $period_start
 * @property \Carbon\Carbon|null $period_end
 * @property string|null         $prompt_sent
 * @property string|null         $raw_response
 * @property array|null          $parsed_response
 * @property array|null          $events
 * @property string|null         $risk_level
 * @property string|null         $executive_summary
 * @property int|null            $processing_time_ms
 * @property string|null         $model_used
 * @property \Carbon\Carbon      $generated_at
 * @property \Carbon\Carbon|null $created_at
 */
class AnalysisSummary extends Model
{
    use HasFactory;
    use HasUuids;
    use UsesAisConnection;

    public const RISK_LOW = 'LOW';

    public const RISK_MEDIUM = 'MEDIUM';

    public const RISK_HIGH = 'HIGH';

    public const RISK_CRITICAL = 'CRITICAL';

    public const TRIGGER_INTERVAL = 'interval';

    public const TRIGGER_BATCH = 'batch';

    public $timestamps = false;

    protected $table = 'analysis_summaries';

    protected $fillable = [
        'trigger_type',
        'interval_minutes',
        'message_count',
        'period_start',
        'period_end',
        'prompt_sent',
        'raw_response',
        'parsed_response',
        'events',
        'risk_level',
        'executive_summary',
        'processing_time_ms',
        'model_used',
        'generated_at',
    ];

    protected $casts = [
        'interval_minutes'   => 'integer',
        'message_count'      => 'integer',
        'period_start'       => 'datetime',
        'period_end'         => 'datetime',
        'parsed_response'    => 'array',
        'events'             => 'array',
        'processing_time_ms' => 'integer',
        'generated_at'       => 'datetime',
        'created_at'         => 'datetime',
    ];
}
