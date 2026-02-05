<?php

declare(strict_types=1);

namespace Tests\Unit\Services\AI;

use App\Services\AI\MinimaxService;
use App\Services\AI\MinimaxServiceInterface;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class MinimaxServiceTest extends TestCase
{
    private MinimaxService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('ais.minimax.api_key', 'test-api-key');
        Config::set('ais.minimax.group_id', 'test-group-id');
        Config::set('ais.minimax.model', 'abab6.5-chat');
        Config::set('ais.minimax.base_url', 'https://api.minimax.chat/v1');
        Config::set('ais.minimax.timeout', 30);
        Config::set('ais.minimax.max_retries', 3);
        Config::set('ais.minimax.base_delay', 2);

        $this->service = new MinimaxService;
    }

    /** @test */
    public function it_implements_minimax_service_interface(): void
    {
        $this->assertInstanceOf(MinimaxServiceInterface::class, $this->service);
    }

    /** @test */
    public function it_returns_configured_model(): void
    {
        $model = $this->service->getModel();

        $this->assertEquals('abab6.5-chat', $model);
    }

    /** @test */
    public function it_parses_json_response_correctly(): void
    {
        $jsonResponse = json_encode([
            'choices' => [
                [
                    'message' => [
                        'content' => json_encode([
                            'resumo_executivo' => 'Test summary',
                            'nivel_risco'      => 'BAIXO',
                            'eventos'          => [],
                        ]),
                    ],
                ],
            ],
        ]);

        Http::fake([
            '*' => Http::response($jsonResponse, 200),
        ]);

        $result = $this->service->analisar('Test prompt');

        $this->assertArrayHasKey('dados', $result);
        $this->assertArrayHasKey('resposta_bruta', $result);
        $this->assertArrayHasKey('tempo_ms', $result);
        $this->assertArrayHasKey('modelo_usado', $result);
        $this->assertEquals('Test summary', $result['dados']['resumo_executivo']);
        $this->assertEquals('BAIXO', $result['dados']['nivel_risco']);
    }

    /** @test */
    public function it_handles_markdown_wrapped_json(): void
    {
        // O conteúdo com markdown que virá dentro da resposta da API
        $markdownContent = <<<'MARKDOWN'
```json
{
    "resumo_executivo": "Summary with markdown",
    "nivel_risco": "MEDIO",
    "eventos": []
}
```
MARKDOWN;

        // A resposta da API deve ter estrutura choices[0].message.content
        $jsonResponse = json_encode([
            'choices' => [
                [
                    'message' => [
                        'content' => $markdownContent,
                    ],
                ],
            ],
        ]);

        Http::fake([
            '*' => Http::response($jsonResponse, 200),
        ]);

        $result = $this->service->analisar('Test prompt');

        $this->assertEquals('Summary with markdown', $result['dados']['resumo_executivo']);
        $this->assertEquals('MEDIO', $result['dados']['nivel_risco']);
    }

    /**
     * Data provider para níveis de risco válidos em português.
     */
    public static function validRiskLevelsProvider(): array
    {
        return [
            'BAIXO'   => ['BAIXO'],
            'MEDIO'   => ['MEDIO'],
            'ALTO'    => ['ALTO'],
            'CRITICO' => ['CRITICO'],
        ];
    }

    /**
     * @test
     *
     * @dataProvider validRiskLevelsProvider
     */
    public function it_accepts_all_valid_risk_levels(string $level): void
    {
        $jsonResponse = json_encode([
            'choices' => [
                [
                    'message' => [
                        'content' => json_encode([
                            'resumo_executivo' => "Summary for {$level}",
                            'nivel_risco'      => $level,
                            'eventos'          => [],
                        ]),
                    ],
                ],
            ],
        ]);

        Http::fake([
            '*' => Http::response($jsonResponse, 200),
        ]);

        $result = $this->service->analisar('Test prompt');

        $this->assertEquals($level, $result['dados']['nivel_risco'], "Risk level {$level} should be accepted");
    }

    /**
     * Data provider para níveis de risco em inglês e seus equivalentes em português.
     */
    public static function englishRiskLevelsProvider(): array
    {
        return [
            'LOW'      => ['LOW', 'BAIXO'],
            'MEDIUM'   => ['MEDIUM', 'MEDIO'],
            'HIGH'     => ['HIGH', 'ALTO'],
            'CRITICAL' => ['CRITICAL', 'CRITICO'],
        ];
    }

    /**
     * @test
     *
     * @dataProvider englishRiskLevelsProvider
     */
    public function it_accepts_english_risk_levels(string $english, string $expected): void
    {
        $jsonResponse = json_encode([
            'choices' => [
                [
                    'message' => [
                        'content' => json_encode([
                            'resumo_executivo' => "Summary for {$english}",
                            'nivel_risco'      => $english,
                            'eventos'          => [],
                        ]),
                    ],
                ],
            ],
        ]);

        Http::fake([
            '*' => Http::response($jsonResponse, 200),
        ]);

        $result = $this->service->analisar('Test prompt');

        $this->assertEquals($expected, $result['dados']['nivel_risco'], "English level {$english} should map to {$expected}");
    }

    /** @test */
    public function it_throws_exception_for_invalid_risk_level(): void
    {
        $jsonResponse = json_encode([
            'choices' => [
                [
                    'message' => [
                        'content' => json_encode([
                            'resumo_executivo' => 'Summary',
                            'nivel_risco'      => 'INVALID_LEVEL',
                            'eventos'          => [],
                        ]),
                    ],
                ],
            ],
        ]);

        Http::fake([
            '*' => Http::response($jsonResponse, 200),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Nivel de risco invalido');

        $this->service->analisar('Test prompt');
    }

    /** @test */
    public function it_throws_exception_when_resumo_executivo_missing(): void
    {
        $jsonResponse = json_encode([
            'choices' => [
                [
                    'message' => [
                        'content' => json_encode([
                            'nivel_risco' => 'BAIXO',
                            'eventos'     => [],
                        ]),
                    ],
                ],
            ],
        ]);

        Http::fake([
            '*' => Http::response($jsonResponse, 200),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('resumo_executivo');

        $this->service->analisar('Test prompt');
    }

    /** @test */
    public function it_throws_exception_when_nivel_risco_missing(): void
    {
        $jsonResponse = json_encode([
            'choices' => [
                [
                    'message' => [
                        'content' => json_encode([
                            'resumo_executivo' => 'Summary',
                            'eventos'          => [],
                        ]),
                    ],
                ],
            ],
        ]);

        Http::fake([
            '*' => Http::response($jsonResponse, 200),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('nivel_risco');

        $this->service->analisar('Test prompt');
    }

    /** @test */
    public function it_throws_exception_on_api_failure(): void
    {
        Http::fake([
            '*' => Http::response('Error', 500),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('erro HTTP 500');

        $this->service->analisar('Test prompt');
    }

    /** @test */
    public function it_returns_processing_time(): void
    {
        $jsonResponse = json_encode([
            'choices' => [
                [
                    'message' => [
                        'content' => json_encode([
                            'resumo_executivo' => 'Summary',
                            'nivel_risco'      => 'BAIXO',
                            'eventos'          => [],
                        ]),
                    ],
                ],
            ],
        ]);

        Http::fake([
            '*' => Http::response($jsonResponse, 200),
        ]);

        $result = $this->service->analisar('Test prompt');

        $this->assertArrayHasKey('tempo_ms', $result);
        $this->assertIsInt($result['tempo_ms']);
        // Com mocks rápidos, o tempo pode ser 0ms - aceitamos >= 0
        $this->assertGreaterThanOrEqual(0, $result['tempo_ms']);
    }

    /** @test */
    public function it_returns_model_used(): void
    {
        $jsonResponse = json_encode([
            'choices' => [
                [
                    'message' => [
                        'content' => json_encode([
                            'resumo_executivo' => 'Summary',
                            'nivel_risco'      => 'BAIXO',
                            'eventos'          => [],
                        ]),
                    ],
                ],
            ],
        ]);

        Http::fake([
            '*' => Http::response($jsonResponse, 200),
        ]);

        $result = $this->service->analisar('Test prompt');

        $this->assertEquals('abab6.5-chat', $result['modelo_usado']);
    }

    /** @test */
    public function it_returns_raw_response(): void
    {
        $expectedContent = json_encode([
            'resumo_executivo' => 'Summary',
            'nivel_risco'      => 'BAIXO',
            'eventos'          => [],
        ]);

        $jsonResponse = json_encode([
            'choices' => [
                [
                    'message' => [
                        'content' => $expectedContent,
                    ],
                ],
            ],
        ]);

        Http::fake([
            '*' => Http::response($jsonResponse, 200),
        ]);

        $result = $this->service->analisar('Test prompt');

        $this->assertEquals($expectedContent, $result['resposta_bruta']);
    }
}
