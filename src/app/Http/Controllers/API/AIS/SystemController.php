<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\AIS;

use App\Http\Controllers\Controller;
use App\Models\AISMessage;
use App\Models\AnalysisSummary;
use App\Models\Antenna;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Controller REST para monitoramento do sistema.
 */
class SystemController extends Controller
{
    /**
     * Verifica saúde do sistema.
     *
     *
     * @response 200 {"status": "healthy", "checks": {...}}
     * @response 503 {"status": "degraded", "checks": {...}}
     */
    public function health(): JsonResponse
    {
        $checks = [
            'database' => $this->checkDatabase(),
            'redis'    => $this->checkRedis(),
            'receiver' => $this->checkReceiver(),
        ];

        $allHealthy = ! in_array(false, array_column($checks, 'healthy'));

        return response()->json([
            'status'    => $allHealthy ? 'healthy' : 'degraded',
            'timestamp' => now()->toIso8601String(),
            'checks'    => $checks,
        ], $allHealthy ? 200 : 503);
    }

    /**
     * Retorna estatísticas gerais do sistema.
     *
     *
     * @response 200 {"periodo": "today", "mensagens": {...}, "analises": {...}, ...}
     */
    public function stats(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'periodo' => ['sometimes', 'string', 'in:today,week,month'],
        ]);

        $periodo = $request->get('periodo', 'today');

        $inicio = match ($periodo) {
            'today' => now()->startOfDay(),
            'week'  => now()->startOfWeek(),
            'month' => now()->startOfMonth(),
            default => now()->startOfDay()
        };

        $mensagensStats = DB::connection('ais')
            ->table('ais_messages')
            ->where('received_at', '>=', $inicio)
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('COUNT(DISTINCT mmsi) as navios_unicos')
            ->first();

        $analysisStats = AnalysisSummary::where('generated_at', '>=', $inicio)->count();

        $antenasAtivas = Antenna::where('is_active', true)
            ->where('status', 'connected')
            ->count();

        $ultimaMensagem = AISMessage::orderBy('received_at', 'desc')->first();

        return response()->json([
            'periodo'   => $periodo,
            'inicio'    => $inicio->toIso8601String(),
            'mensagens' => [
                'total'         => $mensagensStats->total ?? 0,
                'navios_unicos' => $mensagensStats->navios_unicos ?? 0,
            ],
            'analises' => [
                'total' => $analysisStats,
            ],
            'antenas' => [
                'ativas' => $antenasAtivas,
            ],
            'ultima_mensagem' => $ultimaMensagem?->received_at?->toIso8601String(),
            'gerado_em'       => now()->toIso8601String(),
        ]);
    }

    /**
     * Verifica conexão com banco de dados.
     */
    private function checkDatabase(): array
    {
        try {
            DB::connection('ais')->getPdo();

            return ['healthy' => true, 'message' => 'Connected'];
        } catch (Throwable $e) {
            return ['healthy' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Verifica conexão com Redis.
     */
    private function checkRedis(): array
    {
        try {
            Redis::ping();

            return ['healthy' => true, 'message' => 'Connected'];
        } catch (Throwable $e) {
            return ['healthy' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Verifica status do receiver.
     */
    private function checkReceiver(): array
    {
        try {
            $lastHeartbeat = Cache::get('ais:receiver:heartbeat');

            if (! $lastHeartbeat) {
                return ['healthy' => false, 'message' => 'No heartbeat'];
            }

            $lastHeartbeatTime = \Carbon\Carbon::parse($lastHeartbeat);
            $isRecent = $lastHeartbeatTime->diffInSeconds(now()) < 60;

            return [
                'healthy'        => $isRecent,
                'message'        => $isRecent ? 'Running' : 'Stale heartbeat',
                'last_heartbeat' => $lastHeartbeat,
            ];
        } catch (Throwable $e) {
            return ['healthy' => false, 'message' => $e->getMessage()];
        }
    }
}
