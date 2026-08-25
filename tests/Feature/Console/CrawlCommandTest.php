<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Enums\CrawlStatus;
use App\Enums\CrawlTrigger;
use App\Jobs\CrawlJob;
use App\Models\CrawlRun;
use App\Models\Platform;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CrawlCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        /** Without this the sync queue would run the crawler inline and hit the network. */
        Queue::fake();
    }

    /**
     * Test that a platform can be crawled by name.
     */
    public function test_it_queues_a_run_for_a_named_platform(): void
    {
        $platform = Platform::factory()->create(['name' => 'Daydeal']);

        $this->artisan('crawl:start', ['platform' => 'Daydeal'])->assertSuccessful();

        Queue::assertPushed(CrawlJob::class, 1);
        $this->assertDatabaseHas('crawl_runs', [
            'platform_id' => $platform->id,
            'status' => CrawlStatus::Queued->value,
        ]);
    }

    /**
     * Test that a platform can be crawled by id.
     */
    public function test_it_queues_a_run_for_a_numeric_platform_id(): void
    {
        $platform = Platform::factory()->create();

        $this->artisan('crawl:start', ['platform' => (string) $platform->id])->assertSuccessful();

        Queue::assertPushed(CrawlJob::class, 1);
    }

    /**
     * Test that every active platform is crawled when no argument is given.
     */
    public function test_it_queues_a_run_for_every_active_platform(): void
    {
        Platform::factory()->create(['active' => true]);
        Platform::factory()->create(['active' => true]);
        Platform::factory()->create(['active' => false]);

        $this->artisan('crawl:start')->assertSuccessful();

        Queue::assertPushed(CrawlJob::class, 2);
    }

    /**
     * Test that an unknown platform is reported as a failure.
     *
     * Regression: the command used to return SUCCESS after printing the error, so the scheduler
     * saw a green exit code for a no-op.
     */
    public function test_it_fails_when_the_platform_does_not_exist(): void
    {
        $this->artisan('crawl:start', ['platform' => 'Nonexistent'])->assertFailed();

        Queue::assertNothingPushed();
    }

    /**
     * Test that no active platforms is a warning, not a failure.
     */
    public function test_it_warns_when_there_are_no_active_platforms(): void
    {
        Platform::factory()->create(['active' => false]);

        $this->artisan('crawl:start')
            ->expectsOutputToContain('No active platforms found to crawl.')
            ->assertSuccessful();

        Queue::assertNothingPushed();
    }

    /**
     * Test that the scheduler is distinguishable from a human running the command.
     */
    public function test_the_scheduled_source_is_recorded_on_the_run(): void
    {
        Platform::factory()->create();

        $this->artisan('crawl:start', ['--source' => 'schedule'])->assertSuccessful();

        $this->assertSame(CrawlTrigger::Schedule, CrawlRun::first()->trigger);
    }

    /**
     * Test that the default source is the console.
     */
    public function test_the_console_source_is_recorded_by_default(): void
    {
        Platform::factory()->create();

        $this->artisan('crawl:start')->assertSuccessful();

        $this->assertSame(CrawlTrigger::Console, CrawlRun::first()->trigger);
    }

    /**
     * Test that a synchronous crawl is run once, not queued as well.
     *
     * Regression: the sync path used to go through dispatchFor(), which queues, so the crawl
     * ran once inline and then a second time on a worker, overwriting the first result.
     *
     * dispatchSync() routes a queueable job through the queue manager on the sync connection,
     * so under Queue::fake() it shows up as a push rather than executing. One push is the
     * inline run; the old code produced two.
     */
    public function test_the_sync_option_does_not_also_queue_the_job(): void
    {
        $platform = Platform::factory()->create();

        $this->artisan('crawl:start', ['platform' => (string) $platform->id, '--sync' => true])->assertSuccessful();

        Queue::assertPushed(CrawlJob::class, 1);
        $this->assertDatabaseCount('crawl_runs', 1);
    }

    /**
     * Test that abandoned runs are cleaned up before dispatching.
     */
    public function test_it_reaps_stale_runs_before_dispatching(): void
    {
        $stale = CrawlRun::factory()->stale()->create();

        $this->artisan('crawl:start')->assertSuccessful();

        $this->assertSame(CrawlStatus::Failed, $stale->fresh()->status);
    }
}
