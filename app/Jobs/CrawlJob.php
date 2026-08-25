<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Contracts\CrawlerInterface;
use App\Data\CrawlResultData;
use App\Models\CrawlRun;
use App\Services\CrawlerFactory;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class CrawlJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * The crawler already retries every request itself, so a job level retry would
     * re-crawl urls that have just been hammered.
     */
    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public CrawlRun $crawlRun) {}

    /**
     * Execute the job.
     */
    public function handle(CrawlerFactory $factory): void
    {
        $platform = $this->crawlRun->platform;
        $startedAt = hrtime(true);

        $this->crawlRun->markRunning();

        Log::info("Job for Crawler {$platform->name} started", ['crawl_run_id' => $this->crawlRun->id]);

        /** Held outside the try so the catch block can still read the partial result. */
        $crawler = null;

        try {
            $crawler = $factory->make($platform);

            $deals = $crawler->crawlDeals();
            $crawler->store($deals);

            $platform->update(['last_crawled' => now()]);

            $this->crawlRun->markFinished($crawler->result(), $this->elapsedMs($startedAt));

            Log::info("Job for Crawler {$platform->name} finished", [
                'crawl_run_id' => $this->crawlRun->id,
                'status' => $this->crawlRun->status->value,
                'duration_ms' => $this->crawlRun->duration_ms,
                'urls_succeeded' => $this->crawlRun->urls_succeeded,
                'urls_failed' => $this->crawlRun->urls_failed,
                'deals_created' => $this->crawlRun->deals_created,
                'deals_updated' => $this->crawlRun->deals_updated,
            ]);
        } catch (Throwable $e) {
            $this->crawlRun->markFinished(
                $this->resultFrom($crawler),
                $this->elapsedMs($startedAt),
                $e,
            );

            Log::error("Error in Crawler {$platform->name}: {$e->getMessage()}", [
                'crawl_run_id' => $this->crawlRun->id,
                'exception' => $e,
            ]);

            throw $e;
        }
    }

    /**
     * Handle a failure that never reached handle()'s catch block.
     *
     * The job timeout kills the worker process outright, so this is the only chance to close
     * out the run. It has to stay idempotent: on the ordinary failure path handle() has
     * already written a far more detailed row.
     */
    public function failed(Throwable $e): void
    {
        $this->crawlRun->refresh();

        if ($this->crawlRun->status->isFinished()) {
            return;
        }

        $this->crawlRun->markFinished(new CrawlResultData, 0, $e);
    }

    /**
     * The crawler is null when the factory itself threw, before any crawling happened.
     */
    private function resultFrom(?CrawlerInterface $crawler): CrawlResultData
    {
        return $crawler?->result() ?? new CrawlResultData;
    }

    private function elapsedMs(int $startedAt): int
    {
        return (int) ((hrtime(true) - $startedAt) / 1_000_000);
    }
}
