<?php

declare(strict_types=1);

namespace Tests\Feature\API;

use App\Models\AISMessage;
use App\Models\Antenna;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Testes de integração para endpoints de mensagens AIS.
 *
 * Testa os endpoints da API REST para gerenciamento de
 * mensagens AIS recebidas pelo sistema de processamento.
 */
class MessagesEndpointTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Configuração do ambiente de teste.
     */
    protected function setUp(): void
    {
        parent::setUp();

        // Criar antena para associar às mensagens
        Antenna::factory()->create([
            'id'        => 1,
            'name'      => 'Antena Teste',
            'host'      => 'test.local',
            'port'      => 5001,
            'protocol'  => 'TCP',
            'is_active' => true,
        ]);
    }

    /**
     * Testa listagem de mensagens com paginação.
     *
     * Arrange: Cria mensagens de teste
     * Act: Faz requisição GET para /api/v1/messages
     * Assert: Verifica resposta com estrutura de paginação
     */
    public function test_deve_listar_mensagens(): void
    {
        // Arrange
        AISMessage::factory()->count(15)->create([
            'antenna_id' => 1,
        ]);

        // Act
        $response = $this->getJson('/api/v1/messages');

        // Assert
        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id',
                        'mmsi',
                        'tipo_mensagem',
                        'recebida_em',
                        'posicao',
                        'navegacao',
                        'status_navegacao',
                        '_links',
                    ],
                ],
                'links',
                'meta',
            ])
            ->assertJsonPath('meta.total', 15);
    }

    /**
     * Testa filtro por MMSI.
     *
     * Arrange: Cria mensagens com diferentes MMSI
     * Act: Faz requisição com filtro ?mmsi=123456789
     * Assert: Verifica retorno apenas da embarcação filtrada
     */
    public function test_deve_filtrar_por_mmsi(): void
    {
        // Arrange
        $mmsiFiltro = '123456789';
        AISMessage::factory()->create([
            'mmsi'       => $mmsiFiltro,
            'antenna_id' => 1,
        ]);
        AISMessage::factory()->create([
            'mmsi'       => '987654321',
            'antenna_id' => 1,
        ]);

        // Act
        $response = $this->getJson('/api/v1/messages?mmsi=' . $mmsiFiltro);

        // Assert
        $response->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.mmsi', $mmsiFiltro);
    }

    /**
     * Testa filtro por tipo de mensagem.
     *
     * Arrange: Cria mensagens de diferentes tipos
     * Act: Faz requisição com filtro ?tipos=[1,3]
     * Assert: Verifica retorno apenas dos tipos filtrados
     */
    public function test_deve_filtrar_por_tipo(): void
    {
        // Arrange
        AISMessage::factory()->create([
            'message_type' => 1,
            'antenna_id'   => 1,
        ]);
        AISMessage::factory()->create([
            'message_type' => 3,
            'antenna_id'   => 1,
        ]);
        AISMessage::factory()->create([
            'message_type' => 5,
            'antenna_id'   => 1,
        ]);

        // Act
        $response = $this->getJson('/api/v1/messages?tipos=[1,3]');

        // Assert
        $response->assertOk()
            ->assertJsonPath('meta.total', 2);
    }

    /**
     * Testa filtro por período de datas.
     *
     * Arrange: Cria mensagens em diferentes datas
     * Act: Faz requisição com filtros data_inicio e data_fim
     * Assert: Verifica retorno apenas no período especificado
     */
    public function test_deve_filtrar_por_periodo(): void
    {
        // Arrange
        AISMessage::factory()->create([
            'received_at' => now()->subDays(5),
            'antenna_id'  => 1,
        ]);
        AISMessage::factory()->create([
            'received_at' => now()->subDay(),
            'antenna_id'  => 1,
        ]);
        AISMessage::factory()->create([
            'received_at' => now(),
            'antenna_id'  => 1,
        ]);

        // Act
        $response = $this->getJson('/api/v1/messages?data_inicio=' . now()->subDays(2)->toIso8601String());

        // Assert
        $response->assertOk()
            ->assertJsonPath('meta.total', 2);
    }

    /**
     * Testa funcionamento da paginação.
     *
     * Arrange: Cria mensagens suficientes para paginação
     * Act: Faz requisição com parâmetro por_pagina
     * Assert: Verifica retorno com quantidade correta e links de paginação
     */
    public function test_deve_paginacao_funcionar(): void
    {
        // Arrange
        AISMessage::factory()->count(25)->create([
            'antenna_id' => 1,
        ]);

        // Act
        $response = $this->getJson('/api/v1/messages?por_pagina=10');

        // Assert
        $response->assertOk()
            ->assertJsonPath('meta.per_page', 10)
            ->assertJsonPath('meta.total', 25)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 3);
    }

    /**
     * Testa validação de MMSI inválido.
     *
     * Arrange: Sem preparação específica
     * Act: Faz requisição com MMSI inválido
     * Assert: Verifica resposta com erro de validação (422)
     */
    public function test_deve_validar_mmsi_invalido(): void
    {
        // Act
        $response = $this->getJson('/api/v1/messages?mmsi=12345');

        // Assert
        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['mmsi']);
    }

    /**
     * Testa retorno de estatísticas.
     *
     * Arrange: Cria mensagens de teste
     * Act: Faz requisição GET para /api/v1/messages/stats
     * Assert: Verifica estrutura das estatísticas retornadas
     */
    public function test_deve_retornar_estatisticas(): void
    {
        // Arrange
        AISMessage::factory()->create([
            'message_type' => 1,
            'antenna_id'   => 1,
        ]);
        AISMessage::factory()->create([
            'message_type' => 3,
            'antenna_id'   => 1,
        ]);
        AISMessage::factory()->create([
            'message_type' => 1,
            'antenna_id'   => 1,
        ]);

        // Act
        $response = $this->getJson('/api/v1/messages/stats');

        // Assert
        $response->assertOk()
            ->assertJsonStructure([
                'total',
                'por_tipo',
                'por_mmsi',
                'periodo',
            ])
            ->assertJsonPath('total', 3)
            ->assertJsonPath('por_tipo.1', 2)
            ->assertJsonPath('por_tipo.3', 1);
    }

    /**
     * Testa exibir mensagem específica.
     *
     * Arrange: Cria mensagem de teste
     * Act: Faz requisição GET para /api/v1/messages/{id}
     * Assert: Verifica retorno dos dados da mensagem
     */
    public function test_deve_exibir_mensagem_especifica(): void
    {
        // Arrange
        $mensagem = AISMessage::factory()->create([
            'mmsi'              => '111111111',
            'message_type'      => 1,
            'latitude'          => -23.9605,
            'longitude'         => -46.3332,
            'speed_over_ground' => 12.5,
            'antenna_id'        => 1,
        ]);

        // Act
        $response = $this->getJson('/api/v1/messages/' . $mensagem->id);

        // Assert
        $response->assertOk()
            ->assertJsonPath('data.id', $mensagem->id)
            ->assertJsonPath('data.mmsi', '111111111')
            ->assertJsonPath('data.tipo_mensagem', 1)
            ->assertJsonPath('data.posicao.latitude', -23.9605)
            ->assertJsonPath('data.posicao.longitude', -46.3332)
            ->assertJsonPath('data.navegacao.velocidade', 12.5);
    }

    /**
     * Testa filtro por bounding box geográfico.
     *
     * Arrange: Cria mensagens em diferentes localizações
     * Act: Faz requisição com filtros lat_min, lat_max, lon_min, lon_max
     * Assert: Verifica retorno apenas de mensagens na área especificada
     */
    public function test_deve_filtrar_por_area_geografica(): void
    {
        // Arrange
        AISMessage::factory()->create([
            'latitude'   => -24.0,
            'longitude'  => -46.0,
            'antenna_id' => 1,
        ]);
        AISMessage::factory()->create([
            'latitude'   => -25.0,
            'longitude'  => -47.0,
            'antenna_id' => 1,
        ]);

        // Act
        $response = $this->getJson('/api/v1/messages?lat_min=-24.5&lat_max=-23.5&lon_min=-46.5&lon_max=-45.5');

        // Assert
        $response->assertOk()
            ->assertJsonPath('meta.total', 1);
    }
}
