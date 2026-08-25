<?php

declare(strict_types=1);

namespace App\Models;

use App\Data\CrawlResultData;
use App\Enums\CrawlStatus;
use App\Enums\CrawlTrigger;
use Database\Factories\CrawlRunFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use Throwable;

class CrawlRun extends Model
{
    /** @use HasFactory<CrawlRunFactory> */
    use HasFactory, MassPrunable;

    /** Written only by CrawlDispatcher and CrawlJob, never from user input. */
    protected $guarded = [];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'status' => CrawlStatus::class,
            'trigger' => CrawlTrigger::class,
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'failed_urls' => 'array',
        ];
    }

    /**
     * Get the platform this run crawled.
     */
    public function platform(): BelongsTo
    {
        return $this->belongsTo(Platform::class);
    }

    /**
     * Get the user who triggered this run, if a human did.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Scope a query to runs that have been dispatched but have not reported back.
     */
    public function scopeUnfinished(Builder $query): Builder
    {
        return $query->whereIn('status', [CrawlStatus::Queued, CrawlStatus::Running]);
    }

    /**
     * Scope a query to unfinished runs old enough to be considered dead.
     */
    public function scopeStale(Builder $query, int $seconds): Builder
    {
        return $query->unfinished()->where('created_at', '<', now()->subSeconds($seconds));
    }

    /**
     * Whether this run is queued or currently crawling.
     */
    public function isInFlight(): bool
    {
        return $this->status->isInFlight();
    }

    /**
     * The deals that were parsed but dropped by validation before being stored.
     */
    public function dealsSkipped(): int
    {
        return max(0, $this->deals_found - $this->deals_created - $this->deals_updated);
    }

    /**
     * Record that a worker has picked the run up and started crawling.
     */
    public function markRunning(): void
    {
        $this->update([
            'status' => CrawlStatus::Running,
            'started_at' => now(),
        ]);
    }

    /**
     * Record the outcome of the run.
     *
     * The counters are written even when the crawl threw: a partial result is what makes a
     * failed run diagnosable ("5 of 7 urls succeeded, then it blew up on the sixth").
     */
    public function markFinished(CrawlResultData $result, int $durationMs, ?Throwable $e = null): void
    {
        $this->update([
            'status' => match (true) {
                $e !== null => CrawlStatus::Failed,
                $result->urlsFailed > 0 => CrawlStatus::Partial,
                default => CrawlStatus::Success,
            },
            'finished_at' => now(),
            'duration_ms' => $durationMs,
            'urls_attempted' => $result->urlsAttempted,
            'urls_succeeded' => $result->urlsSucceeded,
            'urls_failed' => $result->urlsFailed,
            'deals_found' => $result->dealsFound,
            'deals_created' => $result->dealsCreated,
            'deals_updated' => $result->dealsUpdated,
            'failed_urls' => $result->failedUrls === []
                ? null
                : array_map(fn ($failure) => $failure->toArray(), $result->failedUrls),
            'error_class' => $e ? $e::class : null,
            'error_message' => $e ? Str::limit($e->getMessage(), 1000) : null,
        ]);
    }

    /**
     * Get the prunable model query.
     */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subDays(30));
    }
}
