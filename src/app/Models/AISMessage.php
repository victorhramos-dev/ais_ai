<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\UsesAisConnection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Modelo para mensagens AIS processadas.
 *
 * @property int                 $id
 * @property string              $message_hash
 * @property string              $raw_message
 * @property string              $mmsi
 * @property int                 $message_type
 * @property float|null          $latitude
 * @property float|null          $longitude
 * @property float|null          $speed
 * @property float|null          $course
 * @property int|null            $heading
 * @property int|null            $navigation_status
 * @property \Carbon\Carbon|null $timestamp_ais
 * @property array|null          $parsed_data
 * @property int|null            $antenna_id
 * @property \Carbon\Carbon      $received_at
 * @property \Carbon\Carbon|null $created_at
 */
class AISMessage extends Model
{
    use HasFactory;
    use UsesAisConnection;

    public $timestamps = false;

    protected $table = 'ais_messages';

    protected $fillable = [
        'message_hash',
        'raw_message',
        'mmsi',
        'message_type',
        'latitude',
        'longitude',
        'speed',
        'course',
        'heading',
        'navigation_status',
        'timestamp_ais',
        'parsed_data',
        'antenna_id',
        'received_at',
    ];

    protected $casts = [
        'message_type'      => 'integer',
        'latitude'          => 'decimal:6',
        'longitude'         => 'decimal:6',
        'speed'             => 'decimal:1',
        'course'            => 'decimal:1',
        'heading'           => 'integer',
        'navigation_status' => 'integer',
        'timestamp_ais'     => 'datetime',
        'parsed_data'       => 'array',
        'received_at'       => 'datetime',
        'created_at'        => 'datetime',
    ];

    public function antenna(): BelongsTo
    {
        return $this->belongsTo(Antenna::class);
    }
}
