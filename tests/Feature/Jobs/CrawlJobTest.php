<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs;

use App\Contracts\CrawlerInterface;
use App\Data\CrawlResultData;
use App\Data\UrlFailureData;
use App\Enums\CrawlStatus;
use App\Jobs\CrawlJob;
use App\Models\CrawlRun;
use App\Models\Platform;
use App\Services\CrawlerFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class CrawlJobTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Stub the crawler so the job can be exercised without any outbound http.
     */
    private function fakeCrawler(CrawlResultData $result, ?RuntimeException $throw = null): CrawlerInterface
    {
        return new class($result, $throw) implements CrawlerInterface
        {
            public function __construct(
                private CrawlResultData $result,
                private ?RuntimeException $throw,
            ) {}

            public function crawlDeals(): array
            {
                if ($this->throw) {
                    throw $this->throw;
                }

                return [];
            }

            public function store(array $dealsByUrl): void {}

            public function result(): CrawlResultData
            {
                return $this->result;
            }
        };
    }

    /**
     * Bind a crawler factory that always returns the given crawler.
     */
    private function bindCrawler(CrawlerInterface $crawler): void
    {
        $this->mock(CrawlerFactory::class, function ($mock) use ($crawler) {
            $mock->shouldReceive('make')->andReturn($crawler);
        });
    }

    private function queuedRun(array $attributes = []): CrawlRun
    {
        return CrawlRun::factory()->queued()->create($attributes);
    }

    /**
     * Test that a clean crawl is recorded as a success with its counters.
     */
    public function test_it_marks_the_run_running_then_success(): void
    {
        $this->bindCrawler($this->fakeCrawler(new CrawlResultData(
            urlsAttempted: 3,
            urlsSucceeded: 3,
            dealsFound: 12,
            dealsCreated: 3,
            dealsUpdated: 9,
        )));

        $crawlRun = $this->queuedRun();

        (new CrawlJob($crawlRun))->handle(app(CrawlerFactory::class));

        $crawlRun->refresh();

        $this->assertSame(CrawlStatus::Success, $crawlRun->status);
        $this->assertNotNull($crawlRun->started_at);
        $this->assertNotNull($crawlRun->finished_at);
        $this->assertNotNull($crawlRun->duration_ms);
        $this->assertSame(3, $crawlRun->urls_succeeded);
        $this->assertSame(12, $crawlRun->deals_found);
        $this->assertSame(3, $crawlRun->deals_created);
        $this->assertSame(9, $crawlRun->deals_updated);
        $this->assertNull($crawlRun->failed_urls);
    }

    /**
     * Test that a crawl with unreachable urls is recorded as partial.
     */
    public function test_it_marks_a_run_with_failed_urls_as_partial(): void
    {
        $this->bindCrawler($this->fakeCrawler(new CrawlResultData(
            urlsAttempted: 3,
            urlsSucceeded: 2,
            urlsFailed: 1,
            failedUrls: [new UrlFailureData('https://example.com/blocked', 'HTTP 403', 403, 4, true)],
        )));

        $crawlRun = $this->queuedRun();

        (new CrawlJob($crawlRun))->handle(app(CrawlerFactory::class));

        $crawlRun->refresh();

        $this->assertSame(CrawlStatus::Partial, $crawlRun->status);
        $this->assertSame(1, $crawlRun->urls_failed);
        $this->assertSame(403, $crawlRun->failed_urls[0]['status']);
        $this->assertSame('https://example.com/blocked', $crawlRun->failed_urls[0]['url']);
    }

    /**
     * Test that a successful crawl stamps the platform.
     *
     * Regression: last_crawled was missing from Platform::$fillable, so this update was silently
     * discarded and the column was never written.
     */
    public function test_it_updates_platform_last_crawled(): void
    {
        $this->bindCrawler($this->fakeCrawler(new CrawlResultData));

        $platform = Platform::factory()->create(['last_crawled' => null]);
        $crawlRun = $this->queuedRun(['platform_id' => $platform->id]);

        (new CrawlJob($crawlRun))->handle(app(CrawlerFactory::class));

        $this->assertNotNull($platform->fresh()->last_crawled);
    }

    /**
     * Test that a crawl which threw still reports how far it got.
     */
    public function test_it_records_partial_stats_when_the_crawler_throws(): void
    {
        $this->bindCrawler($this->fakeCrawler(
            new CrawlResultData(urlsAttempted: 2, urlsSucceeded: 1, dealsCreated: 4),
            new RuntimeException('__NEXT_DATA__ script not found'),
        ));

        $platform = Platform::factory()->create(['last_crawled' => null]);
        $crawlRun = $this->queuedRun(['platform_id' => $platform->id]);

        try {
            (new CrawlJob($crawlRun))->handle(app(CrawlerFactory::class));
            $this->fail('The exception should have been rethrown.');
        } catch (RuntimeException) {
            // Expected: the job must not swallow genuine bugs.
        }

        $crawlRun->refresh();

        $this->assertSame(CrawlStatus::Failed, $crawlRun->status);
        $this->assertSame(RuntimeException::class, $crawlRun->error_class);
        $this->assertSame('__NEXT_DATA__ script not found', $crawlRun->error_message);
        $this->assertSame(1, $crawlRun->urls_succeeded);
        $this->assertSame(4, $crawlRun->deals_created);
        $this->assertNull($platform->fresh()->last_crawled);
    }

    /**
     * Test that a platform with no crawler class fails the run cleanly.
     */
    public function test_it_fails_the_run_when_the_factory_cannot_build_a_crawler(): void
    {
        $this->mock(CrawlerFactory::class, function ($mock) {
            $mock->shouldReceive('make')->andThrow(new InvalidArgumentException('Crawler not found for platform: Nope'));
        });

        $crawlRun = $this->queuedRun();

        try {
            (new CrawlJob($crawlRun))->handle(app(CrawlerFactory::class));
            $this->fail('The exception should have been rethrown.');
        } catch (InvalidArgumentException) {
            // Expected.
        }

        $crawlRun->refresh();

        $this->assertSame(CrawlStatus::Failed, $crawlRun->status);
        $this->assertSame(0, $crawlRun->urls_attempted);
        $this->assertStringContainsString('Crawler not found', $crawlRun->error_message);
    }

    /**
     * Test that the failure hook closes out a run that never reached the catch block.
     *
     * This is the job timeout path: the worker process is killed outright, so handle() never
     * gets to finish.
     */
    public function test_failed_hook_marks_an_unfinished_run_as_failed(): void
    {
        $crawlRun = CrawlRun::factory()->running()->create();

        (new CrawlJob($crawlRun))->failed(new RuntimeException('timed out'));

        $this->assertSame(CrawlStatus::Failed, $crawlRun->fresh()->status);
        $this->assertSame('timed out', $crawlRun->fresh()->error_message);
    }

    /**
     * Test that the failure hook leaves an already reported run alone.
     */
    public function test_failed_hook_leaves_a_finished_run_alone(): void
    {
        $crawlRun = CrawlRun::factory()->succeeded()->create();

        (new CrawlJob($crawlRun))->failed(new RuntimeException('timed out'));

        $crawlRun->refresh();

        $this->assertSame(CrawlStatus::Success, $crawlRun->status);
        $this->assertSame(9, $crawlRun->deals_updated);
        $this->assertNull($crawlRun->error_message);
    }
}
