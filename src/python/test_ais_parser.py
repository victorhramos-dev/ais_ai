#!/usr/bin/env python3
"""
Testes unitarios para ais_parser.py

Execucao:
    cd src/python && python -m pytest test_ais_parser.py -v
    
Ou diretamente:
    cd src/python && python test_ais_parser.py
"""

import json
import unittest
from unittest.mock import patch, MagicMock
import sys
import os

# Adiciona diretorio do parser ao path
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))


class TestAISParserWithoutPyais(unittest.TestCase):
    """Testes que rodam mesmo sem pyais instalado."""
    
    def setUp(self):
        """Setup para cada teste."""
        # Importa o parser (pode ou nao ter pyais)
        from ais_parser import AISParser
        self.parser = AISParser()
    
    def test_health_check_returns_valid_structure(self):
        """Verifica estrutura da resposta de health check."""
        result = self.parser.health_check()
        
        self.assertTrue(result['success'])
        self.assertIn('data', result)
        self.assertIn('status', result['data'])
        self.assertIn('pid', result['data'])
        self.assertIn('uptime_seconds', result['data'])
        self.assertIn('messages_processed', result['data'])
        self.assertEqual(result['data']['status'], 'healthy')
    
    def test_handle_unknown_command(self):
        """Verifica tratamento de comando desconhecido."""
        request = {
            'id': 'test-123',
            'command': 'unknown_command',
            'data': {}
        }
        
        result = self.parser.handle_command(request)
        
        self.assertFalse(result['success'])
        self.assertEqual(result['id'], 'test-123')
        self.assertEqual(result['error_code'], 'UNKNOWN_COMMAND')
    
    def test_handle_shutdown_command(self):
        """Verifica comando de shutdown."""
        request = {
            'id': 'shutdown-1',
            'command': 'shutdown',
            'data': {}
        }
        
        # Parser deve estar rodando antes
        self.assertTrue(self.parser.running)
        
        result = self.parser.handle_command(request)
        
        self.assertTrue(result['success'])
        self.assertEqual(result['data']['status'], 'shutting_down')
        # Parser deve ter parado
        self.assertFalse(self.parser.running)
    
    def test_parse_batch_empty_list(self):
        """Verifica processamento de batch vazio."""
        result = self.parser.parse_batch([])
        
        self.assertTrue(result['success'])
        self.assertEqual(result['data']['processed'], 0)
        self.assertEqual(result['data']['succeeded'], 0)
        self.assertEqual(result['data']['failed'], 0)
    
    def test_parse_single_empty_message(self):
        """Verifica tratamento de mensagem vazia."""
        result = self.parser.parse_single('')
        
        self.assertFalse(result['success'])
        self.assertIn('error', result)
    
    def test_parse_single_none_message(self):
        """Verifica tratamento de mensagem None."""
        result = self.parser.parse_single(None)
        
        self.assertFalse(result['success'])
        self.assertEqual(result['error_code'], 'INVALID_NMEA')
    
    def test_serialize_value_handles_dict(self):
        """Verifica serializacao de dicionarios."""
        test_dict = {'key': 'value', 'nested': {'inner': 123}}
        result = self.parser._serialize_value(test_dict)
        
        self.assertEqual(result, test_dict)
    
    def test_serialize_value_handles_list(self):
        """Verifica serializacao de listas."""
        test_list = [1, 2, 'three', {'four': 4}]
        result = self.parser._serialize_value(test_list)
        
        self.assertEqual(result, test_list)
    
    def test_serialize_value_handles_bytes(self):
        """Verifica serializacao de bytes."""
        test_bytes = b'\x00\x01\x02'
        result = self.parser._serialize_value(test_bytes)
        
        self.assertEqual(result, '000102')
    
    def test_handle_command_includes_request_id(self):
        """Verifica que ID do request e incluido na resposta."""
        request = {
            'id': 'my-unique-id-123',
            'command': 'health',
            'data': {}
        }
        
        result = self.parser.handle_command(request)
        
        self.assertEqual(result['id'], 'my-unique-id-123')


class TestAISParserWithPyais(unittest.TestCase):
    """Testes que requerem pyais instalado."""
    
    @classmethod
    def setUpClass(cls):
        """Verifica se pyais esta disponivel."""
        try:
            import pyais
            cls.pyais_available = True
        except ImportError:
            cls.pyais_available = False
    
    def setUp(self):
        """Setup para cada teste."""
        if not self.pyais_available:
            self.skipTest("pyais not installed")
        
        from ais_parser import AISParser
        self.parser = AISParser()
    
    def test_parse_position_report_type_1(self):
        """Testa parsing de mensagem tipo 1 (Position Report Class A)."""
        raw = '!AIVDM,1,1,,A,13HOI:0P00`SstvFnFbeGH6L088h,0*44'
        
        result = self.parser.parse_single(raw)
        
        self.assertTrue(result['success'])
        self.assertIn('data', result)
        self.assertEqual(result['data']['msg_type'], 1)
        self.assertIn('mmsi', result['data'])
        self.assertIn('lat', result['data'])
        self.assertIn('lon', result['data'])
        # MMSI deve ter 9 digitos
        self.assertEqual(len(result['data']['mmsi']), 9)
    
    def test_parse_position_report_type_3(self):
        """Testa parsing de mensagem tipo 3 (Position Report Class A)."""
        raw = '!AIVDM,1,1,,B,35Mtp=0016J4GCJ0058vc@H@0000,0*01'
        
        result = self.parser.parse_single(raw)
        
        self.assertTrue(result['success'])
        self.assertIn('msg_type', result['data'])
    
    def test_parse_class_b_position_type_18(self):
        """Testa parsing de mensagem tipo 18 (Position Report Class B)."""
        raw = '!AIVDM,1,1,,B,B5N4cJ`0<vSF0l4O77SEb`v:0000,0*5C'
        
        result = self.parser.parse_single(raw)
        
        self.assertTrue(result['success'])
        self.assertEqual(result['data']['msg_type'], 18)
    
    def test_parse_invalid_checksum(self):
        """Testa erro com checksum invalido."""
        # Checksum alterado de 44 para FF
        raw = '!AIVDM,1,1,,A,13HOI:0P00`SstvFnFbeGH6L088h,0*FF'
        
        result = self.parser.parse_single(raw)
        
        self.assertFalse(result['success'])
        self.assertIn('error', result)
    
    def test_parse_invalid_format(self):
        """Testa erro com formato invalido."""
        raw = 'THIS_IS_NOT_A_VALID_NMEA_MESSAGE'
        
        result = self.parser.parse_single(raw)
        
        self.assertFalse(result['success'])
        self.assertIn('error_code', result)
    
    def test_parse_batch_multiple_messages(self):
        """Testa parsing em batch de multiplas mensagens."""
        messages = [
            {'id': 'msg-1', 'raw': '!AIVDM,1,1,,A,13HOI:0P00`SstvFnFbeGH6L088h,0*44'},
            {'id': 'msg-2', 'raw': '!AIVDM,1,1,,B,15M67FC000G?q7fK>g:o7@1:0L3S,0*5C'},
            {'id': 'msg-3', 'raw': 'INVALID_MESSAGE'},
        ]
        
        result = self.parser.parse_batch(messages)
        
        self.assertTrue(result['success'])
        self.assertEqual(result['data']['processed'], 3)
        self.assertEqual(result['data']['succeeded'], 2)
        self.assertEqual(result['data']['failed'], 1)
        
        # Verifica IDs individuais
        results = result['data']['results']
        self.assertEqual(results[0]['id'], 'msg-1')
        self.assertTrue(results[0]['success'])
        self.assertEqual(results[2]['id'], 'msg-3')
        self.assertFalse(results[2]['success'])
    
    def test_messages_processed_counter(self):
        """Verifica contador de mensagens processadas."""
        raw = '!AIVDM,1,1,,A,13HOI:0P00`SstvFnFbeGH6L088h,0*44'
        
        initial_count = self.parser.messages_processed
        
        self.parser.parse_single(raw)
        self.parser.parse_single(raw)
        
        self.assertEqual(self.parser.messages_processed, initial_count + 2)
    
    def test_messages_failed_counter(self):
        """Verifica contador de mensagens com falha."""
        raw_invalid = 'INVALID'
        
        initial_count = self.parser.messages_failed
        
        self.parser.parse_single(raw_invalid)
        
        self.assertEqual(self.parser.messages_failed, initial_count + 1)
    
    def test_mmsi_zero_padding(self):
        """Verifica que MMSI tem zero-padding para 9 digitos."""
        raw = '!AIVDM,1,1,,A,13HOI:0P00`SstvFnFbeGH6L088h,0*44'
        
        result = self.parser.parse_single(raw)
        
        self.assertTrue(result['success'])
        mmsi = result['data']['mmsi']
        self.assertEqual(len(mmsi), 9)
        self.assertTrue(mmsi.isdigit())


class TestIPCProtocol(unittest.TestCase):
    """Testes do protocolo JSON IPC."""
    
    def setUp(self):
        """Setup para cada teste."""
        from ais_parser import AISParser
        self.parser = AISParser()
    
    def test_request_response_format(self):
        """Verifica formato request/response do IPC."""
        request = {
            'id': 'test-uuid-123',
            'command': 'health',
            'data': {}
        }
        
        response = self.parser.handle_command(request)
        
        # Response deve ter campos obrigatorios
        self.assertIn('id', response)
        self.assertIn('success', response)
        self.assertEqual(response['id'], request['id'])
    
    def test_error_response_format(self):
        """Verifica formato de resposta de erro."""
        request = {
            'id': 'error-test',
            'command': 'invalid_command',
            'data': {}
        }
        
        response = self.parser.handle_command(request)
        
        self.assertFalse(response['success'])
        self.assertIn('error', response)
        self.assertIn('error_code', response)
    
    def test_parse_command_format(self):
        """Verifica formato do comando parse."""
        request = {
            'id': 'parse-test',
            'command': 'parse',
            'data': {
                'raw': ''  # Mensagem vazia para testar formato
            }
        }
        
        response = self.parser.handle_command(request)
        
        # Deve retornar erro mas com formato correto
        self.assertIn('id', response)
        self.assertIn('success', response)
    
    def test_batch_command_format(self):
        """Verifica formato do comando batch."""
        request = {
            'id': 'batch-test',
            'command': 'batch',
            'data': {
                'messages': []
            }
        }
        
        response = self.parser.handle_command(request)
        
        self.assertTrue(response['success'])
        self.assertIn('data', response)
        self.assertIn('results', response['data'])
        self.assertIn('processed', response['data'])
        self.assertIn('succeeded', response['data'])
        self.assertIn('failed', response['data'])


def run_tests():
    """Executa todos os testes."""
    loader = unittest.TestLoader()
    suite = unittest.TestSuite()
    
    # Adiciona todas as classes de teste
    suite.addTests(loader.loadTestsFromTestCase(TestAISParserWithoutPyais))
    suite.addTests(loader.loadTestsFromTestCase(TestAISParserWithPyais))
    suite.addTests(loader.loadTestsFromTestCase(TestIPCProtocol))
    
    # Runner com verbosidade
    runner = unittest.TextTestRunner(verbosity=2)
    result = runner.run(suite)
    
    # Retorna 0 se sucesso, 1 se falhou
    return 0 if result.wasSuccessful() else 1


if __name__ == '__main__':
    sys.exit(run_tests())
