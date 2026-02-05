<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\UsesAisConnection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Modelo para cache de dados de embarcacoes.
 *
 * @property string              $id
 * @property string              $mmsi
 * @property string|null         $imo
 * @property string|null         $name
 * @property string|null         $callsign
 * @property int|null            $vessel_type
 * @property string|null         $vessel_type_name
 * @property float|null          $length
 * @property float|null          $width
 * @property float|null          $draught
 * @property string|null         $destination
 * @property \Carbon\Carbon|null $eta
 * @property array|null          $last_position
 * @property int                 $message_count
 * @property \Carbon\Carbon|null $first_seen_at
 * @property \Carbon\Carbon|null $last_seen_at
 * @property string|null         $flag
 * @property \Carbon\Carbon|null $created_at
 * @property \Carbon\Carbon|null $updated_at
 */
class Vessel extends Model
{
    use HasFactory;
    use HasUuids;
    use UsesAisConnection;

    protected $table = 'vessels';

    protected $fillable = [
        'mmsi',
        'imo',
        'name',
        'callsign',
        'vessel_type',
        'vessel_type_name',
        'length',
        'width',
        'draught',
        'destination',
        'eta',
        'last_position',
        'message_count',
        'first_seen_at',
        'last_seen_at',
    ];

    protected $casts = [
        'vessel_type'   => 'integer',
        'length'        => 'decimal:2',
        'width'         => 'decimal:2',
        'draught'       => 'decimal:2',
        'eta'           => 'datetime',
        'last_position' => 'array',
        'message_count' => 'integer',
        'first_seen_at' => 'datetime',
        'last_seen_at'  => 'datetime',
    ];
}
