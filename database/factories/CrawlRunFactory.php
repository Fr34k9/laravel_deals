<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\CrawlStatus;
use App\Enums\CrawlTrigger;
use App\Models\CrawlRun;
use App\Models\Platform;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CrawlRun>
 */
class CrawlRunFactory extends Factory
{
    protected $model = CrawlRun::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'platform_id' => Platform::factory(),
            'user_id' => null,
            'status' => CrawlStatus::Queued,
            'trigger' => CrawlTrigger::Schedule,
            'started_at' => null,
            'finished_at' => null,
            'duration_ms' => null,
        ];
    }

    /**
     * Indicate that the run is waiting for a worker to pick it up.
     */
    public function queued(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => CrawlStatus::Queued,
        ]);
    }

    /**
     * Indicate that a worker is currently crawling.
     */
    public function running(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => CrawlStatus::Running,
            'started_at' => now(),
        ]);
    }

    /**
     * Indicate that every url was crawled successfully.
     */
    public function succeeded(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => CrawlStatus::Success,
            'started_at' => now()->subSeconds(10),
            'finished_at' => now(),
            'duration_ms' => 8200,
            'urls_attempted' => 3,
            'urls_succeeded' => 3,
            'urls_failed' => 0,
            'deals_found' => 12,
            'deals_created' => 3,
            'deals_updated' => 9,
        ]);
    }

    /**
     * Indicate that the crawl finished but some urls could not be reached.
     */
    public function partial(): static
    {
        return $this->succeeded()->state(fn (array $attributes): array => [
            'status' => CrawlStatus::Partial,
            'urls_attempted' => 3,
            'urls_succeeded' => 2,
            'urls_failed' => 1,
            'failed_urls' => [[
                'url' => 'https://example.com/blocked',
                'reason' => 'HTTP 403',
                'status' => 403,
                'attempts' => 4,
                'retryable' => true,
            ]],
        ]);
    }

    /**
     * Indicate that the crawl threw.
     */
    public function failed(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => CrawlStatus::Failed,
            'started_at' => now()->subSeconds(10),
            'finished_at' => now(),
            'duration_ms' => 21400,
            'error_class' => 'RuntimeException',
            'error_message' => '__NEXT_DATA__ script not found',
        ]);
    }

    /**
     * Indicate that the run was abandoned by a worker that never reported back.
     */
    public function stale(): static
    {
        return $this->running()->state(fn (array $attributes): array => [
            'created_at' => now()->subHour(),
            'started_at' => now()->subHour(),
        ]);
    }
}
