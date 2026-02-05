<?php

declare(strict_types=1);

namespace App\Models\Concerns;

/**
 * Trait para models que utilizam a conexao AIS.
 *
 * Define a conexao padrao como 'ais' para todos os models
 * que representam tabelas do sistema AIS.
 */
trait UsesAisConnection
{
    public function getConnectionName(): string
    {
        return 'ais';
    }
}
