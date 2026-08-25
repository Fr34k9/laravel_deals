<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\CrawlTrigger;
use App\Jobs\CrawlJob;
use App\Models\CrawlRun;
use App\Models\Platform;
use App\Services\CrawlDispatcher;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

class Crawl extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'crawl:start
                            {platform? : Platform id or name; omit to crawl every active platform}
                            {--source=console : Where the run was triggered from (console or schedule)}
                            {--sync : Run the crawl inline and print the full result instead of queueing it}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Starts all crawlers';

    /**
     * Execute the console command.
     */
    public function handle(CrawlDispatcher $dispatcher): int
    {
        $reaped = $dispatcher->reapStaleRuns();

        if ($reaped > 0) {
            $this->warn("Reaped {$reaped} stale crawl run(s).");
        }

        $trigger = CrawlTrigger::tryFrom((string) $this->option('source')) ?? CrawlTrigger::Console;

        $platforms = $this->resolvePlatforms();

        if ($platforms === null) {
            return self::FAILURE;
        }

        if ($platforms->isEmpty()) {
            $this->warn('No active platforms found to crawl.');

            return self::SUCCESS;
        }

        $runs = $this->option('sync')
            ? $this->crawlInline($platforms, $dispatcher, $trigger)
            : $platforms->map(fn (Platform $platform): CrawlRun => $dispatcher->dispatchFor($platform, $trigger));

        $this->renderRuns($runs);

        return self::SUCCESS;
    }

    /**
     * Resolve which platforms to crawl, or null when a named platform does not exist.
     *
     * @return Collection<int, Platform>|null
     */
    private function resolvePlatforms(): ?Collection
    {
        $identifier = $this->argument('platform');

        if (! $identifier) {
            return Platform::active()->orderBy('name')->get();
        }

        $platform = is_numeric($identifier)
            ? Platform::find($identifier)
            : Platform::where('name', $identifier)->first();

        if (! $platform) {
            $this->error("Platform not found: {$identifier}");
            Log::error("Crawler command failed: Platform not found: {$identifier}");

            return null;
        }

        return collect([$platform]);
    }

    /**
     * Crawl inline so the command can report real numbers, for debugging a crawler locally.
     *
     * @param  Collection<int, Platform>  $platforms
     * @return Collection<int, CrawlRun>
     */
    private function crawlInline(Collection $platforms, CrawlDispatcher $dispatcher, CrawlTrigger $trigger): Collection
    {
        return $platforms->map(function (Platform $platform) use ($dispatcher, $trigger): CrawlRun {
            $this->info("Crawling {$platform->name}...");

            $crawlRun = $dispatcher->createRun($platform, $trigger);

            try {
                CrawlJob::dispatchSync($crawlRun);
            } catch (Throwable $e) {
                $this->error("{$platform->name}: {$e->getMessage()}");
            }

            return $crawlRun->fresh();
        });
    }

    /**
     * @param  Collection<int, CrawlRun>  $runs
     */
    private function renderRuns(Collection $runs): void
    {
        $this->table(
            ['#', 'Platform', 'Status', 'Duration', 'URLs', 'Found', 'Created', 'Updated'],
            $runs->map(fn (CrawlRun $run): array => [
                $run->id,
                $run->platform->name,
                $run->status->value,
                $run->duration_ms === null ? '-' : round($run->duration_ms / 1000, 1).'s',
                "{$run->urls_succeeded}/{$run->urls_attempted}",
                $run->deals_found,
                $run->deals_created,
                $run->deals_updated,
            ])->all(),
        );

        $failures = $runs->flatMap(fn (CrawlRun $run): array => collect($run->failed_urls ?? [])
            ->map(fn (array $failure): array => [$run->platform->name, $failure['url'], $failure['reason'], $failure['attempts']])
            ->all());

        if ($failures->isNotEmpty()) {
            $this->newLine();
            $this->warn('Failed urls:');
            $this->table(['Platform', 'URL', 'Reason', 'Attempts'], $failures->all());
        }
    }
}
