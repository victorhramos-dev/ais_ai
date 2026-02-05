<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\UsesAisConnection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Modelo para configuracao de antenas receptoras.
 *
 * @property string              $id
 * @property string              $name
 * @property string              $host
 * @property int                 $port
 * @property string              $protocol
 * @property string              $status
 * @property \Carbon\Carbon|null $last_message_at
 * @property \Carbon\Carbon|null $last_heartbeat_at
 * @property int                 $messages_today
 * @property string|null         $error_message
 * @property array|null          $config
 * @property bool                $is_active
 * @property \Carbon\Carbon|null $created_at
 * @property \Carbon\Carbon|null $updated_at
 */
class Antenna extends Model
{
    use HasFactory;
    use HasUuids;
    use UsesAisConnection;

    public const STATUS_ONLINE = 'online';

    public const STATUS_OFFLINE = 'offline';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_ERROR = 'error';

    public const PROTOCOL_TCP = 'TCP';

    public const PROTOCOL_UDP = 'UDP';

    protected $table = 'antennas';

    protected $fillable = [
        'name',
        'host',
        'port',
        'protocol',
        'status',
        'last_message_at',
        'last_heartbeat_at',
        'messages_today',
        'error_message',
        'config',
        'is_active',
    ];

    protected $casts = [
        'port'              => 'integer',
        'last_message_at'   => 'datetime',
        'last_heartbeat_at' => 'datetime',
        'messages_today'    => 'integer',
        'config'            => 'array',
        'is_active'         => 'boolean',
    ];

    public function messages(): HasMany
    {
        return $this->hasMany(AISMessage::class);
    }
}
