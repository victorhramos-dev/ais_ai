<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\UsesAisConnection;
use Illuminate\Database\Eloquent\Model;

/**
 * Modelo para configuracoes runtime do sistema.
 */
class SystemConfig extends Model
{
    use UsesAisConnection;

    public $timestamps = false;

    protected $table = 'system_config';

    protected $fillable = [
        'key',
        'value',
        'description',
    ];

    protected $casts = [
        'value'      => 'array',
        'updated_at' => 'datetime',
    ];

    public static function getValue(string $key, mixed $default = null): mixed
    {
        $config = static::where('key', $key)->first();

        return $config?->value ?? $default;
    }

    public static function setValue(string $key, mixed $value): void
    {
        static::updateOrCreate(
            ['key' => $key],
            ['value' => $value, 'updated_at' => now()],
        );
    }
}
