#!/usr/bin/env python3
"""
AIS Parser Bridge - PHP/Python IPC via JSON over STDIN/STDOUT

Bridge de comunicacao entre PHP (Laravel) e Python (pyais) para decodificacao
de mensagens AIS/NMEA em tempo real.

Protocolo:
    - Le comandos JSON de STDIN (um por linha)
    - Escreve respostas JSON em STDOUT (um por linha)
    - Comandos suportados: parse, batch, health, shutdown

Uso:
    python3 ais_parser.py

Dependencias:
    - pyais >= 2.0.0
"""

import sys
import json
import signal
import time
import os
from datetime import datetime
from typing import Dict, Any, Optional, List, Union

try:
    from pyais import decode
    from pyais.exceptions import (
        InvalidNMEAMessageException,
        MissingMultiSentenceMessage,
        TooManyMessagesException,
        UnknownMessageException,
    )
    PYAIS_AVAILABLE = True
except ImportError:
    PYAIS_AVAILABLE = False


class AISParser:
    """
    Parser de mensagens AIS usando pyais com protocolo JSON IPC.
    
    Gerencia o ciclo de vida do processo worker, incluindo
    sinais de terminacao e estatisticas de processamento.
    """

    # Codigos de erro padronizados
    ERROR_CODES = {
        'INVALID_NMEA': 'Mensagem NMEA invalida ou malformada',
        'CHECKSUM_ERROR': 'Checksum da mensagem nao confere',
        'PARSE_ERROR': 'Erro ao decodificar payload AIS',
        'UNKNOWN_MSG_TYPE': 'Tipo de mensagem AIS nao reconhecido',
        'MULTI_SENTENCE_INCOMPLETE': 'Mensagem multi-sentenca incompleta',
        'JSON_ERROR': 'Erro ao processar JSON de entrada',
        'UNKNOWN_COMMAND': 'Comando IPC nao reconhecido',
        'INTERNAL_ERROR': 'Erro interno do parser',
        'PYAIS_NOT_INSTALLED': 'Biblioteca pyais nao instalada',
    }

    def __init__(self):
        """Inicializa o parser com estado e handlers de sinais."""
        self.running = True
        self.start_time = time.time()
        self.messages_processed = 0
        self.messages_failed = 0
        
        # Registra handlers para sinais de terminacao
        signal.signal(signal.SIGTERM, self._handle_signal)
        signal.signal(signal.SIGINT, self._handle_signal)
    
    def _handle_signal(self, signum: int, frame) -> None:
        """
        Handler para sinais SIGTERM e SIGINT.
        
        Define flag para encerramento gracioso do loop principal.
        """
        self.running = False
    
    def _serialize_value(self, value: Any) -> Any:
        """
        Serializa valores para JSON, tratando tipos especiais.
        
        Converte enums, datetimes e outros tipos nao-serializaveis
        para representacoes JSON-compativeis.
        """
        # Enum -> valor numerico ou string
        if hasattr(value, 'value'):
            return value.value
        
        # datetime -> ISO 8601 string
        if isinstance(value, datetime):
            return value.isoformat()
        
        # bytes -> hex string
        if isinstance(value, bytes):
            return value.hex()
        
        # dict -> recursivamente serializa valores
        if isinstance(value, dict):
            return {k: self._serialize_value(v) for k, v in value.items()}
        
        # list/tuple -> recursivamente serializa itens
        if isinstance(value, (list, tuple)):
            return [self._serialize_value(item) for item in value]
        
        return value
    
    def _extract_message_data(self, decoded: Any) -> Dict[str, Any]:
        """
        Extrai dados da mensagem decodificada pelo pyais.
        
        Normaliza a saida para garantir formato consistente
        independente do tipo de mensagem AIS.
        """
        # pyais >= 2.0 usa asdict() para converter para dicionario
        if hasattr(decoded, 'asdict'):
            data = decoded.asdict()
        elif hasattr(decoded, '__dict__'):
            data = {k: v for k, v in decoded.__dict__.items() 
                    if not k.startswith('_')}
        else:
            # Fallback para mensagens nao mapeadas
            data = {
                'msg_type': getattr(decoded, 'msg_type', None),
                'mmsi': str(getattr(decoded, 'mmsi', '')),
                'raw_decoded': str(decoded)
            }
        
        # Normaliza MMSI: sempre string de 9 digitos com zero-padding
        if 'mmsi' in data and data['mmsi'] is not None:
            data['mmsi'] = str(data['mmsi']).zfill(9)
        
        # Serializa todos os valores para JSON
        data = {k: self._serialize_value(v) for k, v in data.items()}
        
        return data
    
    def parse_single(self, raw_message: str) -> Dict[str, Any]:
        """
        Decodifica uma unica mensagem AIS/NMEA.
        
        Args:
            raw_message: Sentenca NMEA crua (ex: !AIVDM,1,1,,A,...)
            
        Returns:
            Dict com 'success' (bool) e 'data' (campos decodificados)
            ou 'error' e 'error_code' em caso de falha.
        """
        # Verifica se pyais esta disponivel
        if not PYAIS_AVAILABLE:
            return {
                'success': False,
                'error': 'pyais library not installed',
                'error_code': 'PYAIS_NOT_INSTALLED'
            }
        
        # Valida entrada
        if not raw_message or not isinstance(raw_message, str):
            return {
                'success': False,
                'error': 'Empty or invalid message',
                'error_code': 'INVALID_NMEA'
            }
        
        # Remove whitespace e valida formato basico
        raw_message = raw_message.strip()
        if not raw_message.startswith(('!', '$')):
            # Pode ser mensagem sem prefixo, tenta processar mesmo assim
            pass
        
        try:
            # Decodifica usando pyais
            decoded = decode(raw_message)
            
            # Extrai e normaliza dados
            data = self._extract_message_data(decoded)
            
            # Atualiza estatisticas
            self.messages_processed += 1
            
            return {'success': True, 'data': data}
            
        except InvalidNMEAMessageException as e:
            self.messages_failed += 1
            return {
                'success': False,
                'error': str(e),
                'error_code': 'INVALID_NMEA'
            }
        except MissingMultiSentenceMessage as e:
            self.messages_failed += 1
            return {
                'success': False,
                'error': str(e),
                'error_code': 'MULTI_SENTENCE_INCOMPLETE'
            }
        except UnknownMessageException as e:
            self.messages_failed += 1
            return {
                'success': False,
                'error': str(e),
                'error_code': 'UNKNOWN_MSG_TYPE'
            }
        except TooManyMessagesException as e:
            self.messages_failed += 1
            return {
                'success': False,
                'error': str(e),
                'error_code': 'PARSE_ERROR'
            }
        except Exception as e:
            self.messages_failed += 1
            return {
                'success': False,
                'error': str(e),
                'error_code': 'PARSE_ERROR'
            }
    
    def parse_batch(self, messages: List[Dict[str, Any]]) -> Dict[str, Any]:
        """
        Decodifica multiplas mensagens AIS em batch.
        
        Args:
            messages: Lista de dicts com 'id' e 'raw' para cada mensagem.
            
        Returns:
            Dict com resultados agregados e lista de resultados individuais.
        """
        results = []
        succeeded = 0
        failed = 0
        
        for msg in messages:
            msg_id = msg.get('id', 'unknown')
            raw = msg.get('raw', '')
            
            result = self.parse_single(raw)
            result['id'] = msg_id
            results.append(result)
            
            if result.get('success', False):
                succeeded += 1
            else:
                failed += 1
        
        return {
            'success': True,
            'data': {
                'results': results,
                'processed': len(messages),
                'succeeded': succeeded,
                'failed': failed
            }
        }
    
    def health_check(self) -> Dict[str, Any]:
        """
        Retorna status de saude do worker.
        
        Returns:
            Dict com metricas do worker: PID, uptime, mensagens processadas.
        """
        uptime = int(time.time() - self.start_time)
        
        return {
            'success': True,
            'data': {
                'status': 'healthy',
                'pid': os.getpid(),
                'uptime_seconds': uptime,
                'messages_processed': self.messages_processed,
                'messages_failed': self.messages_failed,
                'pyais_available': PYAIS_AVAILABLE,
            }
        }
    
    def handle_command(self, request: Dict[str, Any]) -> Dict[str, Any]:
        """
        Roteia comando IPC para handler apropriado.
        
        Args:
            request: Dict com 'id', 'command' e 'data'.
            
        Returns:
            Resposta do handler com 'id' do request incluido.
        """
        cmd = request.get('command', '')
        request_id = request.get('id', 'unknown')
        data = request.get('data', {})
        
        # Roteia para handler baseado no comando
        if cmd == 'parse':
            result = self.parse_single(data.get('raw', ''))
        elif cmd == 'batch':
            result = self.parse_batch(data.get('messages', []))
        elif cmd == 'health':
            result = self.health_check()
        elif cmd == 'shutdown':
            self.running = False
            result = {'success': True, 'data': {'status': 'shutting_down'}}
        else:
            result = {
                'success': False,
                'error': f'Unknown command: {cmd}',
                'error_code': 'UNKNOWN_COMMAND'
            }
        
        # Inclui ID do request na resposta para correlacao
        result['id'] = request_id
        return result
    
    def run(self) -> None:
        """
        Loop principal de processamento.
        
        Le comandos JSON de STDIN, processa e escreve respostas em STDOUT.
        Continua ate receber comando 'shutdown' ou sinal de terminacao.
        """
        # Desabilita buffering de saida para respostas imediatas
        if hasattr(sys.stdout, 'reconfigure'):
            sys.stdout.reconfigure(line_buffering=True)
        
        while self.running:
            try:
                # Le uma linha de STDIN (bloqueante)
                line = sys.stdin.readline()
                
                # EOF indica que o processo pai fechou o pipe
                if not line:
                    break
                
                line = line.strip()
                if not line:
                    continue
                
                # Parse do JSON de entrada
                try:
                    request = json.loads(line)
                except json.JSONDecodeError as e:
                    response = {
                        'id': 'unknown',
                        'success': False,
                        'error': f'Invalid JSON: {e}',
                        'error_code': 'JSON_ERROR'
                    }
                    print(json.dumps(response), flush=True)
                    continue
                
                # Processa comando e envia resposta
                response = self.handle_command(request)
                print(json.dumps(response), flush=True)
                
            except KeyboardInterrupt:
                # Ctrl+C - encerra graciosamente
                break
            except Exception as e:
                # Erro inesperado - loga e continua
                error_response = {
                    'id': 'unknown',
                    'success': False,
                    'error': f'Unexpected error: {e}',
                    'error_code': 'INTERNAL_ERROR'
                }
                print(json.dumps(error_response), flush=True)


def main():
    """Ponto de entrada do script."""
    parser = AISParser()
    parser.run()


if __name__ == '__main__':
    main()
