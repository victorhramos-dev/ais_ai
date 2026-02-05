<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Events\AIS\AnalysisCompleted;
use App\Events\AIS\MessageBatchInserted;
use App\Jobs\AIS\RunAnalysis;
use App\Models\AISMessage;
use App\Models\AnalysisSummary;
use App\Models\Antenna;
use App\Models\Vessel;
use App\Services\AIS\AnalysisServiceInterface;
use App\Services\AIS\AnalysisTriggerServiceInterface;
use App\Services\AIS\DeduplicationServiceInterface;
use App\Services\AIS\MessageBufferServiceInterface;
use App\Services\AIS\ParserServiceInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Testes de integração do pipeline completo AIS.
 *
 * Testa o fluxo: Antenna → Receiver → Dedup → Parser → Buffer → DB → Analysis → WebSocket
 */
class AISPipelineTest extends TestCase
{
    use RefreshDatabase;

    protected string $connection = 'ais';

    private DeduplicationServiceInterface $dedup;

    private ParserServiceInterface $parser;

    private MessageBufferServiceInterface $buffer;

    private AnalysisTriggerServiceInterface $trigger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dedup = $this->app->make(DeduplicationServiceInterface::class);
        $this->parser = $this->app->make(ParserServiceInterface::class);
        $this->buffer = $this->app->make(MessageBufferServiceInterface::class);
        $this->trigger = $this->app->make(AnalysisTriggerServiceInterface::class);
    }

    /** @test */
    public function mensagem_ais_passa_pelo_pipeline_completo(): void
    {
        // Arrange
        Event::fake([MessageBatchInserted::class]);

        $antenna = Antenna::factory()->create([
            'name'      => 'Test Antenna',
            'status'    => 'connected',
            'is_active' => true,
        ]);

        $rawMessage = '!AIVDM,1,1,,A,13HOI:0P00PlD`0P000000000000,0*0A';
        $timestamp = now();

        // Act - Step 1: Deduplicação
        $isDuplicate = $this->dedup->isDuplicate($rawMessage);

        // Assert - Primeira vez não é duplicada
        $this->assertFalse($isDuplicate, 'Mensagem nova não deve ser duplicada');

        // Act - Step 2: Parser
        $parsed = $this->parser->parse($rawMessage);

        // Assert - Parser retorna dados válidos
        $this->assertNotNull($parsed, 'Parser deve retornar dados');
        $this->assertArrayHasKey('mmsi', $parsed);
        $this->assertArrayHasKey('message_type', $parsed);

        // Act - Step 3: Buffer
        $this->buffer->add([
            'raw_message'  => $rawMessage,
            'message_hash' => hash('sha256', $rawMessage),
            'mmsi'         => $parsed['mmsi'],
            'message_type' => $parsed['message_type'],
            'received_at'  => $timestamp,
            'antenna_id'   => $antenna->id,
            'payload'      => $parsed,
        ]);

        // Force flush
        $this->buffer->flush();

        // Assert - Mensagem persitida no banco
        $this->assertDatabaseHas('ais_messages', [
            'mmsi' => $parsed['mmsi'],
        ], 'ais');

        // Assert - Evento disparado
        Event::assertDispatched(MessageBatchInserted::class);
    }

    /** @test */
    public function deduplicacao_rejeita_mensagens_duplicadas(): void
    {
        // Arrange
        $rawMessage = '!AIVDM,1,1,,B,13HOI:0P00PlD`0P000000000001,0*0B';

        // Act - Primeira vez
        $isDuplicate1 = $this->dedup->isDuplicate($rawMessage);

        // Assert - Não é duplicada
        $this->assertFalse($isDuplicate1);

        // Act - Segunda vez (mesma mensagem)
        $isDuplicate2 = $this->dedup->isDuplicate($rawMessage);

        // Assert - É duplicada
        $this->assertTrue($isDuplicate2, 'Mensagem repetida deve ser detectada como duplicada');
    }

    /** @test */
    public function parser_extrai_campos_corretos(): void
    {
        // Arrange - Mensagem tipo 1 (Position Report)
        $rawMessage = '!AIVDM,1,1,,A,13u>RP0P00Pln8dP5C0T4?v60<02,0*2B';

        // Act
        $parsed = $this->parser->parse($rawMessage);

        // Assert
        $this->assertNotNull($parsed);
        $this->assertEquals(1, $parsed['message_type']);
        $this->assertArrayHasKey('mmsi', $parsed);
        $this->assertArrayHasKey('latitude', $parsed);
        $this->assertArrayHasKey('longitude', $parsed);
        $this->assertArrayHasKey('speed', $parsed);
        $this->assertArrayHasKey('course', $parsed);
    }

    /** @test */
    public function buffer_acumula_e_flush_em_batch(): void
    {
        // Arrange
        Event::fake([MessageBatchInserted::class]);

        $antenna = Antenna::factory()->create();
        $mensagens = [];

        for ($i = 0; $i < 10; $i++) {
            $mensagens[] = [
                'raw_message'  => "!AIVDM,1,1,,A,test{$i},0*00",
                'message_hash' => hash('sha256', "test{$i}"),
                'mmsi'         => str_pad((string) ($i + 100000000), 9, '0', STR_PAD_LEFT),
                'message_type' => 1,
                'received_at'  => now(),
                'antenna_id'   => $antenna->id,
                'payload'      => [],
            ];
        }

        // Act
        foreach ($mensagens as $msg) {
            $this->buffer->add($msg);
        }
        $this->buffer->flush();

        // Assert
        $this->assertEquals(10, AISMessage::count());
        Event::assertDispatched(MessageBatchInserted::class);
    }

    /** @test */
    public function analysis_job_e_disparado_apos_batch(): void
    {
        // Arrange
        Queue::fake([RunAnalysis::class]);

        $antenna = Antenna::factory()->create();

        // Simula que threshold foi atingido
        for ($i = 0; $i < 100; $i++) {
            AISMessage::factory()->create(['antenna_id' => $antenna->id]);
        }

        // Act
        $this->trigger->onBatchInserted(100);

        // Assert
        Queue::assertPushed(RunAnalysis::class);
    }

    /** @test */
    public function analysis_service_gera_resultado_completo(): void
    {
        // Arrange
        Event::fake([AnalysisCompleted::class]);

        $antenna = Antenna::factory()->create();

        // Cria mensagens para análise
        for ($i = 0; $i < 50; $i++) {
            AISMessage::factory()->create([
                'antenna_id'  => $antenna->id,
                'received_at' => now()->subMinutes(rand(1, 10)),
            ]);
        }

        $analysisService = $this->app->make(AnalysisServiceInterface::class);

        // Act
        $result = $analysisService->executar('test');

        // Assert
        $this->assertNotNull($result);
        $this->assertInstanceOf(AnalysisSummary::class, $result);
        $this->assertNotEmpty($result->executive_summary);
        $this->assertNotNull($result->risk_level);

        Event::assertDispatched(AnalysisCompleted::class);
    }

    /** @test */
    public function vessel_cache_e_atualizado_com_dados_estaticos(): void
    {
        // Arrange
        $mmsi = '123456789';
        $antenna = Antenna::factory()->create();

        // Mensagem tipo 5 (Static and Voyage Data)
        $staticData = [
            'raw_message'  => '!AIVDM,2,1,3,B,55?MbV02>....',
            'message_hash' => hash('sha256', 'static_test'),
            'mmsi'         => $mmsi,
            'message_type' => 5,
            'received_at'  => now(),
            'antenna_id'   => $antenna->id,
            'payload'      => [
                'mmsi'        => $mmsi,
                'name'        => 'TEST VESSEL',
                'imo'         => '1234567',
                'callsign'    => 'TESTCS',
                'vessel_type' => 70,
                'destination' => 'SANTOS',
            ],
        ];

        // Act
        $this->buffer->add($staticData);
        $this->buffer->flush();

        // Assert
        $vessel = Vessel::where('mmsi', $mmsi)->first();
        $this->assertNotNull($vessel);
        $this->assertEquals('TEST VESSEL', $vessel->name);
        $this->assertEquals('1234567', $vessel->imo);
        $this->assertEquals('SANTOS', $vessel->destination);
    }

    /** @test */
    public function pipeline_processa_multiplas_antenas_simultaneamente(): void
    {
        // Arrange
        $antenna1 = Antenna::factory()->create(['name' => 'Antenna 1']);
        $antenna2 = Antenna::factory()->create(['name' => 'Antenna 2']);

        $mensagens = [];

        // Mensagens da antenna 1
        for ($i = 0; $i < 25; $i++) {
            $mensagens[] = [
                'raw_message'  => "!AIVDM,1,1,,A,ant1_{$i},0*00",
                'message_hash' => hash('sha256', "ant1_{$i}"),
                'mmsi'         => '11111' . str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'message_type' => 1,
                'received_at'  => now(),
                'antenna_id'   => $antenna1->id,
                'payload'      => [],
            ];
        }

        // Mensagens da antenna 2
        for ($i = 0; $i < 25; $i++) {
            $mensagens[] = [
                'raw_message'  => "!AIVDM,1,1,,B,ant2_{$i},0*00",
                'message_hash' => hash('sha256', "ant2_{$i}"),
                'mmsi'         => '22222' . str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'message_type' => 1,
                'received_at'  => now(),
                'antenna_id'   => $antenna2->id,
                'payload'      => [],
            ];
        }

        // Act
        foreach ($mensagens as $msg) {
            $this->buffer->add($msg);
        }
        $this->buffer->flush();

        // Assert
        $this->assertEquals(50, AISMessage::count());
        $this->assertEquals(25, AISMessage::where('antenna_id', $antenna1->id)->count());
        $this->assertEquals(25, AISMessage::where('antenna_id', $antenna2->id)->count());
    }

    /** @test */
    public function zero_duplicatas_no_banco_apos_processamento_em_massa(): void
    {
        // Arrange
        $antenna = Antenna::factory()->create();
        $mensagens = [];

        // Cria 100 mensagens únicas + 50 duplicadas
        for ($i = 0; $i < 100; $i++) {
            $rawMessage = "!AIVDM,1,1,,A,unique_{$i},0*00";
            $mensagens[] = [
                'raw_message'  => $rawMessage,
                'message_hash' => hash('sha256', $rawMessage),
                'mmsi'         => '33333' . str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'message_type' => 1,
                'received_at'  => now(),
                'antenna_id'   => $antenna->id,
                'payload'      => [],
            ];
        }

        // Adiciona duplicatas (primeiras 50 mensagens novamente)
        for ($i = 0; $i < 50; $i++) {
            $rawMessage = "!AIVDM,1,1,,A,unique_{$i},0*00";
            $mensagens[] = [
                'raw_message'  => $rawMessage,
                'message_hash' => hash('sha256', $rawMessage),
                'mmsi'         => '33333' . str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'message_type' => 1,
                'received_at'  => now(),
                'antenna_id'   => $antenna->id,
                'payload'      => [],
            ];
        }

        // Act - Processa através do dedup
        $accepted = 0;
        foreach ($mensagens as $msg) {
            if (! $this->dedup->isDuplicate($msg['raw_message'])) {
                $this->buffer->add($msg);
                $accepted++;
            }
        }
        $this->buffer->flush();

        // Assert
        $this->assertEquals(100, $accepted, 'Apenas 100 mensagens únicas devem ser aceitas');
        $this->assertEquals(100, AISMessage::count(), 'Banco deve ter exatamente 100 mensagens');
    }
}
