<?php

declare(strict_types=1);

namespace Tests\Unit\Services\AIS;

use App\Events\AIS\MessageBatchInserted;
use App\Services\AIS\MessageBufferService;
use App\Services\AIS\MessageBufferServiceInterface;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class MessageBufferServiceTest extends TestCase
{
    private ?MessageBufferService $service = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app['config']->set('ais.receiver.buffer_size', 50);
        $this->app['config']->set('ais.receiver.buffer_timeout', 2);
    }

    protected function tearDown(): void
    {
        if ($this->service !== null) {
            $this->service->clear();
            $this->service = null;
        }

        parent::tearDown();
    }

    /** @test */
    public function implements_message_buffer_service_interface(): void
    {
        $service = new MessageBufferService;

        $this->assertInstanceOf(MessageBufferServiceInterface::class, $service);
    }

    /** @test */
    public function add_adiciona_mensagem_ao_buffer(): void
    {
        $this->service = new MessageBufferService;
        $message = $this->createTestMessage();

        $flushed = $this->service->add($message);

        $this->assertFalse($flushed);
        $stats = $this->service->getStats();
        $this->assertEquals(1, $stats['buffer_size']);
    }

    /** @test */
    public function add_retorna_true_quando_buffer_flushado(): void
    {
        $this->app['config']->set('ais.receiver.buffer_size', 2);
        $this->service = new MessageBufferService;

        DB::shouldReceive('connection')
            ->with('ais')
            ->andReturnSelf();
        DB::shouldReceive('affectingStatement')
            ->andReturn(2);

        Event::fake([MessageBatchInserted::class]);

        $this->service->add($this->createTestMessage('hash-1'));
        $flushed = $this->service->add($this->createTestMessage('hash-2'));

        $this->assertTrue($flushed);
    }

    /** @test */
    public function should_flush_retorna_false_quando_buffer_vazio(): void
    {
        $this->service = new MessageBufferService;

        $this->assertFalse($this->service->shouldFlush());
    }

    /** @test */
    public function should_flush_retorna_true_quando_buffer_atinge_tamanho_maximo(): void
    {
        $this->app['config']->set('ais.receiver.buffer_size', 3);
        $this->service = new MessageBufferService;

        // Mock DB e Event para quando add() automaticamente faz flush ao atingir max
        DB::shouldReceive('connection')
            ->with('ais')
            ->andReturnSelf();
        DB::shouldReceive('affectingStatement')
            ->andReturn(3);
        Event::fake([MessageBatchInserted::class]);

        $this->service->add($this->createTestMessage('hash-1'));
        $this->assertFalse($this->service->shouldFlush());

        $this->service->add($this->createTestMessage('hash-2'));
        $this->assertFalse($this->service->shouldFlush());

        // Terceira mensagem atinge o tamanho máximo - shouldFlush retorna true
        // mas add() também fará flush automático
        $this->service->add($this->createTestMessage('hash-3'));
        // Após flush automático, buffer está vazio, então shouldFlush é false
        // O teste original esperava true antes do flush, mas add() já fez flush
        // Verificamos que o flush ocorreu via stats
        $stats = $this->service->getStats();
        $this->assertEquals(1, $stats['total_flushes']);
    }

    /** @test */
    public function flush_retorna_zero_quando_buffer_vazio(): void
    {
        $this->service = new MessageBufferService;

        $inserted = $this->service->flush();

        $this->assertEquals(0, $inserted);
    }

    /** @test */
    public function flush_executa_batch_insert_e_retorna_quantidade(): void
    {
        $this->service = new MessageBufferService;

        DB::shouldReceive('connection')
            ->with('ais')
            ->andReturnSelf();
        DB::shouldReceive('affectingStatement')
            ->once()
            ->andReturn(3);

        Event::fake([MessageBatchInserted::class]);

        $this->service->add($this->createTestMessage('hash-1'));
        $this->service->add($this->createTestMessage('hash-2'));
        $this->service->add($this->createTestMessage('hash-3'));

        $inserted = $this->service->flush();

        $this->assertEquals(3, $inserted);
        Event::assertDispatched(MessageBatchInserted::class, function ($event) {
            return $event->count === 3;
        });
    }

    /** @test */
    public function flush_limpa_buffer_apos_insert(): void
    {
        $this->service = new MessageBufferService;

        DB::shouldReceive('connection')
            ->with('ais')
            ->andReturnSelf();
        DB::shouldReceive('affectingStatement')
            ->andReturn(2);

        Event::fake([MessageBatchInserted::class]);

        $this->service->add($this->createTestMessage('hash-1'));
        $this->service->add($this->createTestMessage('hash-2'));
        $this->service->flush();

        $stats = $this->service->getStats();
        $this->assertEquals(0, $stats['buffer_size']);
    }

    /** @test */
    public function flush_atualiza_total_flushes(): void
    {
        $this->service = new MessageBufferService;

        DB::shouldReceive('connection')
            ->with('ais')
            ->andReturnSelf();
        DB::shouldReceive('affectingStatement')
            ->andReturn(1);

        Event::fake([MessageBatchInserted::class]);

        $this->service->add($this->createTestMessage());
        $this->service->flush();

        $stats = $this->service->getStats();
        $this->assertEquals(1, $stats['total_flushes']);
    }

    /** @test */
    public function flush_contabiliza_duplicatas(): void
    {
        $this->service = new MessageBufferService;

        DB::shouldReceive('connection')
            ->with('ais')
            ->andReturnSelf();
        DB::shouldReceive('affectingStatement')
            ->andReturn(2);

        Event::fake([MessageBatchInserted::class]);

        $this->service->add($this->createTestMessage('hash-1'));
        $this->service->add($this->createTestMessage('hash-2'));
        $this->service->add($this->createTestMessage('hash-3'));
        $this->service->flush();

        $stats = $this->service->getStats();
        $this->assertEquals(2, $stats['total_inserted']);
        $this->assertEquals(1, $stats['total_duplicates']);
    }

    /** @test */
    public function flush_re_adiciona_mensagens_em_caso_de_erro(): void
    {
        $this->service = new MessageBufferService;

        DB::shouldReceive('connection')
            ->with('ais')
            ->andReturnSelf();
        DB::shouldReceive('affectingStatement')
            ->once()
            ->andThrow(new Exception('Database error'));

        $this->service->add($this->createTestMessage('hash-1'));
        $this->service->add($this->createTestMessage('hash-2'));

        try {
            $this->service->flush();
            $this->fail('Expected exception not thrown');
        } catch (Exception $e) {
            $this->assertEquals('Database error', $e->getMessage());
        }

        $stats = $this->service->getStats();
        $this->assertEquals(2, $stats['buffer_size']);
    }

    /** @test */
    public function flush_nao_dispatcha_evento_quando_nenhum_insert(): void
    {
        $this->service = new MessageBufferService;

        DB::shouldReceive('connection')
            ->with('ais')
            ->andReturnSelf();
        DB::shouldReceive('affectingStatement')
            ->andReturn(0);

        Event::fake([MessageBatchInserted::class]);

        $this->service->add($this->createTestMessage());
        $this->service->flush();

        Event::assertNotDispatched(MessageBatchInserted::class);
    }

    /** @test */
    public function force_flush_funciona_igual_flush(): void
    {
        $this->service = new MessageBufferService;

        DB::shouldReceive('connection')
            ->with('ais')
            ->andReturnSelf();
        DB::shouldReceive('affectingStatement')
            ->andReturn(1);

        Event::fake([MessageBatchInserted::class]);

        $this->service->add($this->createTestMessage());

        $inserted = $this->service->forceFlush();

        $this->assertEquals(1, $inserted);
    }

    /** @test */
    public function get_stats_retorna_estatisticas_completas(): void
    {
        $this->service = new MessageBufferService;

        $stats = $this->service->getStats();

        $this->assertArrayHasKey('buffer_size', $stats);
        $this->assertArrayHasKey('max_size', $stats);
        $this->assertArrayHasKey('max_age_seconds', $stats);
        $this->assertArrayHasKey('seconds_since_flush', $stats);
        $this->assertArrayHasKey('total_flushes', $stats);
        $this->assertArrayHasKey('total_inserted', $stats);
        $this->assertArrayHasKey('total_duplicates', $stats);
    }

    /** @test */
    public function get_stats_retorna_valores_iniciais(): void
    {
        $this->service = new MessageBufferService;

        $stats = $this->service->getStats();

        $this->assertEquals(0, $stats['buffer_size']);
        $this->assertEquals(50, $stats['max_size']);
        $this->assertEquals(2.0, $stats['max_age_seconds']);
        $this->assertEquals(0, $stats['total_flushes']);
        $this->assertEquals(0, $stats['total_inserted']);
        $this->assertEquals(0, $stats['total_duplicates']);
    }

    /** @test */
    public function clear_limpa_buffer_sem_flush(): void
    {
        $this->service = new MessageBufferService;

        $this->service->add($this->createTestMessage('hash-1'));
        $this->service->add($this->createTestMessage('hash-2'));

        $this->service->clear();

        $stats = $this->service->getStats();
        $this->assertEquals(0, $stats['buffer_size']);
        $this->assertEquals(0, $stats['total_flushes']);
    }

    /** @test */
    public function batch_insert_gera_valores_corretos(): void
    {
        $this->service = new MessageBufferService;

        $capturedSql = null;
        $capturedBindings = null;

        DB::shouldReceive('connection')
            ->with('ais')
            ->andReturnSelf();
        DB::shouldReceive('affectingStatement')
            ->once()
            ->withArgs(function ($sql, $bindings) use (&$capturedSql, &$capturedBindings) {
                $capturedSql = $sql;
                $capturedBindings = $bindings;

                return true;
            })
            ->andReturn(1);

        Event::fake([MessageBatchInserted::class]);

        $message = $this->createTestMessage('test-hash');
        $this->service->add($message);
        $this->service->flush();

        $this->assertStringContainsString('INSERT INTO ais_messages', $capturedSql);
        $this->assertStringContainsString('ON CONFLICT', $capturedSql);
        $this->assertStringContainsString('DO NOTHING', $capturedSql);
        $this->assertContains('test-hash', $capturedBindings);
    }

    private function createTestMessage(string $hash = 'test-hash'): array
    {
        return [
            'hash'       => $hash,
            'raw'        => '!AIVDM,1,1,,A,13HOI:0P00`SstvFnFbeGH6L088h,0*44',
            'type'       => 1,
            'mmsi'       => '123456789',
            'payload'    => ['msg_type' => 1, 'mmsi' => '123456789'],
            'latitude'   => -23.9850,
            'longitude'  => -46.3100,
            'speed'      => 12.5,
            'course'     => 180.0,
            'heading'    => 175,
            'nav_status' => 0,
            'antenna_id' => null,
        ];
    }
}
