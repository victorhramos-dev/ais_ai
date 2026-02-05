<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\AnalysisSummary;
use Illuminate\Database\Eloquent\Factories\Factory;

class AnalysisSummaryFactory extends Factory
{
    protected $model = AnalysisSummary::class;

    public function definition(): array
    {
        $periodStart = $this->faker->dateTimeBetween('-1 hour', '-30 minutes');
        $periodEnd = $this->faker->dateTimeBetween('-30 minutes', 'now');
        $riskLevel = $this->faker->randomElement([
            AnalysisSummary::RISK_LOW,
            AnalysisSummary::RISK_MEDIUM,
            AnalysisSummary::RISK_HIGH,
            AnalysisSummary::RISK_CRITICAL,
        ]);

        return [
            'trigger_type' => $this->faker->randomElement([
                AnalysisSummary::TRIGGER_INTERVAL,
                AnalysisSummary::TRIGGER_BATCH,
            ]),
            'interval_minutes' => 3,
            'message_count'    => $this->faker->numberBetween(50, 500),
            'period_start'     => $periodStart,
            'period_end'       => $periodEnd,
            'prompt_sent'      => $this->faker->paragraph(2),
            'raw_response'     => json_encode(['model' => 'abab6.5-chat', 'tokens_used' => $this->faker->numberBetween(500, 2000)]),
            'parsed_response'  => [
                'summary'    => $this->faker->paragraph(3),
                'risk_level' => $riskLevel,
            ],
            'events'             => $this->generateEvents($riskLevel),
            'risk_level'         => $riskLevel,
            'executive_summary'  => $this->faker->paragraph(3),
            'processing_time_ms' => $this->faker->numberBetween(1000, 5000),
            'model_used'         => 'abab6.5-chat',
            'generated_at'       => now(),
        ];
    }

    public function highRisk(): static
    {
        return $this->state(fn (array $attributes) => [
            'risk_level' => AnalysisSummary::RISK_HIGH,
        ]);
    }

    public function lowRisk(): static
    {
        return $this->state(fn (array $attributes) => [
            'risk_level' => AnalysisSummary::RISK_LOW,
            'events'     => [],
        ]);
    }

    private function generateEvents(string $level): array
    {
        $events = [];
        $count = match ($level) {
            AnalysisSummary::RISK_CRITICAL => 3,
            AnalysisSummary::RISK_HIGH     => 2,
            AnalysisSummary::RISK_MEDIUM   => 1,
            default                        => 0,
        };

        for ($i = 0; $i < $count; $i++) {
            $events[] = [
                'type'        => $this->faker->randomElement(['collision_risk', 'unauthorized_area', 'speed_violation']),
                'severity'    => $level,
                'description' => $this->faker->sentence(),
                'mmsi'        => $this->faker->numerify('#########'),
            ];
        }

        return $events;
    }
}
