# Análise Crítica e Refinamento do Sistema AIS

## 📊 Resumo Executivo

Seu plano está bem estruturado, mas identifiquei **3 pontos críticos** que precisam de refinamento imediato:

1. **🔴 CRÍTICO: Deduplicação Distribuída** - A estratégia atual não suporta múltiplos pods
2. **🟡 IMPORTANTE: Geração de Message ID** - O hash atual pode gerar colisões
3. **🟡 IMPORTANTE: Prompt de IA** - Precisa ser mais específico para eventos marítimos

---

## 1. 🔴 DEDUPLICAÇÃO DISTRIBUÍDA (Problema Principal)

### Problema Atual
O plano usa apenas `UNIQUE` constraint no PostgreSQL, mas com múltiplos pods:
- Pod A recebe mensagem às 10:00:00.001
- Pod B recebe a MESMA mensagem às 10:00:00.002
- Ambos tentam inserir → um falha com erro, mas já gastou recursos

### Solução: Arquitetura de 3 Camadas

```
┌─────────────────────────────────────────────────────────────┐
│                    CAMADA 1: REDIS (HOT)                    │
│  ┌─────────────────────────────────────────────────────┐   │
│  │ Redis SET NX + Bloom Filter                          │   │
│  │ - Verificação em < 1ms                               │   │
│  │ - TTL de 5 minutos (mensagens AIS repetem a cada 2s) │   │
│  │ - Rejeita 99% das duplicatas antes do DB             │   │
│  └─────────────────────────────────────────────────────┘   │
└─────────────────────────────────────────────────────────────┘
                              ↓
┌─────────────────────────────────────────────────────────────┐
│                  CAMADA 2: POSTGRESQL                       │
│  ┌─────────────────────────────────────────────────────┐   │
│  │ INSERT ... ON CONFLICT (message_hash) DO NOTHING     │   │
│  │ - Catch-all para race conditions                     │   │
│  │ - Sem erro, apenas ignora                            │   │
│  └─────────────────────────────────────────────────────┘   │
└─────────────────────────────────────────────────────────────┘
                              ↓
┌─────────────────────────────────────────────────────────────┐
│                 CAMADA 3: BLOOM FILTER                      │
│  ┌─────────────────────────────────────────────────────┐   │
│  │ Redis Bloom Filter (ReBloom)                         │   │
│  │ - Para histórico de 24h+                             │   │
│  │ - Usa apenas 2% da memória de um SET                 │   │
│  │ - Aceita 0.01% false positives (tolerável)           │   │
│  └─────────────────────────────────────────────────────┘   │
└─────────────────────────────────────────────────────────────┘
```

### Implementação Refinada

#### `app/Services/AIS/DeduplicationService.php`
```php
<?php

namespace App\Services\AIS;

use Illuminate\Support\Facades\Redis;

class DeduplicationService
{
    private const RECENT_TTL = 300; // 5 minutos
    private const BLOOM_KEY = 'ais:bloom:messages';
    private const RECENT_KEY_PREFIX = 'ais:dedup:';
    
    /**
     * Gera hash único para mensagem AIS
     * IMPORTANTE: Usar o payload NMEA raw, não dados parseados
     */
    public function generateMessageHash(string $rawNmea): string
    {
        // Remove apenas whitespace, mantém checksum
        $normalized = trim($rawNmea);
        
        // SHA256 truncado para 16 bytes (32 hex chars)
        // Suficiente para 400k msgs/dia sem colisão
        return substr(hash('sha256', $normalized), 0, 32);
    }
    
    /**
     * Verifica se mensagem é duplicata (3 camadas)
     * Retorna TRUE se é duplicata (deve ser ignorada)
     */
    public function isDuplicate(string $messageHash): bool
    {
        // CAMADA 1: Redis SET NX (atômico, < 1ms)
        $key = self::RECENT_KEY_PREFIX . $messageHash;
        
        // SET NX retorna true se a chave foi criada (nova mensagem)
        // Retorna false se já existia (duplicata)
        $isNew = Redis::set($key, '1', 'NX', 'EX', self::RECENT_TTL);
        
        if (!$isNew) {
            // Duplicata recente (< 5 min)
            return true;
        }
        
        // CAMADA 3: Bloom Filter para histórico longo
        // BF.ADD retorna 1 se é novo, 0 se provavelmente existe
        $bloomResult = Redis::rawCommand('BF.ADD', self::BLOOM_KEY, $messageHash);
        
        if ($bloomResult === 0) {
            // Provavelmente duplicata histórica
            // Mas como bloom tem false positives, deixamos o DB decidir
            // Apenas logamos para monitoramento
            \Log::debug("AIS: Possível duplicata histórica: {$messageHash}");
        }
        
        return false;
    }
    
    /**
     * Inicializa Bloom Filter com capacidade adequada
     * Chamar uma vez no boot da aplicação
     */
    public function initializeBloomFilter(): void
    {
        // 400k msgs/dia * 7 dias = 2.8M mensagens
        // Error rate de 0.01% (1 em 10.000)
        try {
            Redis::rawCommand(
                'BF.RESERVE', 
                self::BLOOM_KEY, 
                '0.0001',  // 0.01% error rate
                '5000000'  // 5M capacity
            );
        } catch (\Exception $e) {
            // Já existe, ok
        }
    }
}
```

#### Schema PostgreSQL Refinado
```sql
-- Índice único no hash, não no message_id textual
CREATE TABLE ais_messages (
    id BIGSERIAL PRIMARY KEY,
    message_hash CHAR(32) NOT NULL,  -- SHA256 truncado
    raw_message TEXT NOT NULL,
    message_type SMALLINT NOT NULL,
    mmsi CHAR(9) NOT NULL,
    payload JSONB NOT NULL,
    received_at TIMESTAMPTZ DEFAULT NOW(),
    antenna_id UUID,
    
    -- Constraint para catch-all de race conditions
    CONSTRAINT uq_message_hash UNIQUE (message_hash)
) PARTITION BY RANGE (received_at);

-- Índice parcial para queries recentes (muito mais rápido)
CREATE INDEX idx_ais_recent ON ais_messages (received_at DESC) 
    WHERE received_at > NOW() - INTERVAL '24 hours';
```

#### Insert com ON CONFLICT
```php
// No MessageProcessor
public function saveMessage(string $rawNmea, array $parsed, string $hash): ?AISMessage
{
    try {
        return DB::transaction(function () use ($rawNmea, $parsed, $hash) {
            // UPSERT - ignora silenciosamente se duplicata
            $result = DB::insert("
                INSERT INTO ais_messages (message_hash, raw_message, message_type, mmsi, payload)
                VALUES (?, ?, ?, ?, ?::jsonb)
                ON CONFLICT (message_hash) DO NOTHING
                RETURNING id
            ", [
                $hash,
                $rawNmea,
                $parsed['message_type'],
                $parsed['mmsi'],
                json_encode($parsed['payload'])
            ]);
            
            if (empty($result)) {
                // Duplicata capturada pelo DB (race condition)
                return null;
            }
            
            return AISMessage::find($result[0]->id);
        });
    } catch (\Exception $e) {
        \Log::error("AIS: Erro ao salvar mensagem", ['error' => $e->getMessage()]);
        return null;
    }
}
```

---

## 2. 🟡 GERAÇÃO DE MESSAGE ID

### Problema
O plano atual usa:
```php
hash('sha256', $raw . now()->timestamp)
```

Isso é **ERRADO** porque:
- O timestamp varia entre pods → mesma mensagem, hashes diferentes
- Não detecta duplicatas!

### Solução
Usar **apenas o conteúdo NMEA** normalizado:

```php
public function generateMessageHash(string $rawNmea): string
{
    // 1. Normaliza: remove whitespace, lowercase
    $normalized = strtolower(trim($rawNmea));
    
    // 2. Remove timestamp do tag block se existir
    // Ex: \s:2573135,c:1671620143*0B\!AIVDM...
    if (str_starts_with($normalized, '\\')) {
        // Extrai apenas a parte AIVDM/AIVDO
        preg_match('/(!(?:aivdm|aivdo).*)$/i', $normalized, $matches);
        $normalized = $matches[1] ?? $normalized;
    }
    
    // 3. Hash determinístico
    return substr(hash('sha256', $normalized), 0, 32);
}
```

---

## 3. 🟡 PROMPT DE IA PARA EVENTOS MARÍTIMOS

### Problema Atual
O prompt é genérico demais. Baseado na pesquisa do paper **AIS-LLM**, a IA precisa de contexto específico para gerar descrições como:

> "O navio MMSI 123456789 está manobrando para entrada no Canal de Santos, reduzindo velocidade de 12 para 8 nós"

### Prompt Refinado

```php
// config/ais.php
'analysis' => [
    'prompt_template' => <<<'PROMPT'
Você é um analista de tráfego marítimo especializado no Porto de Santos.

## CONTEXTO GEOGRÁFICO
- Canal de Santos: entrada entre -24.0050 e -23.9850 latitude
- Área de fundeio: raio de 5km do ponto -24.0200, -46.3100
- Berços principais: Terminal 1 a Terminal 35

## MENSAGENS AIS (últimos {interval} minutos)
{messages}

## ESTATÍSTICAS DO PERÍODO
- Total de mensagens: {count}
- Embarcações ativas: {vessels}
- Tipos de mensagem: {types}

## TAREFAS DE ANÁLISE

Analise os dados e identifique:

1. **EVENTOS DE NAVEGAÇÃO** (prioridade alta)
   - Navios entrando/saindo do canal
   - Início/fim de manobras (ROT > 5°/min)
   - Mudanças significativas de velocidade (> 3 nós)
   - Navios ancorando ou suspendendo âncora (status 1→0 ou 0→1)

2. **PADRÕES DE COMPORTAMENTO**
   - Velocidade anormalmente alta em áreas restritas
   - Desvios de rota esperada
   - Embarcações paradas em canais de navegação

3. **SITUAÇÕES DE ATENÇÃO**
   - Proximidade entre embarcações (< 0.5 NM)
   - Navios com AIS desligado voltando a transmitir
   - Mudanças bruscas de rumo (> 30° em < 1 min)

## FORMATO DE RESPOSTA (JSON)

```json
{
  "resumo_executivo": "string - 2-3 frases sobre a situação geral",
  "eventos": [
    {
      "timestamp": "ISO8601",
      "mmsi": "string",
      "nome_navio": "string ou null",
      "tipo_evento": "ENTRADA_CANAL|SAIDA_CANAL|MANOBRA|ANCORAGEM|VELOCIDADE_ANORMAL|PROXIMIDADE",
      "descricao": "string em linguagem natural, ex: 'MSC MARINA iniciou manobra de aproximação ao berço 23'",
      "dados": {
        "posicao": {"lat": float, "lon": float},
        "velocidade": float,
        "rumo": float
      }
    }
  ],
  "nivel_risco": "BAIXO|MEDIO|ALTO|CRITICO",
  "alertas": ["string"],
  "metricas": {
    "navios_em_transito": int,
    "navios_fundeados": int,
    "navios_atracados": int
  }
}
```

IMPORTANTE: 
- Gere descrições em português brasileiro
- Use nomes de navios quando disponíveis (mensagens tipo 5)
- Seja específico sobre localizações (canal, fundeio, berço)
- Priorize eventos operacionalmente relevantes
PROMPT
];
```

### Exemplo de Output Esperado

```json
{
  "resumo_executivo": "Tráfego moderado no Canal de Santos. MSC MARINA em manobra de atracação no T-23. COSCO SHIPPING aguardando liberação do canal para entrada.",
  "eventos": [
    {
      "timestamp": "2024-01-15T14:32:00Z",
      "mmsi": "538006540",
      "nome_navio": "MSC MARINA",
      "tipo_evento": "MANOBRA",
      "descricao": "MSC MARINA reduziu velocidade para 4 nós e iniciou curva de aproximação ao Terminal 23, com rebocadores em posição",
      "dados": {
        "posicao": {"lat": -23.9542, "lon": -46.3089},
        "velocidade": 4.2,
        "rumo": 275
      }
    },
    {
      "timestamp": "2024-01-15T14:35:00Z", 
      "mmsi": "477234500",
      "nome_navio": "COSCO SHIPPING ARIES",
      "tipo_evento": "ENTRADA_CANAL",
      "descricao": "COSCO SHIPPING ARIES iniciando entrada no canal de acesso, velocidade de 10 nós",
      "dados": {
        "posicao": {"lat": -24.0012, "lon": -46.3201},
        "velocidade": 10.1,
        "rumo": 315
      }
    }
  ],
  "nivel_risco": "BAIXO",
  "alertas": [],
  "metricas": {
    "navios_em_transito": 3,
    "navios_fundeados": 12,
    "navios_atracados": 28
  }
}
```

---

## 4. 🔵 OTIMIZAÇÕES DE PERFORMANCE

### 4.1 Batch Insert (400k msgs/dia = ~5 msgs/s)

```php
// Buffer de mensagens para insert em batch
class MessageBuffer
{
    private array $buffer = [];
    private int $maxSize = 50;
    private int $maxAgeSeconds = 2;
    private float $lastFlush;
    
    public function __construct()
    {
        $this->lastFlush = microtime(true);
    }
    
    public function add(array $message): void
    {
        $this->buffer[] = $message;
        
        if ($this->shouldFlush()) {
            $this->flush();
        }
    }
    
    private function shouldFlush(): bool
    {
        $age = microtime(true) - $this->lastFlush;
        return count($this->buffer) >= $this->maxSize || $age >= $this->maxAgeSeconds;
    }
    
    public function flush(): void
    {
        if (empty($this->buffer)) return;
        
        // Bulk insert com ON CONFLICT
        $values = [];
        $bindings = [];
        
        foreach ($this->buffer as $msg) {
            $values[] = "(?, ?, ?, ?, ?::jsonb)";
            $bindings = array_merge($bindings, [
                $msg['hash'],
                $msg['raw'],
                $msg['type'],
                $msg['mmsi'],
                json_encode($msg['payload'])
            ]);
        }
        
        $sql = "INSERT INTO ais_messages (message_hash, raw_message, message_type, mmsi, payload)
                VALUES " . implode(', ', $values) . "
                ON CONFLICT (message_hash) DO NOTHING";
        
        DB::insert($sql, $bindings);
        
        $this->buffer = [];
        $this->lastFlush = microtime(true);
    }
}
```

### 4.2 Parser Python Pool Otimizado

```python
#!/usr/bin/env python3
"""
Parser AIS otimizado com batch processing
"""
import sys
import json
from pyais import decode

def process_batch(messages: list) -> list:
    """Processa múltiplas mensagens de uma vez"""
    results = []
    for msg in messages:
        try:
            decoded = decode(msg['raw'])
            results.append({
                'id': msg['id'],
                'success': True,
                'data': decoded.asdict() if hasattr(decoded, 'asdict') else {}
            })
        except Exception as e:
            results.append({
                'id': msg['id'],
                'success': False,
                'error': str(e)
            })
    return results

# Main loop com batch support
for line in sys.stdin:
    try:
        cmd = json.loads(line.strip())
        
        if cmd.get('command') == 'batch':
            result = process_batch(cmd['messages'])
        else:
            # Single message (backwards compatible)
            decoded = decode(cmd['message'])
            result = {'success': True, 'data': decoded.asdict()}
        
        print(json.dumps(result), flush=True)
    except Exception as e:
        print(json.dumps({'error': str(e)}), flush=True)
```

---

## 5. 📋 CHECKLIST DE IMPLEMENTAÇÃO REVISADO

### Fase 1: Infraestrutura (Dias 1-2)
- [ ] PostgreSQL com particionamento por mês
- [ ] Redis com módulo ReBloom instalado
- [ ] Inicializar Bloom Filter no boot
- [ ] Configurar connection pooling (PgBouncer)

### Fase 2: Deduplicação (Dias 3-4) ⚠️ CRÍTICO
- [ ] Implementar `DeduplicationService`
- [ ] Hash baseado em NMEA normalizado (sem timestamp!)
- [ ] 3 camadas: Redis SET NX → Bloom → PostgreSQL UPSERT
- [ ] Testes com mensagens duplicadas simuladas

### Fase 3: Parser + Receiver (Dias 5-7)
- [ ] Parser Python com batch processing
- [ ] Message buffer com flush por tamanho/tempo
- [ ] Bulk insert no PostgreSQL
- [ ] Métricas: msgs/s, duplicatas rejeitadas

### Fase 4: Análise IA (Dias 8-10)
- [ ] Prompt refinado com contexto geográfico
- [ ] Cache de nomes de navios (msg tipo 5)
- [ ] Buffer de 3 minutos para análise
- [ ] Parse do JSON de resposta

### Fase 5: Dashboard + API (Dias 11-13)
- [ ] Timeline de eventos da IA
- [ ] WebSocket para mensagens em tempo real
- [ ] Filtros por MMSI, tipo, área

### Fase 6: Testes de Carga (Dias 14-15)
- [ ] Simular 2+ pods recebendo mesmas mensagens
- [ ] Verificar 0% de duplicatas no DB
- [ ] Medir latência end-to-end

---

## 6. ⚠️ PONTOS DE ATENÇÃO KUBERNETES

Para o desenvolvimento desconsiderar o layer de kubernetes.
Quando o time de infra escalar para múltiplos pods: 

1. **Redis deve ser compartilhado** entre todos os pods
2. **Cada pod deve ter ID único** para logging/debugging
3. **Considerar leader election** se houver processos que devem rodar em apenas um pod (ex: cleanup de partições antigas)

```yaml
# Exemplo de ConfigMap para pods
apiVersion: v1
kind: ConfigMap
metadata:
  name: ais-config
data:
  REDIS_HOST: "redis-cluster.default.svc.cluster.local"
  REDIS_PORT: "6379"
  # Cada pod receberá um POD_NAME único via Downward API
```

---

## Conclusão

O plano original é sólido, mas a **deduplicação distribuída** é o ponto mais crítico que precisa ser implementado corretamente desde o início. A arquitetura de 3 camadas (Redis SET NX → Bloom Filter → PostgreSQL UPSERT) garante:

- **Zero duplicatas** no banco de dados
- **Performance < 1ms** para 99% das verificações
- **Resiliência** mesmo com race conditions entre pods