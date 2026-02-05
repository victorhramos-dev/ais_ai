<?php

declare(strict_types=1);

namespace Tests\Unit\Services\AIS;

use App\Models\AnalysisSummary;
use App\Services\AI\MinimaxServiceInterface;
use App\Services\AI\PromptBuilder;
use App\Services\AIS\AnalysisService;
use App\Services\AIS\AnalysisServiceInterface;
use Illuminate\Support\Facades\Event;
use Mockery;
use Mockery\MockInterface;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Testes unitários para AnalysisService.
 *
 * Foca em testar a lógica de negócio (mapeamentos, transformações).
 * Testes de integração com banco de dados estão em Tests\Feature.
 */
class AnalysisServiceTest extends TestCase
{
    private AnalysisService $service;

    private MockInterface $mockMinimax;

    private PromptBuilder $promptBuilder;

    protected function setUp(): void
    {
        parent::setUp();

        // Fake events para evitar broadcasting durante testes
        Event::fake();

        $this->mockMinimax = Mockery::mock(MinimaxServiceInterface::class);
        $this->promptBuilder = new PromptBuilder;

        $this->service = new AnalysisService(
            $this->mockMinimax,
            $this->promptBuilder,
        );
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    /** @test */
    public function it_implements_analysis_service_interface(): void
    {
        $this->assertInstanceOf(AnalysisServiceInterface::class, $this->service);
    }

    /** @test */
    public function it_maps_risk_level_baixo_to_low(): void
    {
        $result = $this->invokeMapRiskLevel('BAIXO');
        $this->assertEquals(AnalysisSummary::RISK_LOW, $result);
    }

    /** @test */
    public function it_maps_risk_level_medio_to_medium(): void
    {
        $result = $this->invokeMapRiskLevel('MEDIO');
        $this->assertEquals(AnalysisSummary::RISK_MEDIUM, $result);
    }

    /** @test */
    public function it_maps_risk_level_alto_to_high(): void
    {
        $result = $this->invokeMapRiskLevel('ALTO');
        $this->assertEquals(AnalysisSummary::RISK_HIGH, $result);
    }

    /** @test */
    public function it_maps_risk_level_critico_to_critical(): void
    {
        $result = $this->invokeMapRiskLevel('CRITICO');
        $this->assertEquals(AnalysisSummary::RISK_CRITICAL, $result);
    }

    /** @test */
    public function it_maps_english_risk_levels_correctly(): void
    {
        // Verifica que níveis em inglês também são mapeados
        $this->assertEquals(AnalysisSummary::RISK_LOW, $this->invokeMapRiskLevel('LOW'));
        $this->assertEquals(AnalysisSummary::RISK_MEDIUM, $this->invokeMapRiskLevel('MEDIUM'));
        $this->assertEquals(AnalysisSummary::RISK_HIGH, $this->invokeMapRiskLevel('HIGH'));
        $this->assertEquals(AnalysisSummary::RISK_CRITICAL, $this->invokeMapRiskLevel('CRITICAL'));
    }

    /** @test */
    public function it_normalizes_case_before_mapping(): void
    {
        // Testa normalização de case
        $this->assertEquals(AnalysisSummary::RISK_LOW, $this->invokeMapRiskLevel('baixo'));
        $this->assertEquals(AnalysisSummary::RISK_MEDIUM, $this->invokeMapRiskLevel('Medio'));
        $this->assertEquals(AnalysisSummary::RISK_HIGH, $this->invokeMapRiskLevel('  alto  '));
    }

    /** @test */
    public function it_returns_low_for_unknown_risk_level(): void
    {
        // Valores desconhecidos retornam LOW como padrão
        $this->assertEquals(AnalysisSummary::RISK_LOW, $this->invokeMapRiskLevel('DESCONHECIDO'));
        $this->assertEquals(AnalysisSummary::RISK_LOW, $this->invokeMapRiskLevel(''));
        $this->assertEquals(AnalysisSummary::RISK_LOW, $this->invokeMapRiskLevel('XYZ'));
    }

    /** @test */
    public function it_has_correct_default_batch_size(): void
    {
        // Verifica que a constante de batch size está correta
        $reflection = new ReflectionClass(AnalysisService::class);
        $constant = $reflection->getConstant('DEFAULT_BATCH_SIZE');

        $this->assertEquals(100, $constant);
    }

    /** @test */
    public function it_has_correct_default_time_window(): void
    {
        // Verifica que a constante de time window está correta
        $reflection = new ReflectionClass(AnalysisService::class);
        $constant = $reflection->getConstant('DEFAULT_TIME_WINDOW_MINUTES');

        $this->assertEquals(30, $constant);
    }

    /** @test */
    public function get_last_analysis_stats_returns_empty_initially(): void
    {
        // Antes de qualquer análise, stats deve estar vazio
        $stats = $this->service->getLastAnalysisStats();

        $this->assertIsArray($stats);
        $this->assertEmpty($stats);
    }

    /** @test */
    public function analysis_summary_model_has_correct_constants(): void
    {
        // Verifica as constantes do modelo
        $this->assertEquals('LOW', AnalysisSummary::RISK_LOW);
        $this->assertEquals('MEDIUM', AnalysisSummary::RISK_MEDIUM);
        $this->assertEquals('HIGH', AnalysisSummary::RISK_HIGH);
        $this->assertEquals('CRITICAL', AnalysisSummary::RISK_CRITICAL);

        $this->assertEquals('interval', AnalysisSummary::TRIGGER_INTERVAL);
        $this->assertEquals('batch', AnalysisSummary::TRIGGER_BATCH);
    }

    /**
     * Invoca o método privado mapRiskLevel via reflection.
     */
    private function invokeMapRiskLevel(string $riskLevel): string
    {
        $method = new ReflectionMethod(AnalysisService::class, 'mapRiskLevel');
        $method->setAccessible(true);

        return $method->invoke($this->service, $riskLevel);
    }
}
