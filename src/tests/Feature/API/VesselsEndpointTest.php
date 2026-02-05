<?php

declare(strict_types=1);

namespace Tests\Feature\API;

use App\Models\AISMessage;
use App\Models\Vessel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Testes de integração para endpoints de embarcações.
 *
 * Testa os endpoints da API REST para gerenciamento de
 * embarcações cacheadas no sistema AIS.
 */
class VesselsEndpointTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Testa listagem de embarcações.
     *
     * Arrange: Cria embarcações de teste
     * Act: Faz requisição GET para /api/v1/vessels
     * Assert: Verifica resposta com estrutura de paginação
     */
    public function test_deve_listar_vessels(): void
    {
        // Arrange
        Vessel::factory()->count(10)->create();

        // Act
        $response = $this->getJson('/api/v1/vessels');

        // Assert
        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'mmsi',
                        'nome',
                        'imo',
                        'callsign',
                        'tipo',
                        'dimensoes',
                        'bandeira',
                        'ultima_posicao',
                        'ultima_atualizacao',
                        '_links',
                    ],
                ],
                'links',
                'meta',
            ])
            ->assertJsonPath('meta.total', 10);
    }

    /**
     * Testa filtro por embarcações ativas.
     *
     * Arrange: Cria embarcações com diferentes timestamps de atividade
     * Act: Faz requisição com filtro ?ativos=true
     * Assert: Verifica retorno apenas de embarcações ativas nas últimas 24h
     */
    public function test_deve_filtrar_por_ativos(): void
    {
        // Arrange
        Vessel::factory()->create([
            'mmsi'             => '111111111',
            'last_position_at' => now()->subHours(12),
        ]);
        Vessel::factory()->create([
            'mmsi'             => '222222222',
            'last_position_at' => now()->subDays(3),
        ]);

        // Act
        $response = $this->getJson('/api/v1/vessels?ativos=true');

        // Assert
        $response->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.mmsi', '111111111');
    }

    /**
     * Testa busca por nome de embarcação.
     *
     * Arrange: Cria embarcações com diferentes nomes
     * Act: Faz requisição GET para /api/v1/vessels/search?q=SANTOS
     * Assert: Verifica retorno apenas de embarcações com nome correspondente
     */
    public function test_deve_buscar_por_nome(): void
    {
        // Arrange
        Vessel::factory()->create([
            'mmsi' => '111111111',
            'name' => 'SANTOS EXPRESS',
        ]);
        Vessel::factory()->create([
            'mmsi' => '222222222',
            'name' => 'RIO PLAZA',
        ]);
        Vessel::factory()->create([
            'mmsi' => '333333333',
            'name' => 'SANTOS STAR',
        ]);

        // Act
        $response = $this->getJson('/api/v1/vessels/search?q=SANTOS');

        // Assert
        $response->assertOk()
            ->assertJsonPath('meta.total', 2);

        $mmsis = collect($response->json('data'))->pluck('mmsi')->toArray();
        $this->assertContains('111111111', $mmsis);
        $this->assertContains('333333333', $mmsis);
        $this->assertNotContains('222222222', $mmsis);
    }

    /**
     * Testa retorno de histórico de posições.
     *
     * Arrange: Cria embarcação e mensagens associadas
     * Act: Faz requisição GET para /api/v1/vessels/{mmsi}/positions
     * Assert: Verifica retorno das posições da embarcação
     */
    public function test_deve_retornar_historico_posicoes(): void
    {
        // Arrange
        $mmsi = '123456789';
        Vessel::factory()->create([
            'mmsi' => $mmsi,
            'name' => 'TEST VESSEL',
        ]);

        AISMessage::factory()->create([
            'mmsi'              => $mmsi,
            'latitude'          => -23.9605,
            'longitude'         => -46.3332,
            'speed_over_ground' => 10.5,
            'received_at'       => now()->subHours(2),
        ]);
        AISMessage::factory()->create([
            'mmsi'              => $mmsi,
            'latitude'          => -23.9650,
            'longitude'         => -46.3380,
            'speed_over_ground' => 11.0,
            'received_at'       => now()->subHour(),
        ]);

        // Act
        $response = $this->getJson('/api/v1/vessels/' . $mmsi . '/positions');

        // Assert
        $response->assertOk()
            ->assertJsonStructure([
                'mmsi',
                'nome',
                'posicoes',
                'total',
            ])
            ->assertJsonPath('mmsi', $mmsi)
            ->assertJsonPath('nome', 'TEST VESSEL')
            ->assertJsonPath('total', 2)
            ->assertJsonPath('posicoes.0.speed', 10.5)
            ->assertJsonPath('posicoes.1.speed', 11.0);
    }

    /**
     * Testa exibir embarcação específica.
     *
     * Arrange: Cria embarcação de teste
     * Act: Faz requisição GET para /api/v1/vessels/{mmsi}
     * Assert: Verifica retorno dos dados da embarcação
     */
    public function test_deve_exibir_vessel_especifico(): void
    {
        // Arrange
        $vessel = Vessel::factory()->create([
            'mmsi'        => '123456789',
            'name'        => 'NAVIOS TESTE',
            'imo'         => '9123456',
            'callsign'    => 'PRTEST',
            'vessel_type' => 70,
            'flag'        => 'BR',
        ]);

        // Act
        $response = $this->getJson('/api/v1/vessels/123456789');

        // Assert
        $response->assertOk()
            ->assertJsonPath('data.mmsi', '123456789')
            ->assertJsonPath('data.nome', 'NAVIOS TESTE')
            ->assertJsonPath('data.imo', '9123456')
            ->assertJsonPath('data.callsign', 'PRTEST')
            ->assertJsonPath('data.tipo', 70)
            ->assertJsonPath('data.bandeira', 'BR');
    }

    /**
     * Testa validação de MMSI inválido na busca de posições.
     *
     * Arrange: Sem preparação específica
     * Act: Faz requisição com MMSI inválido
     * Assert: Verifica exceção InvalidArgumentException
     */
    public function test_deve_validar_mmsi_invalido(): void
    {
        // Act & Assert
        $this->getJson('/api/v1/vessels/12345/positions')
            ->assertUnprocessable();
    }

    /**
     * Testa busca por nome com resultado vazio.
     *
     * Arrange: Cria embarcações com nomes específicos
     * Act: Faz busca por termo que não existe
     * Assert: Verifica retorno com lista vazia
     */
    public function test_deve_retornar_lista_vazia_para_busca_inexistente(): void
    {
        // Arrange
        Vessel::factory()->create([
            'mmsi' => '111111111',
            'name' => 'SANTOS EXPRESS',
        ]);

        // Act
        $response = $this->getJson('/api/v1/vessels/search?q=XYZ123');

        // Assert
        $response->assertOk()
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('data', []);
    }

    /**
     * Testa filtro por tipo de embarcação.
     *
     * Arrange: Cria embarcações de diferentes tipos
     * Act: Faz requisição com filtro ?tipo=70
     * Assert: Verifica retorno apenas de embarcações do tipo especificado
     */
    public function test_deve_filtrar_por_tipo(): void
    {
        // Arrange
        Vessel::factory()->create([
            'mmsi'        => '111111111',
            'vessel_type' => 70,
        ]);
        Vessel::factory()->create([
            'mmsi'        => '222222222',
            'vessel_type' => 80,
        ]);

        // Act
        $response = $this->getJson('/api/v1/vessels?tipo=70');

        // Assert
        $response->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.mmsi', '111111111')
            ->assertJsonPath('data.0.tipo', 70);
    }

    /**
     * Testa limite de posições no histórico.
     *
     * Arrange: Cria embarcação com várias mensagens
     * Act: Faz requisição com parâmetro limite=5
     * Assert: Verifica retorno com máximo de posições especificadas
     */
    public function test_deve_limitar_posicoes(): void
    {
        // Arrange
        $mmsi = '123456789';
        Vessel::factory()->create([
            'mmsi' => $mmsi,
            'name' => 'LIMIT TEST',
        ]);

        for ($i = 0; $i < 10; $i++) {
            AISMessage::factory()->create([
                'mmsi'        => $mmsi,
                'received_at' => now()->subHours($i),
            ]);
        }

        // Act
        $response = $this->getJson('/api/v1/vessels/' . $mmsi . '/positions?limite=5');

        // Assert
        $response->assertOk()
            ->assertJsonPath('total', 5);
    }
}
