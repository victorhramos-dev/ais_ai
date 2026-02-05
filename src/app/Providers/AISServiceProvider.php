<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\AI\MinimaxService;
use App\Services\AI\MinimaxServiceInterface;
use App\Services\AI\PromptBuilder;
use App\Services\AIS\AnalysisService;
use App\Services\AIS\AnalysisServiceInterface;
use App\Services\AIS\AnalysisTriggerService;
use App\Services\AIS\AnalysisTriggerServiceInterface;
use App\Services\AIS\DeduplicationService;
use App\Services\AIS\DeduplicationServiceInterface;
use App\Services\AIS\MessageBufferService;
use App\Services\AIS\MessageBufferServiceInterface;
use App\Services\AIS\ParserService;
use App\Services\AIS\ParserServiceInterface;
use App\Services\AIS\ReceiverService;
use App\Services\AIS\ReceiverServiceInterface;
use Exception;
use Illuminate\Support\ServiceProvider;
use Log;

class AISServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(
            DeduplicationServiceInterface::class,
            DeduplicationService::class,
        );

        $this->app->singleton(
            ParserServiceInterface::class,
            ParserService::class,
        );

        $this->app->singleton(
            ReceiverServiceInterface::class,
            ReceiverService::class,
        );

        $this->app->singleton(
            MessageBufferServiceInterface::class,
            MessageBufferService::class,
        );

        $this->app->singleton(
            AnalysisTriggerServiceInterface::class,
            AnalysisTriggerService::class,
        );

        $this->app->singleton(
            MinimaxServiceInterface::class,
            MinimaxService::class,
        );

        $this->app->singleton(
            PromptBuilder::class,
        );

        $this->app->singleton(
            AnalysisServiceInterface::class,
            AnalysisService::class,
        );
    }

    public function boot(): void
    {
        if (! $this->app->runningInConsole() || $this->app->runningUnitTests()) {
            return;
        }

        try {
            $dedup = $this->app->make(DeduplicationServiceInterface::class);
            $dedup->initializeBloomFilter();
        } catch (Exception $e) {
            Log::warning('Failed to initialize bloom filter', ['error' => $e->getMessage()]);
        }
    }
}
