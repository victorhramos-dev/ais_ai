# CODE-STYLE: Padrões de Código do Sistema AIS

## Document Metadata
- **Version**: 1.1.0
- **Status**: ACTIVE
- **Last Updated**: 2025-02-04
- **Language**: PHP 8.2+ / Laravel 11.x
- **Comments Language**: Português Brasileiro (pt-BR)

---

## 1. Filosofia do Código

### 1.1 Princípios Fundamentais

Este documento estabelece os padrões de código para o sistema AIS Real-Time Processing.
Nosso objetivo é criar código que seja:

- **Legível**: Qualquer desenvolvedor deve entender rapidamente o que o código faz
- **Manutenível**: Mudanças devem ser simples e seguras
- **Testável**: Cada função deve ser facilmente testável isoladamente
- **Documentado**: Blocos complexos devem ter comentários em português brasileiro

> **Nota para Desenvolvedores Júnior**: Este documento foi escrito para ser seu guia. Se algo não estiver claro, consulte as seções de exemplos. O objetivo é que você se sinta confortável contribuindo para o projeto desde o primeiro dia.

### 1.2 Por que Comentários em Português?

O sistema AIS é operado por equipes brasileiras em portos brasileiros. Os comentários em português brasileiro servem para:

1. **Comunicação com a equipe local**: Desenvolvedores, operadores e gestores entendem o código
2. **Documentação natural**: O código se torna documentação viva
3. **Onboarding**: Novos membros da equipe não precisam dominar inglês técnico

```php
/**
 * BLOCO: Validação de mensagem NMEA antes do processamento
 * 
 * Este bloco verifica se a sentença NMEA recebida é válida para processamento.
 * A validação é crucial porque:
 * - Mensagens inválidas causam erros no parser Python
 * - Tag blocks podem conter timestamps que precisam ser removidos
 * - Checksum incorreto indica corrupção na transmissão
 * 
 * Passos realizados:
 * 1. Verifica se começa com !AIVDM ou $AIVDM (formato padrão AIS)
 * 2. Remove tag blocks (ex: \s:2573135,c:1671620143*0B\!AIVDM,...)
 * 3. Valida formato mínimo (tipo,mmsi,posição,etc)
 */
if (!$this->validarFormatoNMEA($mensagem)) {
    // Formato inválido - log e descarte
    Log::warning('Mensagem AIS com formato inválido descartada', [
        'mensagem' => substr($mensagem, 0, 50)
    ]);
    return false;
}
```

---

## 2. PHPDoc - Documentação de Código

### 2.1 Padrão PSR-5 com Extensões

Todo método público DEVE ter documentação PHPDoc completa. Métodos privados devem ter documentação mínima.

### 2.2 Estrutura Padrão de PHPDoc

```php
<?php

namespace App\Services\AIS;

/**
 * Classe responsável pela deduplicação de mensagens AIS.
 * 
 * Implementa estratégia de 3 camadas para garantir que não existam
 * mensagens duplicadas no banco de dados, mesmo com múltiplos pods
 * processando a mesma antena simultaneamente.
 * 
 * Camada 1: Redis SET NX (< 1ms para mensagens recentes)
 * Camada 2: Bloom Filter (histórico de 24h+)
 * Camada 3: PostgreSQL UPSERT (catch-all final)
 * 
 * @author Equipe AIS <equipe@ais.local>
 * @version 1.0.0
 */
class DeduplicationService
{
    /**
     * Prefixo para chaves de deduplicação no Redis.
     * Formato: ais:dedup:{hash}
     */
    private const PREFIXO_CHAVE_REDIS = 'ais:dedup:';

    /**
     * TTL para chaves Redis em segundos.
     * Mensagens duplicatas são rejeitadas por 5 minutos.
     * Valor otimizado para o padrão de repetição AIS (2-6 segundos).
     */
    private const TTL_REDIS = 300;

    /**
     * Gera hash determinístico para uma mensagem AIS.
     * 
     * Este método é a base de toda a estratégia de deduplicação.
     * O hash deve ser determinístico (mesma entrada = mesmo hash)
     * e não pode incluir timestamps, pois eles variam entre pods.
     * 
     * @param string $mensagemBruta Sentença NMEA bruta recebida da antena
     * 
     * @return string Hash SHA256 truncado para 32 caracteres hexadecimais
     * 
     * @throws \InvalidArgumentException Se a mensagem estiver vazia
     * @throws \RuntimeException Se não for possível gerar o hash
     * 
     * @example
     * ```php
     * $servico = new DeduplicationService();
     * 
     * // Hash consistente para mesma mensagem
     * $hash1 = $servico->gerarHash('!AIVDM,1,1,,A,13HOI:0P00...,0*44');
     * $hash2 = $servico->gerarHash('!AIVDM,1,1,,A,13HOI:0P00...,0*44');
     * 
     * // hash1 === hash2 ✓
     * ```
     */
    public function gerarHash(string $mensagemBruta): string
    {
        // Implementação...
    }

    /**
     * Verifica se uma mensagem é duplicata.
     * 
     * Executa a verificação em 3 camadas, parando na primeira
     * camada que identificar a duplicata.
     * 
     * @param string $hash Hash da mensagem (retornado por gerarHash)
     * 
     * @return bool True se for duplicata (rejeitar), False se for nova (processar)
     * 
     * @example
     * ```php
     * $hash = $servico->gerarHash($mensagem);
     * 
     * if ($servico->isDuplicata($hash)) {
     *     // Mensagem duplicata - não processar
     *     return;
     * }
     * 
     * // Nova mensagem - prosseguir com processamento
     * ```
     */
    public function isDuplicata(string $hash): bool
    {
        // Implementação...
    }
}
```

### 2.3 Tag Obrigatórias por Contexto

#### Métodos que Lançam Exceções
```php
/**
 * @throws \InvalidArgumentException Quando os parâmetros forem inválidos
 * @throws \RuntimeException Quando houver erro de execução
 */
```

#### Métodos com Retornos Complexos
```php
/**
 * @return array{sucesso: bool, dados?: array, erro?: string}
 * 
 * @example Retorno de sucesso:
 * ['sucesso' => true, 'dados' => ['id' => 123, 'mmsi' => '227006760']]
 * 
 * @example Retorno de erro:
 * ['sucesso' => false, 'erro' => 'Mensagem inválida', 'codigo' => 'INVALID_FORMAT']
 */
```

#### Métodos com Efeitos Colaterais
```php
/**
 * Inicializa o Bloom Filter no Redis.
 * 
 * ATENÇÃO: Este método deve ser chamado apenas uma vez durante
 * a inicialização da aplicação. Chamadas múltiplas são seguras
 * (o Bloom Filter já existente será detectado).
 * 
     * @return void
 */
public function inicializarBloomFilter(): void
```

### 2.4 Exemplos de PHPDoc por Tipo de Método

#### Construtor com Injeção de Dependências
```php
/**
 * Construtor do serviço.
 * 
     * As dependências são injetadas pelo container Laravel,
     * permitindo testes unitários com mocks.
     * 
     * @param \Illuminate\Support\Facades\Redis $redisFacade Interface Redis
     * @param \App\Services\AIS\ConfigService $configServico Configurações do sistema
     * 
     * @example
     * O container Laravel injeta automaticamente as dependências:
     * ```php
     * $servico = app(DeduplicationService::class);
     * // Redis e ConfigService são injetados automaticamente
     * ```
 */
public function __construct(
    protected \Illuminate\Support\Facades\Redis $redisFacade,
    protected \App\Services\AIS\ConfigService $configServico
) {}
```

#### Métodos com Parâmetros Opcionais
```php
/**
 * Encontra mensagens AIS por critérios flexíveis.
 * 
     * @param array $filtros Array de filtros aplicáveis:
     *                         - mmsi: string|null Filtro por MMSI
     *                         - tipo: int|null Filtro por tipo de mensagem (1-27)
     *                         - data_inicio: string|null Data inicial (ISO8601)
     *                         - data_fim: string|null Data final (ISO8601)
     *                         - limite: int|null Limite de resultados (padrão: 100)
     * 
     * @return \Illuminate\Database\Eloquent\Collection Coleção de mensagens
 * 
     * @throws \InvalidArgumentException Se os filtros forem inválidos
 * 
     * @example
     * ```php
     * $mensagens = $repo->findByFilters([
     *     'mmsi' => '227006760',
     *     'tipo' => 1,
     *     'data_inicio' => '2024-01-15T00:00:00Z',
     *     'limite' => 50
     * ]);
     * ```
 */
public function findByFilters(array $filtros): \Illuminate\Database\Eloquent\Collection
```

---

## 3. Comentários em Blocos Complexos

### 3.1 Regra de Complexidade Ciclomática

**Todo bloco de código com complexidade ciclomática maior que 2 DEVE ter comentários em português brasileiro.**

Complexidade ciclomática mede o número de caminhos independentes em um programa. Um `if` simples tem complexidade 2. Um `if` dentro de um `for` tem complexidade 3.

### 3.2 Exemplos de Blocos que Precisam de Comentários

#### Bloco IF-ELSE Aninhado
```php
/**
 * BLOCO: Decisão de rota de processamento baseada no tipo de mensagem AIS
 * 
 * Este bloco direciona a mensagem para o processamento correto baseado
 * no tipo (msg_type) extraído pelo parser Python.
 * 
 * Tipos de mensagem:
 * - 1, 2, 3: Position Report Class A (dados de navegação dinâmicos)
 * - 5: Static and Voyage Data (informações fixas do navio)
 * - 18, 19: Position Report Class B (similar ao tipo 1 mas para transponders B)
 * - 24: Class B Static Data (dados estáticos para Classe B)
 * - Outros: Tipos especializados (SAR, ATON, etc.)
 * 
 * A decisão afeta:
 * 1. Quais campos são extraídos para o payload
 * 2. Se o vessel cache é atualizado (tipos 5 e 24)
 * 3. Como o dado é apresentado na API
 */
$tipoMensagem = $dadosParseados['msg_type'] ?? 0;

if (in_array($tipoMensagem, [1, 2, 3])) {
    // Tipos 1-3: Position Report Class A
    // Contêm dados de navegação: posição, velocidade, rumo, status
    // Atualiza apenas posição do vessel, não dados estáticos
    $this->atualizarPosicaoVessel($mmsi, $dadosParseados);
    
} elseif (in_array($tipoMensagem, [5])) {
    // Tipo 5: Static and Voyage Data
    // Contém dados fixos: nome do navio, IMO, dimensões, destino
    // Atualiza cache do vessel com informações completas
    $this->atualizarVesselCompleto($mmsi, $dadosParseados);
    
} elseif (in_array($tipoMensagem, [18, 19])) {
    // Tipos 18-19: Position Report Class B
    // Similar aos tipos 1-3 mas para transponders Classe B
    // Menos campos disponíveis que Classe A
    $this->atualizarPosicaoVessel($mmsi, $dadosParseados);
    
} elseif ($tipoMensagem === 24) {
    // Tipo 24: Class B Static Data
    // Pode vir em 2 partes (partno 0 e 1)
    // Atualiza dados estáticos parciais ou completos
    $this->processarDadosEstaticosClasseB($mmsi, $dadosParseados);
    
} else {
    // Tipos 9, 21, 27, etc.: Mensagens especializadas
    // SAR, Aids to Navigation, Scheduled position report
    // Tratamento específico por tipo
    $this->processarMensagemEspecializada($tipoMensagem, $dadosParseados);
}
```

#### Bloco de Retry com Exponencial Backoff
```php
/**
 * BLOCO: Tentativa de reconexão com backoff exponencial
 * 
 * Este bloco implementa a estratégia de retry para reconexão à antena
 * quando a conexão é perdida. O backoff exponencial evita sobrecarga
 * no servidor de destino e dá tempo para resolução de problemas.
 * 
 * Funcionamento:
 * 1. Primeira tentativa: imediata
 * 2. Segunda tentativa: 5 segundos
 * 3. Terceira tentativa: 10 segundos
 * 4. Quarta tentativa: 20 segundos
 * 5. Quinta tentativa: 40 segundos
 * 6. Tentativas subsequentes: máximo de 5 minutos (300s)
 * 
 * Limite de tentativas: 10 (configurável via MAX_RECONNECT_ATTEMPTS)
 * Após limite atingido, lança exceção para permitir tratamento externo
 */
$tentativas = 0;
$atrasoSegundos = 5; // Atraso inicial em segundos

while ($tentativas < $this->maximoTentativas) {
    try {
        $this->criarConexaoSocket($host, $porta, $protocolo);
        
        // Conexão bem-sucedida - sai do loop
        $this->logInfo('Conexão estabelecida após ' . ($tentativas + 1) . ' tentativa(s)');
        break;
        
    } catch (\Exception $e) {
        $tentativas++;
        
        // Verifica se atingiu limite de tentativas
        if ($tentativas >= $this->maximoTentativas) {
            // Limite atingido - propaga exceção
            throw new \RuntimeException(
                "Falha após {$tentativas} tentativas. Última erro: {$e->getMessage()}",
                0,
                $e
            );
        }
        
        // Calcula atraso com backoff exponencial
        // pow(2, $tentativas - 1) = 1, 2, 4, 8, 16...
        $atrasoCalculado = $atrasoSegundos * pow(2, $tentativas - 1);
        
        // Limita atraso máximo a 5 minutos (300 segundos)
        $atrasoFinal = min($atrasoCalculado, 300);
        
        $this->logWarning("Tentativa {$tentativas} falhou. Retentando em {$atrasoFinal}s", [
            'host' => $host,
            'erro' => $e->getMessage()
        ]);
        
        // Aguarda antes da próxima tentativa
        sleep($atrasoFinal);
    }
}
```

#### Bloco de Processamento em Batch
```php
/**
 * BLOCO: Processamento de mensagens em lote com buffer
 * 
 * Este bloco implementa o padrão de buffer para otimização de INSERTs
 * no PostgreSQL. Em vez de inserir uma mensagem por vez (overhead alto),
 * acumulamos mensagens e inserimos em lotes de 50 ou a cada 2 segundos.
 * 
 * Benefícios:
 * - Reduz overhead de conexão com banco de dados
 * - Diminui locks e contention
 * - Melhora throughput de inserts
 * - Mantém latência aceitável (< 2 segundos)
 * 
 * Gatilhos de flush (esvaziamento do buffer):
 * 1. Tamanho >= 50 mensagens
 * 2. Tempo >= 2 segundos desde último flush
 * 3. Shutdown gracioso (flush final)
 * 
 * Tratamento de erros:
 * - Se INSERT falhar, mensagens são recolocadas no buffer
 * - Erro é logado para investigação
 * - Não perde dados em caso de falha temporária
 */
$bufferContador = 0;
$bufferTempo = time();
$bufferMensagens = [];

while ($mensagem = $this->fila->pop()) {
    // Adiciona mensagem ao buffer
    $bufferMensagens[] = $mensagem;
    $bufferContador++;
    
    // BLOCO: Verificação de condições para flush do buffer
    // 
    // Duas condições podem disparar o flush:
    // 1. Buffer cheio: $bufferContador >= 50 mensagens
    // 2. Tempo esgotado: time() - $bufferTempo >= 2 segundos
    // 
    // A verificação de tempo previne que mensagens fiquem
    // presas no buffer por muito tempo, garantindo latência baixa.
    if ($bufferContador >= 50 || (time() - $bufferTempo) >= 2) {
        // Flush do buffer para o banco de dados
        try {
            $inseridos = $this->batchInsert($bufferMensagens);
            
            $this->logInfo("Buffer flush: {$inseridos}/{$bufferContador} mensagens inseridas");
            
        } catch (\Exception $e) {
            // BLOCO: Recuperação de erro
            // 
            // Se o INSERT falhar, precisamos decidir:
            // 1. Recolocar mensagens no buffer para retry?
            // 2. Descartar mensagens?
            // 3. Propagar erro para tratamento externo?
            // 
            // Nossa escolha: Recolocar no início do buffer (preservar ordem)
            // e propagar para monitoramento, mas continuar processando.
            // Assim não perdemos dados e alertamos sobre o problema.
            $this->logError("Falha no batch insert", [
                'mensagens_count' => $bufferContador,
                'erro' => $e->getMessage()
            ]);
            
            // Recoloca mensagens no início do buffer (frente da fila)
            array_unshift($bufferMensagens, ...$bufferMensagens);
        }
        
        // Reset do buffer
        $bufferMensagens = [];
        $bufferContador = 0;
        $bufferTempo = time();
    }
}

// BLOCO: Flush final durante shutdown
// 
// Quando o receiver é desligado (SIGTERM, SIGINT), precisamos
// garantir que todas as mensagens pendentes no buffer sejam salvas.
// Este bloco executa no destruct ou shutdown para garantir
// que nenhum dado seja perdido.
if (!empty($bufferMensagens)) {
    $this->logInfo("Flush final: " . count($bufferMensagens) . " mensagens");
    $this->batchInsert($bufferMensagens);
}
```

#### Bloco de Loop Principal com Condição de Parada
```php
/**
 * BLOCO: Loop principal de recebimento de mensagens
 * 
 * Este é o coração do receiver. O loop executa continuamente
 * recebendo e processando mensagens até receber sinal de parada.
 * 
 * Características:
 * - Non-blocking reads com timeout curto (10ms)
 * - Verificação periódica de sinais (Ctrl+C)
 * - Verificação de estado do buffer
 * - Logging de estatísticas a cada 10 segundos
 * 
 * Condições de parada:
 * 1. SIGTERM (graceful shutdown)
 * 2. SIGINT (Ctrl+C)
 * 3. SIGHUP (reload de configuração)
 * 4. Erro crítico de conexão
 * 
 * O loop usa usleep(10000) = 10ms para balancear
 * responsividade (detectá Ctrl+C rapidamente) e CPU usage.
 */
$deveContinuar = true;
$ultimoLogEstatisticas = time();

while ($deveContinuar) {
    // BLOCO: Verificação de sinais de parada
    // 
    // Verificamos a cada iteração se recebemos sinal para parar.
    // O Laravel configura handlers de sinal que modificam
    // $deveContinuar para false quando necessário.
    // 
    // Sinais tratados:
    // - SIGTERM: shutdown gracioso (espera flush do buffer)
    // - SIGINT: equivalente ao Ctrl+C (shutdown imediato)
    // - SIGHUP: reload de configuração (reconecta se necessário)
    if (!$this->deveContinuarRecebendo()) {
        $this->logInfo("Sinal de parada recebido, encerrando loop");
        break;
    }
    
    // BLOCO: Recebimento de mensagem (non-blocking com timeout)
    // 
    // $this->receive() retorna:
    // - string: mensagem NMEA válida recebida
    // - null: timeout (não há dados disponíveis ainda)
    // - false: erro de conexão (pode tentar reconectar)
    // 
    // O timeout de 10ms permite responsividade rápida
    // sem consumir 100% da CPU.
    $mensagem = $this->receive();
    
    if ($mensagem === null) {
        // Timeout - não há dados, continua o loop
        usleep(10000); // 10 milissegundos
        continue;
    }
    
    if ($mensagem === false) {
        // Erro de conexão - tenta reconectar automaticamente
        $this->tratarDesconexao();
        continue;
    }
    
    // Processa mensagem recebida
    $this->processarMensagem($mensagem);
    
    // BLOCO: Logging periódico de estatísticas
    // 
    // A cada 10 segundos, logamos estatísticas importantes
    // para monitoramento. Isso é útil para:
    // - Detectar problemas de performance
    // - Verificar se estamos recebendo mensagens
    // - Identificar picos de duplicatas
    // - Depuração de problemas em produção
    if (time() - $ultimoLogEstatisticas >= 10) {
        $this->logEstatisticas();
        $ultimoLogEstatisticas = time();
    }
}
```

---

## 4. Estrutura TDD - Test-Driven Development

### 4.1 Filosofia TDD no Projeto AIS

Seguimos o ciclo **Red-Green-Refactor**:

1. **Red**: Escrevemos o teste que falha primeiro
2. **Green**: Implementamos o mínimo para passar
3. **Refactor**: Melhoramos o código mantendo testes passando

### 4.2 Estrutura de Teste Padrão

```php
<?php

namespace Tests\Unit\Services\AIS;

use Tests\TestCase;
use App\Services\AIS\DeduplicationService;
use Illuminate\Support\Facades\Redis;

/**
 * Testes unitários para DeduplicationService.
 * 
 * Estes testes seguem o padrão TDD:
 * 1. Cada teste cobre um comportamento específico
 * 2. Nomes descritivos indicam o que está sendo testado
 * 3. Arrange-Act-Assert para clareza
 * 
 * Cobertura esperada: 100% dos métodos públicos
 */
class DeduplicationServiceTest extends TestCase
{
    /**
     * Serviço sendo testado.
     * Inicializado em setUp() para cada teste.
     */
    private DeduplicationService $servico;

    /**
     * Configuração antes de cada teste.
     * 
     * O método setUp() é executado ANTES de cada teste.
     * Usamos para:
     * - Criar instância do serviço
     * - Limpar dados de testes anteriores (Redis keys)
     * - Configurar mocks necessários
     */
    protected function setUp(): void
    {
        parent::setUp();
        
        // Cria instância do serviço
        $this->servico = new DeduplicationService();
        
        // Limpa chaves de teste do Redis
        // IMPORTANTE: Isolar testes uns dos outros
        Redis::del('ais:dedup:test_hash_1');
        Redis::del('ais:dedup:test_hash_2');
        Redis::del('ais:dedup:stats');
    }

    /**
     * Limpeza após cada teste.
     */
    protected function tearDown(): void
    {
        // Limpa dados de teste
        Redis::del('ais:dedup:test_hash_1');
        Redis::del('ais:dedup:test_hash_2');
        
        parent::tearDown();
    }

    /**
     * @test
     * 
     * Teste: Deve gerar hash determinístico para mesma mensagem.
     * 
     * Este teste verifica que o método gerarHash() sempre retorna
     * o mesmo valor para a mesma entrada - característica essencial
     * para deduplicação funcionar corretamente.
     * 
     * Arrange (Preparação):
     * - Criamos uma mensagem NMEA de exemplo
     * - Instanciamos o serviço
     * 
     * Act (Ação):
     * - Chamamos gerarHash() duas vezes com a mesma entrada
     * 
     * Assert (Verificação):
     * - Os dois hashes devem ser iguais
     * - Hash deve ter exatamente 32 caracteres
     */
    public function deveGerarHashDeterministicoParaMesmaMensagem(): void
    {
        // Arrange
        $mensagem = '!AIVDM,1,1,,A,13HOI:0P00`SstvFnFbeGH6L088h,0*44';
        
        // Act
        $hash1 = $this->servico->gerarHash($mensagem);
        $hash2 = $this->servico->gerarHash($mensagem);
        
        // Assert
        $this->assertEquals($hash1, $hash2);
        $this->assertEquals(32, strlen($hash1));
    }

    /**
     * @test
     * 
     * Teste: Deve ignorar diferenças de case no hash.
     * 
     * AIS mensagens podem chegar em maiúsculas ou minúsculas.
     * O hash deve ser case-insensitive.
     */
    public function deveIgnorarCaseNoHash(): void
    {
        // Arrange
        $mensagemMaiuscula = '!AIVDM,1,1,,A,13HOI:0P00...,0*44';
        $mensagemMinuscula = '!aivdm,1,1,,a,13hoi:0p00...,0*44';
        
        // Act
        $hashMaiusculo = $this->servico->gerarHash($mensagemMaiuscula);
        $hashMinusculo = $this->servico->gerarHash($mensagemMinuscula);
        
        // Assert
        $this->assertEquals($hashMaiusculo, $hashMinusculo);
    }

    /**
     * @test
     * 
     * Teste: Deve remover tag block antes de gerar hash.
     * 
     * Tag blocks contêm timestamps que variam entre pods.
     * O hash deve ser gerado apenas da sentença NMEA core.
     */
    public function deveRemoverTagBlockAntesDeGerarHash(): void
    {
        // Arrange
        $comTag = '\s:2573135,c:1671620143*0B\!AIVDM,1,1,,A,16:=?;0P00,0*44';
        $semTag = '!AIVDM,1,1,,A,16:=?;0P00,0*44';
        
        // Act
        $hashComTag = $this->servico->gerarHash($comTag);
        $hashSemTag = $this->servico->gerarHash($semTag);
        
        // Assert
        $this->assertEquals($hashComTag, $hashSemTag);
    }

    /**
     * @test
     * 
     * Teste: Deve gerar hashes diferentes para mensagens diferentes.
     * 
     * Garante que mensagens distintas não gerem hash colisão.
     */
    public function deveGerarHashesDiferentesParaMensagensDiferentes(): void
    {
        // Arrange
        $mensagem1 = '!AIVDM,1,1,,A,13HOI:0P00...,0*44';
        $mensagem2 = '!AIVDM,1,1,,B,15M67FC000G...,0*5C';
        
        // Act
        $hash1 = $this->servico->gerarHash($mensagem1);
        $hash2 = $this->servico->gerarHash($mensagem2);
        
        // Assert
        $this->assertNotEquals($hash1, $hash2);
    }

    /**
     * @test
     * 
     * Teste: Deve detectar duplicata na segunda verificação.
     * 
     * Verifica que isDuplicata() retorna:
     * - false na primeira vez (mensagem nova)
     * - true na segunda vez (mesmo hash = duplicata)
     */
    public function deveDetectarDuplicataNaSegundaVerificacao(): void
    {
        // Arrange
        $hashTeste = 'test_duplicata_' . uniqid();
        
        // Act & Assert - Primeira vez (nova mensagem)
        $primeiraVerificacao = $this->servico->isDuplicata($hashTeste);
        $this->assertFalse($primeiraVerificacao, "Primeira verificação deve retornar false");
        
        // Act & Assert - Segunda vez (duplicata)
        $segundaVerificacao = $this->servico->isDuplicata($hashTeste);
        $this->assertTrue($segundaVerificacao, "Segunda verificação deve retornar true");
    }

    /**
     * @test
     * 
     * Teste: Deve rastrear estatísticas de deduplicação.
     * 
     * Verifica que as estatísticas são atualizadas corretamente.
     */
    public function deveRastrearEstatisticas(): void
    {
        // Arrange
        $hash1 = 'stats_test_' . uniqid();
        $hash2 = 'stats_test_' . uniqid();
        
        // Act
        $this->servico->isDuplicata($hash1);
        $this->servico->isDuplicata($hash1); // duplicata
        $this->servico->isDuplicata($hash2);
        
        // Assert
        $estatisticas = $this->servico->getStats();
        
        $this->assertGreaterThanOrEqual(3, $estatisticas['verificadas']);
        $this->assertGreaterThanOrEqual(1, $estatisticas['duplicatas_camada1']);
    }
}
```

### 4.3 Convenções de Nomeação para Testes

| Padrão | Exemplo | Descrição |
|---------|---------|-----------|
| `deve[Verbo]` | `deveGerarHashDeterministico` | Comportamento esperado |
| `naoDeve` | `naoGerarExcecaoParaMensagemValida` | Comportamento negativo |
| `deveLancar` | `deveLancarExcecaoParaMensagemVazia` | Exceções esperadas |
| `deveRetornar` | `deveRetornarVerdadeiroParaDuplicata` | Retornos específicos |

### 4.4 Organização de Testes

```
tests/
├── Unit/
│   └── Services/
│       └── AIS/
│           ├── DeduplicationServiceTest.php
│           ├── ParserServiceTest.php
│           ├── ReceiverServiceTest.php
│           ├── MessageBufferServiceTest.php
│           └── AnalysisServiceTest.php
│
├── Feature/
│   └── API/
│       ├── MessagesEndpointTest.php
│       ├── VesselsEndpointTest.php
│       └── AnalysisEndpointTest.php
│
└── Integration/
    └── AISPipelineTest.php
```

---

## 5. Padrões de Código PHP

### 5.1 Formatação (PSR-12)

Usamos PSR-12 como base, com algumas extensões:

```php
<?php

declare(strict_types=1);

namespace App\Services\AIS;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

/**
 * Classe de exemplo mostrando padrões de formatação.
 */
class ExemploFormatacao
{
    /**
     * Propriedade com tipo declarado.
     */
    private string $nomeServico;

    /**
     * Propriedade nullable.
     */
    private ?int $id = null;

    /**
     * Array com tipo declarado.
     * 
     * @var array<int, array{mensagem: string, hash: string}>
     */
    private array $buffer = [];

    /**
     * Método com parâmetros tipados.
     * 
     * @param string $mensagem Sentença NMEA
     * @param int $tentativa Número da tentativa (padrão: 1)
     * 
     * @return bool Sucesso da operação
     */
    public function processar(string $mensagem, int $tentativa = 1): bool
    {
        // Variável com tipo declarado
        $sucesso = false;
        
        // Estrutura de controle
        if (!empty($mensagem)) {
            $sucesso = true;
        }
        
        return $sucesso;
    }

    /**
     * Método com retorno nullable.
     * 
     * @param string $hash Hash da mensagem
     * 
     * @return array|null Dados da mensagem ou null se não encontrada
     */
    public function buscarPorHash(string $hash): ?array
    {
        return null;
    }
}
```

### 5.2 Classes e Métodos

```php
<?php

declare(strict_types=1);

namespace App\Services\AIS;

/**
 * Serviço de exemplo com contratos e traits.
 * 
 * Princípios aplicados:
 * - Dependency Injection no construtor
 * - Interfaces para contratos
 * - Traits para compartilhamento de código
 * - Constantes para valores mágicos
 */
class ExemploServico implements ExemploServicoInterface
{
    use ExemploTrait;

    /**
     * Constantes no topo da classe.
     */
    private const TAMANHO_MAXIMO = 100;
    private const TIMEOUT_PADRAO = 30;

    /**
     * Dependency Injection via construtor.
     * 
     * @param \Illuminate\Support\Facades\Redis $redis
     * @param \Psr\Log\LoggerInterface $logger
     */
    public function __construct(
        protected \Illuminate\Support\Facades\Redis $redis,
        protected \Psr\Log\LoggerInterface $logger
    ) {}

    /**
     * Exemplo de método estático.
     * 
     * @param string $mmsi MMSI do vessel
     * 
     * @return self Nova instância do serviço
     */
    public static function criar(string $mmsi): self
    {
        return new self();
    }

    /**
     * Exemplo de método com return type union (PHP 8.0+).
     * 
     * @param int $tipo Tipo de mensagem
     * 
     * @return array|bool Dados ou false se inválido
     */
    public function validarTipo(int $tipo): array|bool
    {
        return true;
    }
}
```

---

## 6. Git e Controle de Versão

### 6.1 Conventional Commits em Português

```
<tipo>(<escopo>): <descrição>

[corpo opcional]

[rodapé opcional]
```

### 6.2 Tipos de Commit

| Tipo | Descrição | Exemplo |
|------|-----------|---------|
| `feat` | Nova funcionalidade | `feat(buffer): adiciona flush por tempo` |
| `fix` | Correção de bug | `fix(dedup): corrige hash para mensagens com tag block` |
| `docs` | Documentação | `docs(readme): atualiza instruções de instalação` |
| `style` | Formatação de código | `style: aplica php-cs-fixer` |
| `refactor` | Refatoração | `refactor(parser): extrai validação para classe separada` |
| `test` | Adição/modificação de testes | `test(dedup): adiciona teste para hash case-insensitive` |
| `chore` | Tarefas de manutenção | `chore(deps): atualiza dependências` |

### 6.3 Exemplos de Commits

```bash
# Nova feature
git commit -m "feat(receiver): adiciona suporte a protocolo UDP

Adiciona capacidade do receiver conectar via UDP além de TCP,
permitindo uso com antenas que transmitem via UDP broadcast.

Closes #45"

# Correção de bug
git commit -m "fix(dedup): corrige remoção de tag block com timestamp

O hash estava incluindo o timestamp do tag block, causando
hashes diferentes para mesma mensagem recebida em pods diferentes.

Corrigido usando regex para extrair apenas a sentença NMEA core."

# Testes
git commit -m "test(parser): adiciona testes para todos os tipos de mensagem AIS

Adiciona 27 testes, um para cada tipo de mensagem AIS (1-27),
garantindo cobertura completa do parser Python."
```

---

## 7. Configurações de Ferramentas

### 7.1 PHP CS Fixer (.php-cs-fixer.php)

```php
<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

/**
 * Configuração do PHP CS Fixer para o projeto AIS.
 * 
 * Esta configuração aplica os padrões PSR-12 com algumas
 * customizações específicas do projeto.
 */

$finder = Finder::create()
    ->in([
        __DIR__ . '/app',
        __DIR__ . '/tests',
    ])
    ->name('*.php')
    ->ignoreDotFiles(true)
    ->ignoreVCS(true);

$config = new Config();

return $config
    ->setRules([
        '@PSR12' => true,
        'phpdoc_to_comment' => false,
        'array_syntax' => ['syntax' => 'short'],
        'binary_operator_spaces' => [
            'operators' => ['=>' => 'align_single_space']
        ],
        'blank_line_after_opening_tag' => true,
        'braces' => [
            'allow_single_line_closure' => true,
        ],
        'class_definition' => [
            'single_line' => true,
        ],
        'constant_case' => ['case' => 'lower'],
        'function_typehint_space' => true,
        'no_extra_blank_lines' => [
            'tokens' => ['extra', 'throw', 'use'],
        ],
        'no_unused_imports' => true,
        'ordered_imports' => [
            'imports_order' => [
                'const',
                'function',
                'class',
            ],
            'sort_algorithm' => 'alpha',
        ],
        'phpdoc_align' => [
            'align' => 'vertical',
        ],
        'phpdoc_annotation_without_dot' => false,
        'phpdoc_indent' => false,
        'phpdoc_no_empty_return' => false,
        'phpdoc_order' => true,
        'phpdoc_separation' => false,
        'phpdoc_to_comment' => false,
        'single_trait_insert_per_statement' => false,
        'ternary_operator_spaces' => true,
        'visibility_required' => [
            'elements' => ['property', 'method', 'const'],
        ],
    ])
    ->setFinder($finder);
```

### 7.2 EditorConfig (.editorconfig)

```ini
root = true

[*]
indent_style = space
indent_size = 4
end_of_line = lf
charset = utf-8
trim_trailing_whitespace = true
insert_final_newline = true

[*.php]
indent_size = 4

[*.md]
indent_size = 2

[*.{json,yaml,yml}]
indent_size = 2
```

---

## 8. Checklist de Código

### 8.1 Antes de Commitar

- [ ] PHP CS Fixer foi executado (`vendor/bin/php-cs-fixer fix`)
- [ ] Todos os testes passam (`./vendor/bin/pest`)
- [ ] PHPDoc está completo para métodos públicos
- [ ] Comentários em pt-BR para blocos CC > 2
- [ ] Nomes de variáveis são descritivos em português/inglês
- [ ] Commits seguem Conventional Commits
- [ ] Não há `dd()`, `var_dump()` ou código de debug
- [ ] Secrets não estão no código (usar env)

### 8.2 Durante Code Review

- [ ] Lógica é fácil de entender?
- [ ] Nomes são autoexplicativos?
- [ ] Funções são pequenas (< 20 linhas)?
- [ ] Complexidade ciclomática é baixa (< 10)?
- [ ] Testes cobrem os casos de borda?
- [ ] Error handling está presente?
- [ ] Logging é adequado?

---

## 9. Referências Rápidas

### 9.1 Comandos Úteis

```bash
# PHP CS Fixer
./vendor/bin/php-cs-fixer fix --dry-run --diff
./vendor/bin/php-cs-fixer fix

# Tests
./vendor/bin/pest
./vendor/bin/pest --filter="Deduplication"
./vendor/bin/pest --coverage

# PHPStan (Static Analysis)
./vendor/bin/phpstan analyze app tests

# Rector (Automated Refactoring)
./vendor/bin/rector process app --dry-run
```

### 9.2 Links Úteis

- [PSR-12: Extended Coding Style Guide](https://www.php-fig.org/psr/psr-12/)
- [PHPDoc Documentation](https://docs.phpdoc.de/)
- [PHPUnit Documentation](https://phpunit.de/)
- [Laravel Testing](https://laravel.com/docs/testing)
- [Pest PHP Testing](https://pestphp.com/)