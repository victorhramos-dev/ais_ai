# AGENTS.md: Base de Conhecimento para Agentes AI

## Document Metadata

- **Version**: 1.1.0
- **Status**: ACTIVE
- **Last Updated**: 2025-02-04
- **Purpose**: Guide for AI agents navigating the AIS codebase

---

## Filosofia

Obedecer fielmente o CODE-STYLE.md

## Quick Reference

### Stack Tecnológico

| Camada      | Tecnologia      | Versão                         |
| ----------- | --------------- | ------------------------------ |
| Backend     | Laravel         | 11.x                           |
| PHP         | PHP             | 8.2+                           |
| Database    | PostgreSQL      | 15+ (particionamento temporal) |
| Cache/Queue | Redis + ReBloom | 7.x                            |
| Parser      | pyais           | 2.x (Python 3.11+)             |
| LLM         | Minimax.io      | API v1 (abab6.5-chat)          |
| WebSocket   | Laravel Reverb  | 1.x                            |
| Queue       | Laravel Horizon | 5.x                            |

### Comandos Principais

```bash
# Desenvolvimento
php artisan serve                    # Servidor dev (porta 8000)
php artisan ais:listen               # Inicia receiver AIS
php artisan queue:work --queue=ais-analysis  # Worker de análise

# Testes
php artisan test                     # Todos os testes
php artisan test --filter=Dedup      # Testes de deduplicação

# Database
php artisan migrate --database=ais   # Migrations AIS
php artisan db:seed --class=AntennaSeeder  # Seed antenas

# Build/Deploy
composer install --no-dev            # Dependências produção
php artisan config:cache             # Cache de config
php artisan route:cache              # Cache de rotas

# Qualidade de Código (OBRIGATÓRIO)
composer pint                        # Formatar código (PSR-12)
composer phpstan                     # Análise estática (level 5)
composer analyze                     # Pint + PHPStan combinados
composer fix                         # Alias para pint (auto-fix)
```

### Ferramentas de Qualidade de Código (OBRIGATÓRIO)

| Ferramenta             | Comando            | Propósito                     |
| ---------------------- | ------------------ | ----------------------------- |
| **Laravel Pint**       | `composer pint`    | Formatação automática PSR-12  |
| **PHPStan + Larastan** | `composer phpstan` | Análise estática level 5      |
| **Analyze**            | `composer analyze` | Executa Pint (test) + PHPStan |
| **Fix**                | `composer fix`     | Auto-correção de formatação   |

#### Obrigações do Agente

1. **Após editar qualquer arquivo PHP**, execute `composer analyze` para verificar:
   - Formatação PSR-12 (Pint)
   - Erros de tipo estático (PHPStan level 5)

2. **Se houver erros de formatação**, execute `composer fix` para corrigir automaticamente

3. **Se houver erros de PHPStan**, corrija manualmente antes de finalizar a tarefa

4. **Nunca ignore erros** - todos devem ser resolvidos ou documentados como exceção em `phpstan.neon`

#### Configuração

- **phpstan.neon**: Configuração do PHPStan com Larastan (level 5)
- **pint.json**: Configuração do Laravel Pint (PSR-12 + regras customizadas)

### Padrões de Código (Resumo)

- **PHPDoc obrigatório** em todas as classes e métodos públicos
- **Comentários em português brasileiro** para blocos com CC > 2
- **Constantes** para valores mágicos (NUNCA hardcode)
- **TDD**: Arrange-Act-Assert
- **Conexão 'ais'** para todas as operações de banco AIS

### Proibições

| Proibido                                   | Motivo                |
| ------------------------------------------ | --------------------- |
| `as any`, `@ts-ignore`, `@ts-expect-error` | Type safety           |
| Catch blocks vazios `catch(e) {}`          | Error handling        |
| Commit de arquivos `.env`                  | Segurança             |
| Modificação de migrations existentes       | Integridade do schema |

### Gotchas

- **Bloom Filter**: DEVE ser reinicializado em cada deploy
- **Parser Python**: Requer pyais 2.x instalado (não 1.x)
- **Partições mensais**: Criar partições em `ais_messages` antes do início do mês
- **WebSocket**: Requer Reverb configurado e rodando
- **LLM Minimax**: Tem rate limit - verificar quotas antes de escalar

---

## 1. Introduction

### 1.1 Purpose

Este documento serve como **guia de navegação** para agentes AI (incluindo LLMs, assistentes de código, e sistemas de automação) que precisam entender, modificar ou estender o sistema AIS Real-Time Processing.

O sistema AIS é complexo, com múltiplas camadas de processamento em tempo real, integração PHP/Python, e infraestrutura distribuída. Este documento fornece:

- **Mapa de dependências**: Como cada componente se relaciona
- **Padrões de código**: Convenções seguidas no projeto
- **Contexto de domínio**: Conhecimento sobre AIS/NMEA
- **Comandos úteis**: Busca, navegação e debugging

### 1.2 How to Use This Guide

**Para novos agentes**:

1. Leia a **Visão Geral** (seção 2) para entender a arquitetura
2. Consulte o **Mapa de Navegação** (seção 3) para encontrar arquivos
3. Use as **Referências Cruzadas** (seção 4) para entender dependências
4. Siga os **Padrões de Projeto** (seção 5) para contribuições consistentes
5. Use os **Comandos de Busca** (seção 6) para investigação

**Para tarefas específicas**:

- **Novo recurso**: SPEC-00 → SPEC correspondente → CODE-STYLE → TASKS
- **Correção de bug**: SPEC relevante → testes relacionados → implementação
- **Documentação**: Esta base → SPECs → comentários no código

---

## 2. System Overview

### 2.1 What is AIS?

**AIS (Automatic Identification System)** é um sistema de rastreamento de embarcações usado worldwide em navegação marítima. O sistema AIS transmite continuamente informações sobre:

- **Identificação**: MMSI, nome, IMO, callsign
- **Posição**: Latitude, longitude (GPS)
- **Navegação**: Velocidade, rumo, status
- **Dimensões**: Comprimento, largura, deslocamento
- **Viagem**: Destino, ETA, tipo de carga

**Formato de dados**: Mensagens são transmitidas como sentenças **NMEA 0183** no formato AIVDM/AIVDO.

### 2.2 Sistema AIS Real-Time Processing

```
┌─────────────────────────────────────────────────────────────────────────────┐
│                          SISTEMA AIS                                         │
│                                                                              │
│  ┌─────────────┐    ┌─────────────┐    ┌─────────────┐    ┌─────────────┐ │
│  │   Antenas   │───▶│  Receiver   │───▶│  Dedup 3L  │───▶│   Parser    │ │
│  │  (TCP/UDP) │    │  Service    │    │  (Redis)   │    │  (Python)   │ │
│  └─────────────┘    └─────────────┘    └─────────────┘    └─────────────┘ │
│         │                  │                  │                  │         │
│         ▼                  ▼                  ▼                  ▼         │
│  ┌─────────────────────────────────────────────────────────────────────┐ │
│  │                      Message Buffer (50 msgs / 2s)                   │ │
│  └─────────────────────────────────────────────────────────────────────┘ │
│                                    │                                        │
│                                    ▼                                        │
│  ┌─────────────────────────────────────────────────────────────────────┐ │
│  │                      PostgreSQL (Batch Insert)                        │ │
│  └─────────────────────────────────────────────────────────────────────┘ │
│                                    │                                        │
│                    ┌───────────────┼───────────────┐                      │
│                    ▼               ▼               ▼                      │
│  ┌──────────┐  ┌──────────┐  ┌──────────┐                               │
│  │   API    │  │Analysis │  │ WebSocket│                               │
│  │  REST    │  │  (LLM)  │  │ Events   │                               │
│  └──────────┘  └──────────┘  └──────────┘                               │
│                                                                              │
└─────────────────────────────────────────────────────────────────────────────┘
```

### 2.3 Fluxo de Dados

```nohighlight
1. Antena TCP/UDP → Receiver Service (Socket connection)
2. Receiver → Deduplication (Redis SET NX → Bloom Filter → DB)
3. Deduplication → Parser (Python subprocess via JSON IPC)
4. Parser → Message Buffer (50 msgs ou 2 segundos)
5. Buffer → PostgreSQL (Batch INSERT ON CONFLICT DO NOTHING)
6. PostgreSQL → API REST / WebSocket / Analysis Trigger
7. Analysis Trigger → LLM (Minimax.io) → Events Generation
```

### 2.4 Stack Tecnológico

| Camada      | Tecnologia      | Versão | Propósito                        |
| ----------- | --------------- | ------ | -------------------------------- |
| Backend     | Laravel         | 11.x   | Framework PHP                    |
| PHP         | PHP             | 8.2+   | Linguagem principal              |
| Database    | PostgreSQL      | 15+    | Dados + Particionamento temporal |
| Cache/Queue | Redis + ReBloom | 7.x    | Deduplicação + Bloom Filter      |
| Parser      | pyais           | 2.x    | Decodificação AIS (Python)       |
| LLM         | Minimax.io      | API v1 | Análise de tráfego marítimo      |
| WebSocket   | Laravel Reverb  | 1.x    | Eventos em tempo real            |
| Queue       | Laravel Horizon | 5.x    | Workers + Monitoramento          |

---

## 3. Navigation Map

### 3.1 Project Structure

```
ais-system/
├── app/
│   ├── Console/
│   │   └── Commands/
│   │       └── AISListenCommand.php     # Receiver CLI
│   │
│   ├── Services/
│   │   ├── AIS/
│   │   │   ├── DeduplicationService.php # 3-layer dedup
│   │   │   ├── ParserService.php        # PHP-Python bridge
│   │   │   ├── ReceiverService.php      # Socket client
│   │   │   ├── MessageBufferService.php # Batch processing
│   │   │   └── AnalysisTriggerService.php
│   │   │
│   │   └── AI/
│   │       └── MinimaxService.php       # LLM integration
│   │
│   ├── Models/
│   │   ├── AISMessage.php               # Mensagens recebidas
│   │   ├── Vessel.php                   # Cache de navios
│   │   ├── AnalysisSummary.php          # Resultados LLM
│   │   └── Antenna.php                  # Configuração antenas
│   │
│   ├── Jobs/
│   │   └── AIS/
│   │       ├── ProcessMessageBatch.php
│   │       └── RunAnalysis.php
│   │
│   ├── Events/
│   │   └── AIS/
│   │       ├── MessageReceived.php
│   │       └── AnalysisCompleted.php
│   │
│   └── Http/
│       └── Controllers/
│           └── API/
│               └── AIS/
│                   ├── MessageController.php
│                   ├── VesselController.php
│                   ├── AnalysisController.php
│                   └── AntennaController.php
│
├── python/
│   └── ais_parser.py                   # Parser pyais
│
├── config/
│   └── ais.php                         # Configurações AIS
│
├── database/
│   └── migrations/
│       ├── create_ais_messages_table.php
│       ├── create_vessels_table.php
│       ├── create_analysis_summaries_table.php
│       ├── create_antennas_table.php
│       └── create_system_config_table.php
│
├── routes/
│   └── api.php                         # Rotas REST API
│
├── tests/
│   ├── Unit/
│   │   └── Services/
│   │       └── AIS/
│   │           ├── DeduplicationServiceTest.php
│   │           ├── ParserServiceTest.php
│   │           └── ...
│   │
│   └── Feature/
│       └── API/
│           ├── MessagesEndpointTest.php
│           └── ...
│
└── .docs/
    ├── SPEC-00: AIS Real-Time Processing System.md
    ├── SPEC-01: Database Schema & Migrations.md
    ├── SPEC-02: Deduplication Service.md
    ├── SPEC-03: Parser Service (PHP-Python Bridge).md
    ├── SPEC-04: Receiver & Message Buffer.md
    ├── SPEC-05: Analysis Engine & LLM Integration.md
    ├── SPEC-06: API Endpoints & WebSocket Events.md
    ├── AGENTS.md                            # <- Você está aqui
    ├── CODE-STYLE.md                        # Padrões de código
    └── TASKS.md                             # Roadmap de tarefas
```

### 3.2 Quick File Lookup

| O que você precisa           | Arquivo                                                       | SPEC    |
| ---------------------------- | ------------------------------------------------------------- | ------- |
| Entender a arquitetura geral | `SPEC-00`                                                     | SPEC-00 |
| Criar migração de banco      | `.docs/SPEC-01`                                               | SPEC-01 |
| Modificar deduplicação       | `app/Services/AIS/DeduplicationService.php`                   | SPEC-02 |
| Modificar parser             | `app/Services/AIS/ParserService.php` + `python/ais_parser.py` | SPEC-03 |
| Modificar receiver           | `app/Console/Commands/AISListenCommand.php`                   | SPEC-04 |
| Modificar análise LLM        | `app/Services/AIS/AnalysisService.php`                        | SPEC-05 |
| Modificar API                | `app/Http/Controllers/API/AIS/`                               | SPEC-06 |
| Ver padrões de código        | `CODE-STYLE.md`                                               | -       |
| Ver tarefas pendentes        | `TASKS.md`                                                    | -       |

---

## 4. Cross-References

### 4.1 Dependências entre Componentes

```
Receiver Command (AISListenCommand)
    │
    ├── Depends on: ReceiverService
    ├── Depends on: DeduplicationService
    ├── Depends on: ParserService
    ├── Depends on: MessageBufferService
    ├── Depends on: AnalysisTriggerService
    └── Uses: Antenna Model (database)

MessageBufferService
    │
    ├── Uses: DB connection 'ais'
    ├── Triggers: MessageBatchInserted event
    └── Calls: AnalysisTriggerService.onMessage()

DeduplicationService
    │
    ├── Uses: Redis (SET NX + Bloom Filter)
    └── Uses: PostgreSQL (final dedup via UPSERT)

ParserService
    │
    ├── Spawns: Python subprocesses (ais_parser.py)
    └── Communicates: JSON over STDIN/STDOUT

AnalysisService
    │
    ├── Uses: AISMessage (database query)
    ├── Uses: Vessel (cache)
    ├── Calls: MinimaxService.analisar()
    └── Creates: AnalysisSummary (persistence)

MinimaxService
    │
    ├── Calls: Minimax.io API (HTTP)
    └── Returns: Structured JSON response

MessageController
    │
    ├── Uses: AISMessage model
    └── Returns: MessageResource (DTO)

VesselController
    │
    ├── Uses: Vessel model
    └── Returns: VesselResource (DTO)
```

### 4.2 Dados por Tipo de Mensagem AIS

| Tipo | Nome                                | Campos Principais                        | Uso                       |
| ---- | ----------------------------------- | ---------------------------------------- | ------------------------- |
| 1    | Position Report Class A             | lat, lon, speed, course, heading, status | Navegação em tempo real   |
| 2    | Position Report Class A (Scheduled) | Mesmo que tipo 1                         | Navegação em tempo real   |
| 3    | Position Report Class A (Assigned)  | Mesmo que tipo 1                         | Navegação em tempo real   |
| 5    | Static and Voyage Data              | name, imo, callsign, destination, eta    | Cache de navio            |
| 18   | Position Report Class B             | lat, lon, speed, course                  | Navegação (Classe B)      |
| 19   | Extended Class B Position           | lat, lon, name, dims                     | Navegação (Classe B)      |
| 24   | Class B Static Data                 | name, shiptype, callsign                 | Cache de navio (Classe B) |

### 4.3 Tabelas do Banco de Dados

| Tabela               | Propósito                 | Particionamento       | Índices Principais       |
| -------------------- | ------------------------- | --------------------- | ------------------------ |
| `ais_messages`       | Mensagens brutas + parsed | Por mês (received_at) | mmsi, type, received_at  |
| `vessels`            | Cache de dados de navios  | -                     | mmsi (UNIQUE), name      |
| `analysis_summaries` | Resultados LLM            | -                     | generated_at, risk_level |
| `antennas`           | Configuração de antenas   | -                     | status, is_active        |
| `system_config`      | Configurações runtime     | -                     | key (UNIQUE)             |

---

## 5. Project Patterns

### 5.1 Service Pattern

**Estrutura padrão de serviço**:

```php
<?php

namespace App\Services\AIS;

use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Log;

/**
 * Descrição do serviço.
 *
 * @package App\Services\AIS
 */
class NomeService implements NomeServiceInterface
{
    // Constantes para valores mágicos
    private const PREFIXO = 'ais:prefixo:';
    private const TTL = 300;

    // Dependências via construtor
    public function __construct(
        protected \Illuminate\Support\Facades\Redis $redis,
        protected \Psr\Log\LoggerInterface $logger
    ) {}

    /**
     * Documentação PHPDoc completa.
     */
    public function metodoPrincipal(): retorno
    {
        // Implementação com comentários em pt-BR para CC > 2
    }

    /**
     * Métodos privados com documentação mínima.
     */
    private function metodoAuxiliar(): retorno
    {
        // Implementação
    }
}
```

### 5.2 Model Pattern

```php
<?php

namespace App\Models;

use App\Models\Concerns\UsesAisConnection;

/**
 * Modelo AIS com conexão dedicada.
 *
 * @package App\Models
 */
class NomeModel extends Model
{
    use UsesAisConnection;

    protected $connection = 'ais';

    protected $fillable = [];

    protected $casts = [];

    // Relacionamentos
    public function relacao(): BelongsTo
    {
        return $this->belongsTo(OutroModel::class);
    }
}
```

### 5.3 Controller Pattern

```php
<?php

namespace App\Http\Controllers\API\AIS;

use App\Http\Controllers\Controller;
use App\Http\Resources\AIS\NomeResource;
use Illuminate\Http\Request;

/**
 * Controller REST para recursos AIS.
 *
 * @package App\Http\Controllers\API\AIS
 */
class NomeController extends Controller
{
    /**
     * Lista recursos com filtros e paginação.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([/* regras */]);

        $query = Modelo::query();

        // Aplicar filtros...

        $recursos = $query->paginate(50);

        return NomeResource::collection($recursos);
    }

    /**
     * Exibe recurso específico.
     */
    public function show(string $id): NomeResource
    {
        $recurso = Modelo::findOrFail($id);

        return new NomeResource($recurso);
    }
}
```

### 5.4 Command Pattern

```php
<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Comando CLI para operação do receiver.
 *
 * @package App\Console\Commands
 */
class AISListenCommand extends Command
{
    protected $signature = 'ais:listen {--opcao=}';

    protected $description = 'Descrição do comando';

    public function handle(): int
    {
        // Inicialização
        $this->carregarConfiguracao();

        // Loop principal
        while ($this->shouldRun) {
            $this->processar();
        }

        // Cleanup
        $this->shutdown();

        return 0;
    }
}
```

---

## 6. Search Commands

### 6.1 Grep Patterns

| O que buscar                  | Comando                                | Exemplo                     |
| ----------------------------- | -------------------------------------- | --------------------------- |
| Classe `DeduplicationService` | `grep -r "class DeduplicationService"` | Encontrar implementação     |
| Método `gerarHash`            | `grep -r "function gerarHash"`         | Encontrar método específico |
| Uso de Redis                  | `grep -r "Redis::"`                    | Identificar operações Redis |
| Constante `AIS_DEDUP`         | `grep -r "AIS_DEDUP"`                  | Encontrar configurações     |
| Filtro por MMSI               | `grep -r "where.*mmsi"`                | Query patterns              |

### 6.2 File Patterns

| O que buscar          | Comando                                 | Exemplo               |
| --------------------- | --------------------------------------- | --------------------- |
| Todos os serviços AIS | `glob("app/Services/AIS/*.php")`        | Listar serviços       |
| Todas as migrations   | `glob("database/migrations/*.php")`     | Listar migrations     |
| Todos os controllers  | `glob("app/Http/Controllers/**/*.php")` | Listar controllers    |
| Todos os testes       | `glob("tests/**/*.php")`                | Listar testes         |
| Arquivos Python       | `glob("python/*.py")`                   | Listar scripts Python |

### 6.3 LSP Navigation

| Ação                  | Comando               | Descrição                  |
| --------------------- | --------------------- | -------------------------- |
| Ir para definição     | `lsp_goto_definition` | Navegar para implementação |
| Encontrar referências | `lsp_find_references` | Ver onde algo é usado      |
| Listar símbolos       | `lsp_symbols`         | Ver todos os símbolos      |
| Renomear símbolo      | `lsp_rename`          | Refatoração segura         |

### 6.4 AST Patterns

| O que buscar               | Pattern                              | Uso                |
| -------------------------- | ------------------------------------ | ------------------ |
| Todas as classes `Service` | `class $NAME`                        | Encontrar serviços |
| Todos os `use Redis`       | `use $PATH\Redis`                    | Ver imports        |
| Todos os `public function` | `public function $NAME($$$) { $$$ }` | Listar métodos     |

---

## 7. Domain Knowledge

### 7.1 NMEA 0183 Basics

**Formato de sentença NMEA**:

```
!AIVDM,1,1,,A,13HOI:0P0000VOHLCnHQKwvL05Ip,0*44
│     │ │  │ │ │                              │
│     │ │  │ │ │                              └── Checksum (hex)
│     │ │  │ │ └── Payload (armor-encoded)
│     │ │  │ └─── Talker ID (A = AIS)
│     │ │  └──── Sentence count (1 of 1)
│     │ └─────── Message type (VDM = AIS Data)
│     └───────── Start (A = AIVDM, B = AIVDO)
```

**Tag Blocks** (metadata opcional):

```
\s:2573135,c:1671620143*0B\!AIVDM,1,1,,A,13HOI...
│   │          │          │
│   │          │          └── Sentence checksum
│   │          └───────────── Unix timestamp (milliseconds)
│   └─────────────────────── Source ID
```

### 7.2 AIS Message Types

| Range | Purpose                      |
| ----- | ---------------------------- |
| 1-3   | Position Report (Class A)    |
| 4-5   | Base Station Reports         |
| 6-8   | Binary Broadcast Messages    |
| 9     | SAR Aircraft Position Report |
| 10-13 | UTC/Date Inquiry             |
| 14    | Safety-Related Broadcast     |
| 15-16 | Interrogation                |
| 17    | DGNSS Broadcast              |
| 18    | Position Report (Class B)    |
| 19    | Extended Class B Position    |
| 20-21 | Data Link Management         |
| 22    | Channel Management           |
| 23    | Group Assignment             |
| 24    | Class B Static Data          |
| 25-27 | Single Slot Binary Messages  |

### 7.3 Navigation Status Codes

| Code | Status                     | Description                 |
| ---- | -------------------------- | --------------------------- |
| 0    | Underway using engine      | Em navegação propulsion own |
| 1    | At anchor                  | Ancorado                    |
| 2    | Not under command          | Sem governo                 |
| 3    | Restricted maneuverability | Manobrabilidade restrita    |
| 4    | Constrained by draught     | Restringido pelo calado     |
| 5    | Moored                     | Atracado                    |
| 6    | Aground                    | Encalhado                   |
| 7    | Fishing                    | Pescando                    |
| 8    | Underway sailing           | Em navegação à vela         |
| 15   | Not defined                | Não definido                |

### 7.4 Porto de Santos Context

**Coordenadas importantes**:

- **Canal de Santos**: -24.0050 a -23.9850 latitude
- **Área de fundeio**: -24.0200, -46.3100 (centro)
- **Porto de Santos**: Maior porto da América Latina

**Padrões de tráfego**:

- Navios de contêineres (8-24K TEUs)
- Graneleiros (Capesize, Panamax)
- Petroleiros (Aframax, Suezmax)
- Cruzeiros e Ro-Ro

---

## 8. Common Tasks

### 8.1 Adding a New Message Type

**Se você precisa adicionar suporte a um novo tipo de mensagem AIS**:

1. Leia `SPEC-03` para entender o parser Python
2. Modifique `python/ais_parser.py` para decodificar o tipo
3. Atualize `app/Services/AIS/ParserService.php` para processar
4. Adicione campos ao modelo `AISMessage.php` se necessário
5. Crie migração para novos campos (`SPEC-01`)
6. Adicione testes unitários
7. Atualize API Resources (`SPEC-06`) se exposto

### 8.2 Modifying Deduplication

**Se você precisa alterar a deduplicação**:

1. Leia `SPEC-02` para entender a estratégia 3-camadas
2. Modifique `app/Services/AIS/DeduplicationService.php`
3. Atualize configuração em `config/ais.php`
4. Teste com mensagens duplicadas
5. Verifique impacto no Bloom Filter
6. Atualize métricas se necessário

### 8.3 Adding a New API Endpoint

**Se você precisa adicionar endpoint à API**:

1. Leia `SPEC-06` para entender padrões REST
2. Crie ou modifique Controller em `app/Http/Controllers/API/AIS/`
3. Crie ou modifique Resource em `app/Http/Resources/AIS/`
4. Adicione rota em `routes/api.php`
5. Adicione testes de integração
6. Documente no OpenAPI (se aplicável)

### 8.4 Triggering Analysis Manualmente

**Se você precisa forçar análise LLM**:

1. Use `AnalysisTriggerService::forcarGatilho()`
2. Ou chame job: `RunAnalysis::dispatch('manual')`
3. Verifique resultado em `analysis_summaries` table
4. Ouça evento WebSocket: `AnalysisCompleted`

---

## 9. Troubleshooting

### 9.1 Common Issues

| Problema                   | Causa Possível                | Solução                                                |
| -------------------------- | ----------------------------- | ------------------------------------------------------ |
| Mensagens duplicadas no DB | Bloom Filter não inicializado | Chamar `DeduplicationService::initializeBloomFilter()` |
| Parser timeout             | Python subprocess travado     | Verificar se `ais_parser.py` está rodando              |
| API lenta                  | Falta índice no banco         | Verificar `SPEC-01` para índices                       |
| WebSocket não conecta      | Autenticação                  | Verificar Sanctum tokens                               |
| LLM retorna erro           | API key inválida              | Verificar `.env`                                       |

### 9.2 Debug Commands

```bash
# Verificar logs do receiver
tail -f storage/logs/laravel.log | grep "AIS"

# Verificar Redis keys
redis-cli keys "ais:*"

# Verificar status do Bloom Filter
redis-cli BF.INFO ais:bloom:messages

# Verificar jobs na fila
php artisan queue:work --queue=ais-analysis --once

# Verificar conexões ativas
php artisan ais:status
```

---

## 10. References

### 10.1 Related Documents

| Document        | Purpose                      |
| --------------- | ---------------------------- |
| `SPEC-00`       | Arquitetura geral do sistema |
| `SPEC-01`       | Schema do banco de dados     |
| `SPEC-02`       | Serviço de deduplicação      |
| `SPEC-03`       | Parser PHP-Python            |
| `SPEC-04`       | Receiver e buffer            |
| `SPEC-05`       | Análise LLM                  |
| `SPEC-06`       | API REST e WebSocket         |
| `CODE-STYLE.md` | Padrões de código            |
| `TASKS.md`      | Roadmap de implementação     |

### 10.2 External References

- [NMEA 0183 Standard](https://www.nmea.org/)
- [AIS Technical Documentation](https://gpsd.gitlab.io/gpsd/AIVDM.html)
- [pyais Library](https://github.com/M0r13n/pyais)
- [Laravel Documentation](https://laravel.com/docs/)
- [Minimax API](https://api.minimax.io/)
- [PostgreSQL Documentation](https://www.postgresql.org/docs/)
- [Redis Documentation](https://redis.io/documentation)

---

## 11. Agent Skills

Este projeto utiliza o sistema de **Agent Skills** para fornecer contexto especializado aos agentes AI.

### 11.1 Skills Disponíveis

As skills estão localizadas em `.claude/skills/` e são carregadas automaticamente quando relevantes:

| Skill               | Descrição                         | Quando Usar                   |
| ------------------- | --------------------------------- | ----------------------------- |
| `ais-php-laravel`   | Convenções PHP/Laravel            | Criar/modificar código PHP    |
| `ais-database`      | Schema PostgreSQL e migrations    | Trabalhar com banco de dados  |
| `ais-parser-python` | Parser AIS PHP-Python bridge      | Decodificação NMEA/AIS        |
| `ais-deduplication` | Sistema de deduplicação 3-camadas | Redis, Bloom Filter, dedup    |
| `ais-api-rest`      | API REST e WebSocket              | Endpoints, Resources, eventos |
| `ais-analysis-llm`  | Integração com LLM Minimax        | Análise de tráfego marítimo   |

### 11.2 Estrutura de Skills

```
.claude/
└── skills/
    ├── ais-php-laravel/
    │   └── SKILL.md           # Convenções PHP/Laravel
    ├── ais-database/
    │   └── SKILL.md           # Schema e migrations
    ├── ais-parser-python/
    │   └── SKILL.md           # Parser AIS
    ├── ais-deduplication/
    │   └── SKILL.md           # Deduplicação 3-camadas
    ├── ais-api-rest/
    │   └── SKILL.md           # API REST e WebSocket
    └── ais-analysis-llm/
        └── SKILL.md           # LLM Minimax integration
```

### 11.3 Como as Skills Funcionam

1. **Carregamento automático**: O agente lê as descrições das skills e as carrega quando relevantes para a tarefa atual.

2. **Invocação direta**: Você pode invocar uma skill diretamente com `/skill-name`:

   ```
   /ais-database
   /ais-php-laravel
   ```

3. **Frontmatter**: Cada SKILL.md possui metadados YAML no topo:
   ```yaml
   ---
   name: ais-php-laravel
   description: Convenções PHP/Laravel para o sistema AIS...
   ---
   ```

### 11.4 Referências sobre Skills

- [Claude Code Skills Documentation](https://code.claude.com/docs/en/skills)
- [Agent Skills Specification](https://agentskills.io)
- [Anthropic Skills Repository](https://github.com/anthropics/skills)
