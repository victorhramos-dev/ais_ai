<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Conexões de banco que devem usar transações durante testes.
     *
     * O sistema AIS usa uma conexão separada 'ais' para PostgreSQL.
     * Esta propriedade garante que RefreshDatabase funcione corretamente
     * com ambas as conexões.
     *
     * @var array<int, string>
     */
    protected array $connectionsToTransact = ['pgsql', 'ais'];
}
