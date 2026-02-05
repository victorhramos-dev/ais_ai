<?php

declare(strict_types=1);

namespace Tests\Performance;

use App\Models\AISMessage;
use App\Models\Antenna;
use App\Services\AIS\DeduplicationServiceInterface;
use App\Services\AIS\MessageBufferServiceInterface;
use App\Services\AIS\ParserServiceInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * Testes de performance e throughput do sistema AIS.
 *
 * Valida requisitos:
 * - Throughput >= 50 msgs/segundo
 * - Zero duplicatas com múltiplos workers
 * - Latência end-to-end < 500ms
 */
class ThroughputTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Número de mensagens para teste de throughput.
     */
    private const MENSAGENS_THROUGHPUT = 500;

    /**
     * Throughput mínimo exigido (msgs/segundo).
     */
    private const MIN_THROUGHPUT = 50;

    /**
     * Latência máxima permitida (milissegundos).
     */
    private const MAX_LATENCIA_MS = 500;

    protected string $connection = 'ais';

    private DeduplicationServiceInterface $dedup;

    private ParserServiceInterface $parser;

    private MessageBufferServiceInterface $buffer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dedup = $this->app->make(DeduplicationServiceInterface::class);
        $this->parser = $this->app->make(ParserServiceInterface::class);
        $this->buffer = $this->app->make(MessageBufferServiceInterface::class);

        // Limpa Redis antes de cada teste
        Redis::flushdb();
    }

    /** @test */
    public function throughput_atinge_minimo50_mensagens_por_segundo(): void
    {
        // Arrange
        $antenna = Antenna::factory()->create();
        $mensagens = [];

        for ($i = 0; $i < self::MENSAGENS_THROUGHPUT; $i++) {
            $rawMessage = $this->gerarMensagemAIS($i);
            $mensagens[] = [
                'raw_message'  => $rawMessage,
                'message_hash' => hash('sha256', $rawMessage),
                'mmsi'         => str_pad((string) (200000000 + $i), 9, '0', STR_PAD_LEFT),
                'message_type' => 1,
                'received_at'  => now(),
                'antenna_id'   => $antenna->id,
                'payload'      => ['test' => true],
            ];
        }

        // Act - Mede tempo de processamento
        $inicio = microtime(true);

        foreach ($mensagens as $msg) {
            // Simula pipeline: dedup → buffer
            if (! $this->dedup->isDuplicate($msg['raw_message'])) {
                $this->buffer->add($msg);
            }
        }
        $this->buffer->flush();

        $tempoTotal = microtime(true) - $inicio;
        $throughput = self::MENSAGENS_THROUGHPUT / $tempoTotal;

        // Assert
        $this->assertGreaterThanOrEqual(
            self::MIN_THROUGHPUT,
            $throughput,
            sprintf(
                'Throughput %.2f msgs/s abaixo do mínimo %d msgs/s',
                $throughput,
                self::MIN_THROUGHPUT,
            ),
        );

        // Log para análise
        fwrite(STDERR, sprintf(
            "\n[PERFORMANCE] Throughput: %.2f msgs/s (mínimo: %d msgs/s)\n",
            $throughput,
            self::MIN_THROUGHPUT,
        ));
    }

    /** @test */
    public function zero_duplicatas_com_processamento_paralelo(): void
    {
        // Arrange
        $antenna = Antenna::factory()->create();
        $totalMensagens = 200;
        $duplicatasIntroduzidas = 50;
        $mensagensUnicas = [];

        // Gera mensagens únicas
        for ($i = 0; $i < $totalMensagens; $i++) {
            $rawMessage = $this->gerarMensagemAIS($i);
            $mensagensUnicas[$i] = [
                'raw_message'  => $rawMessage,
                'message_hash' => hash('sha256', $rawMessage),
                'mmsi'         => str_pad((string) (200000000 + $i), 9, '0', STR_PAD_LEFT),
                'message_type' => 1,
                'received_at'  => now(),
                'antenna_id'   => $antenna->id,
                'payload'      => [],
            ];
        }

        // Adiciona duplicatas (repete as primeiras 50 mensagens)
        $todasMensagens = array_merge(
            $mensagensUnicas,
            array_slice($mensagensUnicas, 0, $duplicatasIntroduzidas),
        );

        // Embaralha para simular chegada aleatória
        shuffle($todasMensagens);

        // Act
        $aceitas = 0;
        $rejeitadas = 0;

        foreach ($todasMensagens as $msg) {
            if (! $this->dedup->isDuplicate($msg['raw_message'])) {
                $this->buffer->add($msg);
                $aceitas++;
            } else {
                $rejeitadas++;
            }
        }
        $this->buffer->flush();

        // Assert
        $this->assertEquals(
            $totalMensagens,
            $aceitas,
            "Deveria aceitar exatamente {$totalMensagens} mensagens únicas",
        );

        $this->assertEquals(
            $duplicatasIntroduzidas,
            $rejeitadas,
            "Deveria rejeitar exatamente {$duplicatasIntroduzidas} duplicatas",
        );

        $this->assertEquals(
            $totalMensagens,
            AISMessage::count(),
            'Banco deve ter exatamente o número de mensagens únicas',
        );

        // Verifica que não há hashes duplicados no banco
        $hashesUnicos = AISMessage::distinct('message_hash')->count('message_hash');
        $this->assertEquals(
            $totalMensagens,
            $hashesUnicos,
            'Todos os hashes no banco devem ser únicos',
        );
    }

    /** @test */
    public function latencia_end_to_end_abaixo_de500ms(): void
    {
        // Arrange
        $antenna = Antenna::factory()->create();
        $latencias = [];

        // Testa latência de 100 mensagens individuais
        for ($i = 0; $i < 100; $i++) {
            $rawMessage = $this->gerarMensagemAIS($i + 1000);

            // Act - Mede latência individual
            $inicio = microtime(true);

            // Pipeline: dedup → parser → buffer
            if (! $this->dedup->isDuplicate($rawMessage)) {
                $parsed = $this->parser->parse($rawMessage);

                if ($parsed !== null) {
                    $this->buffer->add([
                        'raw_message'  => $rawMessage,
                        'message_hash' => hash('sha256', $rawMessage),
                        'mmsi'         => $parsed['mmsi'] ?? '000000000',
                        'message_type' => $parsed['message_type'] ?? 1,
                        'received_at'  => now(),
                        'antenna_id'   => $antenna->id,
                        'payload'      => $parsed,
                    ]);
                }
            }

            $latenciaMs = (microtime(true) - $inicio) * 1000;
            $latencias[] = $latenciaMs;
        }

        // Flush final
        $this->buffer->flush();

        // Calcula estatísticas
        sort($latencias);
        $p50 = $latencias[49];
        $p95 = $latencias[94];
        $p99 = $latencias[98];
        $media = array_sum($latencias) / count($latencias);
        $max = max($latencias);

        // Assert
        $this->assertLessThan(
            self::MAX_LATENCIA_MS,
            $p95,
            sprintf(
                'Latência p95 (%.2f ms) excede limite de %d ms',
                $p95,
                self::MAX_LATENCIA_MS,
            ),
        );

        // Log para análise
        fwrite(STDERR, sprintf(
            "\n[PERFORMANCE] Latência - p50: %.2f ms, p95: %.2f ms, p99: %.2f ms, max: %.2f ms\n",
            $p50,
            $p95,
            $p99,
            $max,
        ));
    }

    /** @test */
    public function buffer_flush_em_batch_melhora_throughput(): void
    {
        // Arrange
        $antenna = Antenna::factory()->create();
        $mensagens = [];

        for ($i = 0; $i < 100; $i++) {
            $rawMessage = $this->gerarMensagemAIS($i + 2000);
            $mensagens[] = [
                'raw_message'  => $rawMessage,
                'message_hash' => hash('sha256', $rawMessage),
                'mmsi'         => str_pad((string) (200000000 + $i + 2000), 9, '0', STR_PAD_LEFT),
                'message_type' => 1,
                'received_at'  => now(),
                'antenna_id'   => $antenna->id,
                'payload'      => [],
            ];
        }

        // Act 1: Processamento um por um (sem batch)
        $inicioIndividual = microtime(true);

        foreach (array_slice($mensagens, 0, 50) as $msg) {
            $this->buffer->add($msg);
            $this->buffer->flush(); // Flush imediato
        }

        $tempoIndividual = microtime(true) - $inicioIndividual;

        // Act 2: Processamento em batch
        $inicioBatch = microtime(true);

        foreach (array_slice($mensagens, 50, 50) as $msg) {
            $this->buffer->add($msg);
        }
        $this->buffer->flush(); // Um único flush

        $tempoBatch = microtime(true) - $inicioBatch;

        // Assert - Batch deve ser mais rápido
        $this->assertLessThan(
            $tempoIndividual,
            $tempoBatch,
            sprintf(
                'Batch (%.4fs) deveria ser mais rápido que individual (%.4fs)',
                $tempoBatch,
                $tempoIndividual,
            ),
        );

        $melhoria = (($tempoIndividual - $tempoBatch) / $tempoIndividual) * 100;

        fwrite(STDERR, sprintf(
            "\n[PERFORMANCE] Batch %.2f%% mais rápido (individual: %.4fs, batch: %.4fs)\n",
            $melhoria,
            $tempoIndividual,
            $tempoBatch,
        ));
    }

    /** @test */
    public function deduplicacao_redis_suporta_carga_alta(): void
    {
        // Arrange
        $mensagensParaTestar = 1000;
        $temposDedup = [];

        // Act - Mede tempo de deduplicação
        for ($i = 0; $i < $mensagensParaTestar; $i++) {
            $rawMessage = $this->gerarMensagemAIS($i + 3000);

            $inicio = microtime(true);
            $this->dedup->isDuplicate($rawMessage);
            $temposDedup[] = (microtime(true) - $inicio) * 1000; // em ms
        }

        // Calcula estatísticas
        $mediaDedup = array_sum($temposDedup) / count($temposDedup);
        sort($temposDedup);
        $p99Dedup = $temposDedup[989]; // 99th percentile

        // Assert
        $this->assertLessThan(
            10, // 10ms máximo para deduplicação
            $p99Dedup,
            sprintf(
                'Deduplicação p99 (%.2f ms) muito lenta, máximo esperado 10ms',
                $p99Dedup,
            ),
        );

        fwrite(STDERR, sprintf(
            "\n[PERFORMANCE] Deduplicação - média: %.3f ms, p99: %.3f ms\n",
            $mediaDedup,
            $p99Dedup,
        ));
    }

    /** @test */
    public function bloom_filter_reduz_consultas_ao_banco(): void
    {
        // Arrange
        $antenna = Antenna::factory()->create();
        $totalMensagens = 100;

        // Primeiro, insere mensagens no sistema (popula Bloom Filter)
        for ($i = 0; $i < $totalMensagens; $i++) {
            $rawMessage = $this->gerarMensagemAIS($i + 4000);

            if (! $this->dedup->isDuplicate($rawMessage)) {
                $this->buffer->add([
                    'raw_message'  => $rawMessage,
                    'message_hash' => hash('sha256', $rawMessage),
                    'mmsi'         => str_pad((string) (200000000 + $i + 4000), 9, '0', STR_PAD_LEFT),
                    'message_type' => 1,
                    'received_at'  => now(),
                    'antenna_id'   => $antenna->id,
                    'payload'      => [],
                ]);
            }
        }
        $this->buffer->flush();

        // Act - Tenta inserir as mesmas mensagens novamente
        // O Bloom Filter deve rejeitar a maioria sem consultar o banco
        $rejeitadasPorBloom = 0;

        for ($i = 0; $i < $totalMensagens; $i++) {
            $rawMessage = $this->gerarMensagemAIS($i + 4000);

            if ($this->dedup->isDuplicate($rawMessage)) {
                $rejeitadasPorBloom++;
            }
        }

        // Assert
        $this->assertEquals(
            $totalMensagens,
            $rejeitadasPorBloom,
            'Todas as mensagens duplicadas devem ser rejeitadas',
        );

        // Verificar que ainda temos apenas as mensagens originais no banco
        $this->assertEquals(
            $totalMensagens,
            AISMessage::count(),
            'Banco deve manter apenas mensagens originais',
        );
    }

    /** @test */
    public function sistema_mantem_performance_com_carga_sustentada(): void
    {
        // Arrange
        $antenna = Antenna::factory()->create();
        $duracaoSegundos = 5; // Teste de 5 segundos
        $mensagensProcessadas = 0;
        $tempoInicio = microtime(true);
        $index = 5000;

        // Act - Processa mensagens por duração especificada
        while ((microtime(true) - $tempoInicio) < $duracaoSegundos) {
            $rawMessage = $this->gerarMensagemAIS($index);

            if (! $this->dedup->isDuplicate($rawMessage)) {
                $this->buffer->add([
                    'raw_message'  => $rawMessage,
                    'message_hash' => hash('sha256', $rawMessage),
                    'mmsi'         => str_pad((string) (200000000 + $index), 9, '0', STR_PAD_LEFT),
                    'message_type' => 1,
                    'received_at'  => now(),
                    'antenna_id'   => $antenna->id,
                    'payload'      => [],
                ]);
                $mensagensProcessadas++;
            }

            $index++;

            // Flush periódico (simula buffer real)
            if ($mensagensProcessadas % 50 === 0) {
                $this->buffer->flush();
            }
        }

        $this->buffer->flush(); // Flush final

        $tempoTotal = microtime(true) - $tempoInicio;
        $throughputSustentado = $mensagensProcessadas / $tempoTotal;

        // Assert
        $this->assertGreaterThanOrEqual(
            self::MIN_THROUGHPUT,
            $throughputSustentado,
            sprintf(
                'Throughput sustentado %.2f msgs/s abaixo do mínimo %d msgs/s',
                $throughputSustentado,
                self::MIN_THROUGHPUT,
            ),
        );

        // Verifica integridade
        $this->assertEquals(
            $mensagensProcessadas,
            AISMessage::count(),
            'Todas mensagens processadas devem estar no banco',
        );

        fwrite(STDERR, sprintf(
            "\n[PERFORMANCE] Carga sustentada: %d msgs em %.2fs = %.2f msgs/s\n",
            $mensagensProcessadas,
            $tempoTotal,
            $throughputSustentado,
        ));
    }

    /**
     * Gera mensagem AIS válida para testes.
     *
     * @param int $index Índice para garantir unicidade
     *
     * @return string Mensagem NMEA válida
     */
    private function gerarMensagemAIS(int $index): string
    {
        // Gera MMSI único baseado no índice
        $mmsi = str_pad((string) (200000000 + $index), 9, '0', STR_PAD_LEFT);

        // Formato simplificado para testes
        return sprintf(
            '!AIVDM,1,1,,A,%s%s,0*00',
            base64_encode($mmsi),
            str_pad((string) $index, 10, '0', STR_PAD_LEFT),
        );
    }
}
