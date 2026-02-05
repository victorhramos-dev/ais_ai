<?php

declare(strict_types=1);

namespace Tests\Feature\API;

use App\Models\AnalysisSummary;
use App\Services\AIS\AnalysisTriggerServiceInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

/**
 * Testes de integração para endpoints de análises LLM.
 *
 * Testa os endpoints da API REST para gerenciamento de
 * análises de tráfego marítimo geradas pelo sistema de IA.
 */
class AnalysisEndpointTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Cleanup após cada teste.
     */
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    /**
     * Testa listagem de análises.
     *
     * Arrange: Cria análises de teste
     * Act: Faz requisição GET para /api/v1/analysis
     * Assert: Verifica resposta com estrutura de paginação
     */
    public function test_deve_listar_analises(): void
    {
        // Arrange
        AnalysisSummary::factory()->count(10)->create([
            'risk_level'   => 'MEDIO',
            'trigger_type' => 'SCHEDULED',
        ]);

        // Act
        $response = $this->getJson('/api/v1/analysis');

        // Assert
        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id',
                        'resumo_executivo',
                        'nivel_risco',
                        'eventos_count',
                        'metricas',
                        'periodo_inicio',
                        'periodo_fim',
                        'gatilho',
                        'generated_at',
                        'processing_time_ms',
                        '_links',
                    ],
                ],
                'links',
                'meta',
            ])
            ->assertJsonPath('meta.total', 10);
    }

    /**
     * Testa filtro por nível de risco.
     *
     * Arrange: Cria análises com diferentes níveis de risco
     * Act: Faz requisição com filtro ?risco=ALTO
     * Assert: Verifica retorno apenas de análises com risco ALTO
     */
    public function test_deve_filtrar_por_risco(): void
    {
        // Arrange
        AnalysisSummary::factory()->create([
            'risk_level'   => 'BAIXO',
            'trigger_type' => 'SCHEDULED',
        ]);
        AnalysisSummary::factory()->create([
            'risk_level'   => 'ALTO',
            'trigger_type' => 'SCHEDULED',
        ]);

        // Act
        $response = $this->getJson('/api/v1/analysis?risco=ALTO');

        // Assert
        $response->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.nivel_risco', 'ALTO');
    }

    /**
     * Testa filtro por tipo de gatilho.
     *
     * Arrange: Cria análises com diferentes gatilhos
     * Act: Faz requisição com filtro ?gatilho=MANUAL
     * Assert: Verifica retorno apenas de análises acionadas manualmente
     */
    public function test_deve_filtrar_por_gatilho(): void
    {
        // Arrange
        AnalysisSummary::factory()->create([
            'risk_level'   => 'MEDIO',
            'trigger_type' => 'SCHEDULED',
        ]);
        AnalysisSummary::factory()->create([
            'risk_level'   => 'MEDIO',
            'trigger_type' => 'MANUAL',
        ]);

        // Act
        $response = $this->getJson('/api/v1/analysis?gatilho=MANUAL');

        // Assert
        $response->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.gatilho', 'MANUAL');
    }

    /**
     * Testa retorno da última análise.
     *
     * Arrange: Cria análises em diferentes datas
     * Act: Faz requisição GET para /api/v1/analysis/latest
     * Assert: Verifica retorno da análise mais recente
     */
    public function test_deve_retornar_ultima_analise(): void
    {
        // Arrange
        $antiga = AnalysisSummary::factory()->create([
            'generated_at' => now()->subDays(2),
            'risk_level'   => 'BAIXO',
        ]);
        $recente = AnalysisSummary::factory()->create([
            'generated_at' => now()->subHour(),
            'risk_level'   => 'ALTO',
        ]);

        // Act
        $response = $this->getJson('/api/v1/analysis/latest');

        // Assert
        $response->assertOk()
            ->assertJsonPath('data.id', $recente->id)
            ->assertJsonPath('data.nivel_risco', 'ALTO');
    }

    /**
     * Testa retorno quando não há análises.
     *
     * Arrange: Sem análises no banco
     * Act: Faz requisição para /api/v1/analysis/latest
     * Assert: Verifica resposta 404 com mensagem apropriada
     */
    public function test_deve_retornar404_quando_nao_ha_analises(): void
    {
        // Act
        $response = $this->getJson('/api/v1/analysis/latest');

        // Assert
        $response->assertNotFound()
            ->assertJsonPath('mensagem', 'Nenhuma análise encontrada');
    }

    /**
     * Testa exibir análise específica.
     *
     * Arrange: Cria análise de teste
     * Act: Faz requisição GET para /api/v1/analysis/{id}
     * Assert: Verifica retorno dos dados da análise
     */
    public function test_deve_exibir_analise_especifica(): void
    {
        // Arrange
        $analise = AnalysisSummary::factory()->create([
            'risk_level'        => 'CRITICO',
            'executive_summary' => 'Tráfego intenso detectado na área',
            'events_count'      => 15,
            'trigger_type'      => 'THRESHOLD',
        ]);

        // Act
        $response = $this->getJson('/api/v1/analysis/' . $analise->id);

        // Assert
        $response->assertOk()
            ->assertJsonPath('data.id', $analise->id)
            ->assertJsonPath('data.nivel_risco', 'CRITICO')
            ->assertJsonPath('data.resumo_executivo', 'Tráfego intenso detectado na área')
            ->assertJsonPath('data.eventos_count', 15)
            ->assertJsonPath('data.gatilho', 'THRESHOLD');
    }

    /**
     * Testa acionamento manual de análise.
     *
     * Arrange: Limpa cache de rate limiting
     * Act: Faz requisição POST para /api/v1/analysis/trigger
     * Assert: Verifica retorno 202 com status PROCESSING
     */
    public function test_deve_acionar_analise_manual(): void
    {
        // Arrange
        Cache::forget('ais:analysis:trigger:last');

        $mockService = Mockery::mock(AnalysisTriggerServiceInterface::class);
        $mockService->shouldReceive('forceTrigger')
            ->with(false)
            ->andReturn('analysis-uuid-123');
        $this->app->instance(AnalysisTriggerServiceInterface::class, $mockService);

        // Act
        $response = $this->postJson('/api/v1/analysis/trigger');

        // Assert
        $response->assertAccepted()
            ->assertJsonPath('mensagem', 'Análise acionada com sucesso')
            ->assertJsonPath('analysis_id', 'analysis-uuid-123')
            ->assertJsonPath('status', 'PROCESSING');
    }

    /**
     * Testa rate limiting de acionamentos.
     *
     * Arrange: Simula acionamento recente (dentro do cooldown)
     * Act: Faz requisição POST para /api/v1/analysis/trigger
     * Assert: Verifica resposta 429 com tempo restante
     */
    public function test_deve_rate_limitar_acionamentos(): void
    {
        // Arrange
        Cache::put('ais:analysis:trigger:last', now()->subSeconds(10), 60);

        // Act
        $response = $this->postJson('/api/v1/analysis/trigger');

        // Assert
        $response->assertTooManyRequests()
            ->assertJsonPath('erro', 'Rate limit excedido')
            ->assertJsonStructure(['tempo_restante_segundos']);
    }

    /**
     * Testa filtro por período de datas.
     *
     * Arrange: Cria análises em diferentes datas
     * Act: Faz requisição com filtros data_inicio e data_fim
     * Assert: Verifica retorno apenas de análises no período
     */
    public function test_deve_filtrar_por_periodo(): void
    {
        // Arrange
        AnalysisSummary::factory()->create([
            'generated_at' => now()->subDays(10),
            'period_start' => now()->subDays(12),
            'period_end'   => now()->subDays(8),
        ]);
        AnalysisSummary::factory()->create([
            'generated_at' => now()->subDay(),
            'period_start' => now()->subDays(3),
            'period_end'   => now(),
        ]);

        // Act
        $response = $this->getJson('/api/v1/analysis?data_inicio=' . now()->subDays(5)->toIso8601String());

        // Assert
        $response->assertOk()
            ->assertJsonPath('meta.total', 1);
    }

    /**
     * Testa validação de nível de risco inválido.
     *
     * Arrange: Sem preparação específica
     * Act: Faz requisição com filtro risco=INVALIDO
     * Assert: Verifica erro de validação 422
     */
    public function test_deve_validar_risco_invalido(): void
    {
        // Act
        $response = $this->getJson('/api/v1/analysis?risco=INVALIDO');

        // Assert
        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['risco']);
    }

    /**
     * Testa acionamento com prioridade.
     *
     * Arrange: Limpa cache de rate limiting
     * Act: Faz requisição POST com parâmetro prioridade=true
     * Assert: Verifica chamada ao serviço com parâmetro correto
     */
    public function test_deve_acionar_com_prioridade(): void
    {
        // Arrange
        Cache::forget('ais:analysis:trigger:last');

        $mockService = Mockery::mock(AnalysisTriggerServiceInterface::class);
        $mockService->shouldReceive('forceTrigger')
            ->with(true)
            ->andReturn('analysis-uuid-456');
        $this->app->instance(AnalysisTriggerServiceInterface::class, $mockService);

        // Act
        $response = $this->postJson('/api/v1/analysis/trigger', ['prioridade' => true]);

        // Assert
        $response->assertAccepted()
            ->assertJsonPath('analysis_id', 'analysis-uuid-456');
    }
}
