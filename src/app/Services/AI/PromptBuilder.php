<?php

declare(strict_types=1);

namespace App\Services\AI;

/**
 * Constrói prompts otimizados para análise de tráfego marítimo AIS
 * no contexto do Porto de Santos.
 *
 * Inclui contexto geográfico, terminais, áreas de manobra e
 * tipos de eventos relevantes para a operação portuária.
 */
class PromptBuilder
{
    private const PORTO_SANTOS_CONTEXT = <<<'CONTEXT'
# Contexto do Porto de Santos

## Localização Geográfica
- **Latitude**: -23.95° a -24.02°
- **Longitude**: -46.25° a -46.35°
- **Maior porto da América Latina**
- **Canal de navegação**: ~13km de extensão, profundidade de 15m

## Terminais Principais
1. **Terminal de Contêineres (TECON)**
   - Posição: -23.9650, -46.3000
   - Capacidade: 2.000.000 TEUs/ano

2. **Terminal de Granéis Sólidos (TGS)**
   - Posição: -23.9800, -46.2900
   - Exportação de açúcar, soja, fertilizantes

3. **Terminal de Álcool (TEA)**
   - Posição: -23.9550, -46.3100

4. **Terminal de Petroleiros (UTEST)**
   - Posição: -24.0050, -46.3200
   - Capacidade: 1.200.000 m³

5. **Terminal de Gás Natural (GNL)**
   - Posição: -24.0100, -46.3300

## Áreas Críticas
- **Canal de Santos**: -23.9950 a -24.0050, -46.2800 a -46.3200
- **Bacia de Evolução**: -23.9700, -46.3100
- **Área de Fundeio 1**: -24.0200, -46.3100
- **Área de Fundeio 2**: -24.0150, -46.2800
- **Acesso Norte**: -23.9500, -46.3400

## Limitações Operacionais
- **Calado máximo**: 14,5m (com maré)
- **Comprimento máximo**: 366m
- **Velocidade máxima no canal**: 12 nós
- **Restrições**: Navios > 280m只能在白天通行
CONTEXT;

    private const EVENT_TYPES = [
        'ENTRADA_CANAL'        => 'Navio entrando no canal de navegação principal',
        'SAIDA_CANAL'          => 'Navio saindo do canal de navegação principal',
        'MANOBRA_ANCORAGEM'    => 'Manobra de fundeio ou largada de âncora',
        'MANOBRA_ATRACACAO'    => 'Manobra de atracação em terminal',
        'MANOBRA_DESATRACACAO' => 'Manobra de desatracao de terminal',
        'PERIGO_COLISAO'       => 'Situação de risco de colisão detectada',
        'VELOCIDADE_ANORMAL'   => 'Velocidade fora dos parâmetros normais',
        'ROTA_ANORMAL'         => 'Rota divergente do padrão esperado',
        'CONGESTIONAMENTO'     => 'Múltiplos navios em área restrita',
        'OPERACAO_PERIGOSA'    => 'Manobra potencialmente perigosa',
    ];

    private const PLACEHOLDERS = [
        '{messages}'      => 'Lista formatada das mensagens AIS',
        '{interval}'      => 'Intervalo temporal da análise',
        '{message_count}' => 'Número total de mensagens',
        '{vessel_count}'  => 'Número de navios únicos',
        '{period_start}'  => 'Data/hora de início do período',
        '{period_end}'    => 'Data/hora de fim do período',
        '{message_types}' => 'Tipos de mensagens AIS incluídas',
    ];

    private const DEFAULT_MESSAGE_LIMIT = 100;

    private const DEFAULT_TIME_WINDOW_MINUTES = 30;

    private int $messageLimit;

    private int $timeWindowMinutes;

    /**
     * Construtor do builder de prompts.
     *
     * @param int $messageLimit      Limite de mensagens para o prompt (padrao: 100)
     * @param int $timeWindowMinutes Janela temporal para analise (padrao: 30 min)
     */
    public function __construct(
        int $messageLimit = self::DEFAULT_MESSAGE_LIMIT,
        int $timeWindowMinutes = self::DEFAULT_TIME_WINDOW_MINUTES,
    ) {
        $this->messageLimit = $messageLimit;
        $this->timeWindowMinutes = $timeWindowMinutes;
    }

    /**
     * Constrói prompt completo para análise de tráfego marítimo.
     *
     * @param array $context Dados de contexto: mensagens, período, navios
     *
     * @return string Prompt formatado para envio ao LLM
     */
    public function build(array $context): string
    {
        $messages = $this->formatMessages($context['messages'] ?? []);
        $period = $this->formatPeriod($context['period_start'] ?? null, $context['period_end'] ?? null);
        $vessels = $this->formatVessels($context['vessels'] ?? []);

        $messageCount = count($context['messages'] ?? []);
        $vesselCount = count($context['vessels'] ?? []);

        $messageTypes = $this->extractMessageTypes($context['messages'] ?? []);

        $prompt = <<<PROMPT
{$this->getSystemContext()}

## Período da Análise
{$period}

## Estatísticas
- **Total de mensagens**: {$messageCount}
- **Navios únicos**: {$vesselCount}
- **Limite de mensagens**: {$this->messageLimit}

## Tipos de Mensagens
{$messageTypes}

## Dados dos Navios Identificados
{$vessels}

## Mensagens AIS Relevantes
{$messages}

## Instruções para Análise

Analise o tráfego marítimo descrito acima e identifique:

1. **Eventos Significativos**: Classifique cada evento usando os tipos definidos:
   - ENTRADA_CANAL: Navio entrando no canal de navegação
   - SAIDA_CANAL: Navio saindo do canal de navegação
   - MANOBRA_ANCORAGEM: Manobra de fundeio
   - MANOBRA_ATRACACAO: Atracação em terminal
   - MANOBRA_DESATRACACAO: Desatracao de terminal
   - PERIGO_COLISAO: Risco de colisão
   - VELOCIDADE_ANORMAL: Velocidade fora do padrão
   - ROTA_ANORMAL: Rota divergente
   - CONGESTIONAMENTO: Acúmulo de navios
   - OPERACAO_PERIGOSA: Manobra arriscada

2. **Nível de Risco**: Avalie o nível geral de risco do tráfego:
   - BAIXO: Tráfego normal, sem incidentes
   - MEDIO: Alguns eventos atípicos, monitoramento recomendado
   - ALTO: Eventos significativos, atenção necessária
   - CRITICO: Situação de emergência ou risco iminente

3. **Resumo Executivo**: Forneça síntese em português claro (2-3 parágrafos)

4. **Eventos Detectados**: Liste cada evento com:
   - Tipo do evento
   - MMSI do navio
   - Horário aproximado
   - Descrição da situação
   - Nível de risco do evento

## Formato de Resposta
Retorne APENAS JSON válido (sem markdown wrapper):

```json
{
    "resumo_executivo": " texto descritivo em português ",
    "nivel_risco": "BAIXO | MEDIO | ALTO | CRITICO",
    "eventos": [
        {
            "tipo": "ENTRADA_CANAL",
            "mmsi": "123456789",
            "horario": "2024-01-15T14:30:00Z",
            "descricao": " descrição clara ",
            "nivel_risco_evento": "BAIXO | MEDIO | ALTO | CRITICO"
        }
    ],
    "metricas": {
        "total_eventos": 5,
        "eventos_criticos": 1,
        "navios_monitorados": 10
    },
    "recomendacoes": [
        " recomendação 1 ",
        " recomendação 2 "
    ]
}
```

GARANTA QUE A RESPOSTA SEJA JSON VÁLIDO E BEM FORMADO.
PROMPT;

        return $prompt;
    }

    /**
     * Retorna o contexto geográfico do Porto de Santos.
     */
    public function getPortoSantosContext(): string
    {
        return self::PORTO_SANTOS_CONTEXT;
    }

    /**
     * Retorna os tipos de eventos suportados.
     */
    public function getEventTypes(): array
    {
        return self::EVENT_TYPES;
    }

    /**
     * Formata lista de mensagens AIS para o prompt.
     */
    private function formatMessages(array $messages): string
    {
        $limitedMessages = array_slice($messages, 0, $this->messageLimit);

        if (empty($limitedMessages)) {
            return 'Nenhuma mensagem disponível para análise.';
        }

        $formatted = [];

        foreach ($limitedMessages as $msg) {
            $formatted[] = sprintf(
                '- MMSI: %s | Tipo: %d | Lat: %.4f | Lon: %.4f | Speed: %.1f | Course: %.1f | Status: %s | Horário: %s',
                $msg['mmsi'] ?? 'N/A',
                $msg['message_type'] ?? 0,
                $msg['latitude'] ?? 0,
                $msg['longitude'] ?? 0,
                $msg['speed'] ?? 0,
                $msg['course'] ?? 0,
                $this->formatNavigationStatus($msg['navigation_status'] ?? null),
                $msg['received_at'] ?? 'N/A',
            );
        }

        return implode("\n", $formatted);
    }

    /**
     * Formata informações dos navios.
     */
    private function formatVessels(array $vessels): string
    {
        if (empty($vessels)) {
            return 'Nenhuma informação adicional sobre navios.';
        }

        $formatted = [];

        foreach ($vessels as $vessel) {
            $formatted[] = sprintf(
                '- MMSI: %s | Nome: %s | Tipo: %s | IMO: %s | Dimensões: %sx%s',
                $vessel['mmsi'] ?? 'N/A',
                $vessel['name'] ?? 'Desconhecido',
                $vessel['vessel_type_name'] ?? 'N/A',
                $vessel['imo'] ?? 'N/A',
                $vessel['length'] ?? 'N/A',
                $vessel['width'] ?? 'N/A',
            );
        }

        return implode("\n", $formatted);
    }

    /**
     * Formata o período temporal da análise.
     */
    private function formatPeriod(?string $start, ?string $end): string
    {
        $startStr = $start ?? 'Não especificado';
        $endStr = $end ?? 'Não especificado';

        return "**Início**: {$startStr}\n**Fim**: {$endStr}";
    }

    /**
     * Extrai tipos de mensagens presentes no conjunto.
     */
    private function extractMessageTypes(array $messages): string
    {
        $types = [];

        foreach ($messages as $msg) {
            $type = $msg['message_type'] ?? 0;
            if ($type > 0 && ! isset($types[$type])) {
                $types[$type] = $this->getMessageTypeName($type);
            }
        }

        if (empty($types)) {
            return 'Nenhum tipo identificado';
        }

        $formatted = [];

        foreach ($types as $type => $name) {
            $formatted[] = "- Tipo {$type}: {$name}";
        }

        return implode("\n", $formatted);
    }

    /**
     * Retorna nome do tipo de mensagem AIS.
     */
    private function getMessageTypeName(int $type): string
    {
        $names = [
            1  => 'Position Report Class A',
            2  => 'Position Report Class A (Scheduled)',
            3  => 'Position Report Class A (Assigned)',
            4  => 'Base Station Report',
            5  => 'Static and Voyage Data',
            18 => 'Position Report Class B',
            19 => 'Extended Class B Position',
            24 => 'Class B Static Data',
        ];

        return $names[$type] ?? "Mensagem Tipo {$type}";
    }

    /**
     * Formata status de navegação.
     */
    private function formatNavigationStatus(?int $status): string
    {
        if ($status === null) {
            return 'N/A';
        }

        $names = [
            0 => 'Em navegação',
            1 => 'Ancorado',
            2 => 'Sem governo',
            3 => 'Manobrabilidade restrita',
            4 => 'Restringido pelo calado',
            5 => 'Atracado',
            6 => 'Encalhado',
            7 => 'Pescando',
            8 => 'Navegando à vela',
        ];

        return $names[$status] ?? "Status {$status}";
    }

    /**
     * Retorna contexto do sistema para o prompt.
     */
    private function getSystemContext(): string
    {
        return <<<CONTEXT
# Análise de Tráfego Marítimo - Porto de Santos

Você é um especialista em análise de tráfego marítimo do Porto de Santos.
Seu papel é analisar dados AIS e identificar eventos relevantes para
a operação portuária e segurança da navegação.

{$this->getPortoSantosContext()}

Considere as características operacionais do porto:
- Alto volume de navegação comercial
- Terminais especializados (contêineres, granéis, petróleo)
- Restrições de calado e comprimento
- Áreas críticas (canal, bacia de evolução, fundeadouros)
CONTEXT;
    }
}
