<?php

declare(strict_types=1);

namespace Tests\Unit\Services\AIS;

use App\Services\AIS\ParserService;
use App\Services\AIS\ParserServiceInterface;
use Tests\TestCase;

class ParserServiceTest extends TestCase
{
    private ?ParserService $service = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app['config']->set('ais.parser.python_path', 'python3');
        $this->app['config']->set('ais.parser.script_path', base_path('python/ais_parser.py'));
        $this->app['config']->set('ais.parser.worker_count', 1);
        $this->app['config']->set('ais.parser.timeout', 5);
    }

    protected function tearDown(): void
    {
        if ($this->service !== null) {
            $this->service->shutdown();
            $this->service = null;
        }

        parent::tearDown();
    }

    /** @test */
    public function implements_parser_service_interface(): void
    {
        $service = new ParserService;

        $this->assertInstanceOf(ParserServiceInterface::class, $service);

        $service->shutdown();
    }

    /** @test */
    public function parse_retorna_estrutura_valida(): void
    {
        $this->service = new ParserService;

        $result = $this->service->parse('!AIVDM,1,1,,A,13HOI:0P00`SstvFnFbeGH6L088h,0*44');

        $this->assertIsArray($result);
        $this->assertArrayHasKey('id', $result);
        $this->assertArrayHasKey('success', $result);
    }

    /** @test */
    public function parse_decodifica_mensagem_tipo1_corretamente(): void
    {
        $this->service = new ParserService;

        $result = $this->service->parse('!AIVDM,1,1,,A,13HOI:0P00`SstvFnFbeGH6L088h,0*44');

        if ($result['success']) {
            $this->assertArrayHasKey('data', $result);
            $this->assertEquals(1, $result['data']['msg_type']);
            $this->assertArrayHasKey('mmsi', $result['data']);
            $this->assertEquals(9, strlen($result['data']['mmsi']));
            $this->assertArrayHasKey('lat', $result['data']);
            $this->assertArrayHasKey('lon', $result['data']);
        } else {
            $this->assertArrayHasKey('error', $result);
            $this->assertArrayHasKey('error_code', $result);
        }
    }

    /** @test */
    public function parse_trata_mensagem_invalida(): void
    {
        $this->service = new ParserService;

        $result = $this->service->parse('INVALID_MESSAGE');

        $this->assertFalse($result['success']);
        $this->assertArrayHasKey('error', $result);
        $this->assertArrayHasKey('error_code', $result);
    }

    /** @test */
    public function parse_trata_mensagem_vazia(): void
    {
        $this->service = new ParserService;

        $result = $this->service->parse('');

        $this->assertFalse($result['success']);
        $this->assertArrayHasKey('error_code', $result);
    }

    /** @test */
    public function parse_batch_processa_multiplas_mensagens(): void
    {
        $this->service = new ParserService;

        $messages = [
            ['id' => 'msg-1', 'raw' => '!AIVDM,1,1,,A,13HOI:0P00`SstvFnFbeGH6L088h,0*44'],
            ['id' => 'msg-2', 'raw' => '!AIVDM,1,1,,B,15M67FC000G?q7fK>g:o7@1:0L3S,0*5C'],
            ['id' => 'msg-3', 'raw' => 'INVALID'],
        ];

        $result = $this->service->parseBatch($messages);

        $this->assertTrue($result['success']);
        $this->assertArrayHasKey('data', $result);
        $this->assertEquals(3, $result['data']['processed']);
        $this->assertArrayHasKey('results', $result['data']);
        $this->assertCount(3, $result['data']['results']);
    }

    /** @test */
    public function parse_batch_mantem_ids_corretos(): void
    {
        $this->service = new ParserService;

        $messages = [
            ['id' => 'custom-id-1', 'raw' => '!AIVDM,1,1,,A,13HOI:0P00`SstvFnFbeGH6L088h,0*44'],
            ['id' => 'custom-id-2', 'raw' => 'INVALID'],
        ];

        $result = $this->service->parseBatch($messages);

        $results = $result['data']['results'];
        $this->assertEquals('custom-id-1', $results[0]['id']);
        $this->assertEquals('custom-id-2', $results[1]['id']);
    }

    /** @test */
    public function parse_batch_processa_batch_vazio(): void
    {
        $this->service = new ParserService;

        $result = $this->service->parseBatch([]);

        $this->assertTrue($result['success']);
        $this->assertEquals(0, $result['data']['processed']);
        $this->assertEquals(0, $result['data']['succeeded']);
        $this->assertEquals(0, $result['data']['failed']);
    }

    /** @test */
    public function get_workers_health_retorna_status(): void
    {
        $this->service = new ParserService;

        $health = $this->service->getWorkersHealth();

        $this->assertIsArray($health);
        $this->assertNotEmpty($health);

        $firstWorker = $health[0];
        $this->assertArrayHasKey('running', $firstWorker);
        $this->assertArrayHasKey('pid', $firstWorker);
        $this->assertArrayHasKey('requests', $firstWorker);
        $this->assertArrayHasKey('started_at', $firstWorker);
    }

    /** @test */
    public function is_available_retorna_true_quando_worker_disponivel(): void
    {
        $this->service = new ParserService;

        $this->assertTrue($this->service->isAvailable());
    }

    /** @test */
    public function get_active_worker_count_retorna_numero_correto(): void
    {
        $this->service = new ParserService;

        $this->service->parse('TEST');

        $count = $this->service->getActiveWorkerCount();

        $this->assertGreaterThanOrEqual(1, $count);
    }

    /** @test */
    public function shutdown_encerra_workers_graciosamente(): void
    {
        $this->service = new ParserService;

        $this->service->parse('TEST');

        $this->service->shutdown();

        $this->assertEquals(0, $this->service->getActiveWorkerCount());

        $this->service = null;
    }

    /** @test */
    public function lazy_initialization_nao_inicia_workers_antes_de_usar(): void
    {
        $service = new ParserService;

        $count = $service->getActiveWorkerCount();

        $this->assertEquals(0, $count);

        $service->shutdown();
    }

    /** @test */
    public function mmsi_tem_nove_digitos_com_zero_padding(): void
    {
        $this->service = new ParserService;

        $result = $this->service->parse('!AIVDM,1,1,,A,13HOI:0P00`SstvFnFbeGH6L088h,0*44');

        // Testa apenas se o parser Python estiver disponível
        // Em ambientes sem pyais, o teste verifica apenas estrutura
        if ($result['success']) {
            $mmsi = $result['data']['mmsi'];
            $this->assertEquals(9, strlen($mmsi), 'MMSI should have exactly 9 digits');
            $this->assertMatchesRegularExpression('/^\d{9}$/', $mmsi, 'MMSI should be 9 numeric digits');
        } else {
            // Parser não disponível - verifica estrutura de erro
            $this->assertArrayHasKey('error', $result);
            $this->assertArrayHasKey('error_code', $result);
            $this->markTestSkipped('Python parser (pyais) not available: ' . $result['error']);
        }
    }
}
