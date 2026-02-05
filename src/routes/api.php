<?php

declare(strict_types=1);

use App\Http\Controllers\API\AIS\AnalysisController;
use App\Http\Controllers\API\AIS\AntennaController;
use App\Http\Controllers\API\AIS\MessageController;
use App\Http\Controllers\API\AIS\SystemController;
use App\Http\Controllers\API\AIS\VesselController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Rotas da API REST para o sistema AIS de processamento em tempo real.
| Todas as rotas são prefixadas com 'v1' e utilizam middleware 'api'.
|
| Controladores disponíveis:
| - MessageController: Endpoints para mensagens AIS
| - VesselController: Endpoints para embarcações
| - AnalysisController: Endpoints para análises LLM
| - AntennaController: Endpoints para antenas receptoras
| - SystemController: Endpoints de monitoramento
|
*/

Route::prefix('v1')->middleware(['api'])->group(function () {
    /*
    |--------------------------------------------------------------------------
    | Messages Endpoints
    |--------------------------------------------------------------------------
    |
    | Endpoints para gerenciamento de mensagens AIS recebidas.
    | Suporta filtragem por MMSI, tipo, período e posição geográfica.
    |
    */

    Route::get('messages', [MessageController::class, 'index']);
    Route::get('messages/stats', [MessageController::class, 'statistics']);
    Route::get('messages/{id}', [MessageController::class, 'show']);

    /*
    |--------------------------------------------------------------------------
    | Vessels Endpoints
    |--------------------------------------------------------------------------
    |
    | Endpoints para consulta de embarcações cacheadas.
    | Inclui busca por nome, histórico de posições e filtros.
    |
    */

    Route::get('vessels', [VesselController::class, 'index']);
    Route::get('vessels/search', [VesselController::class, 'search']);
    Route::get('vessels/{mmsi}', [VesselController::class, 'show']);
    Route::get('vessels/{mmsi}/positions', [VesselController::class, 'positions']);

    /*
    |--------------------------------------------------------------------------
    | Analysis Endpoints
    |--------------------------------------------------------------------------
    |
    | Endpoints para resultados de análise de tráfego marítimo.
    | Inclui acionamento manual de análises (rate limited).
    |
    */

    Route::get('analysis', [AnalysisController::class, 'index']);
    Route::get('analysis/latest', [AnalysisController::class, 'latest']);
    Route::get('analysis/{id}', [AnalysisController::class, 'show']);
    Route::post('analysis/trigger', [AnalysisController::class, 'trigger']);

    /*
    |--------------------------------------------------------------------------
    | Antennas Endpoints
    |--------------------------------------------------------------------------
    |
    | Endpoints CRUD para gerenciamento de antenas receptoras.
    | Inclui estatísticas de mensagens por antena.
    |
    */

    Route::apiResource('antennas', AntennaController::class);
    Route::get('antennas/{id}/stats', [AntennaController::class, 'stats']);

    /*
    |--------------------------------------------------------------------------
    | System Endpoints
    |--------------------------------------------------------------------------
    |
    | Endpoints para monitoramento e saúde do sistema.
    | Inclui verificação de componentes e estatísticas gerais.
    |
    */

    Route::get('system/health', [SystemController::class, 'health']);
    Route::get('system/stats', [SystemController::class, 'stats']);
});
