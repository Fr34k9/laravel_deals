<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\CrawlStatus;
use App\Enums\CrawlTrigger;
use App\Jobs\CrawlJob;
use App\Models\CrawlRun;
use App\Models\Platform;
use Illuminate\Support\Collection;

class CrawlDispatcher
{
    /**
     * Queue a crawl for one platform and return the run row that tracks it.
     *
     * The run row is created here rather than inside the job so the admin page has something to
     * show the moment the button is clicked, even if no worker ever picks the job up.
     *
     * Returns the in-flight run instead of queueing a second one: this is the authoritative
     * double-dispatch guard, since disabling a button only stops the polite callers.
     */
    public function dispatchFor(
        Platform $platform,
        CrawlTrigger $trigger = CrawlTrigger::Schedule,
        ?int $userId = null,
        bool $force = false,
    ): CrawlRun {
        if (! $force) {
            $inFlight = $platform->crawlRuns()->unfinished()->latest('id')->first();

            if ($inFlight) {
                return $inFlight;
            }
        }

        $crawlRun = $this->createRun($platform, $trigger, $userId);

        CrawlJob::dispatch($crawlRun)->afterCommit();

        return $crawlRun;
    }

    /**
     * Record a run without queueing it, for callers that run the job themselves.
     *
     * Going through dispatchFor() would queue a second copy of the crawl on top of the one
     * being run inline.
     */
    public function createRun(
        Platform $platform,
        CrawlTrigger $trigger = CrawlTrigger::Schedule,
        ?int $userId = null,
    ): CrawlRun {
        return $platform->crawlRuns()->create([
            'status' => CrawlStatus::Queued,
            'trigger' => $trigger,
            'user_id' => $userId,
        ]);
    }

    /**
     * Queue a crawl for every active platform.
     *
     * @return Collection<int, CrawlRun>
     */
    public function dispatchForAllActive(
        CrawlTrigger $trigger = CrawlTrigger::Schedule,
        ?int $userId = null,
    ): Collection {
        return Platform::active()
            ->orderBy('name')
            ->get()
            ->map(fn (Platform $platform): CrawlRun => $this->dispatchFor($platform, $trigger, $userId));
    }

    /**
     * Close out runs whose worker never reported back.
     *
     * CrawlJob::failed() cannot cover a worker killed by SIGKILL, an out of memory kill or a
     * container restart. Without this, the abandoned run stays in flight forever, which keeps
     * that platform's Run button disabled and the admin page polling.
     *
     * @return int the number of runs reaped
     */
    public function reapStaleRuns(?int $seconds = null): int
    {
        $seconds ??= (int) config('services.crawler.stale_run_seconds', 600);

        return CrawlRun::query()->stale($seconds)->update([
            'status' => CrawlStatus::Failed,
            'finished_at' => now(),
            'error_message' => 'The run never reported back. The queue worker was killed, or the job was never picked up.',
        ]);
    }
}
