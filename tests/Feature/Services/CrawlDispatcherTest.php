<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\CrawlStatus;
use App\Enums\CrawlTrigger;
use App\Jobs\CrawlJob;
use App\Models\CrawlRun;
use App\Models\Platform;
use App\Models\User;
use App\Services\CrawlDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CrawlDispatcherTest extends TestCase
{
    use RefreshDatabase;

    private CrawlDispatcher $dispatcher;

    protected function setUp(): void
    {
        parent::setUp();

        /** Without this the sync queue would run the crawler inline and hit the network. */
        Queue::fake();

        $this->dispatcher = app(CrawlDispatcher::class);
    }

    /**
     * Test that dispatching records a queued run and pushes the job.
     */
    public function test_it_creates_a_queued_run_and_pushes_the_job(): void
    {
        $platform = Platform::factory()->create();
        $user = User::factory()->create();

        $crawlRun = $this->dispatcher->dispatchFor($platform, CrawlTrigger::Dashboard, $user->id);

        $this->assertSame(CrawlStatus::Queued, $crawlRun->status);
        $this->assertSame(CrawlTrigger::Dashboard, $crawlRun->trigger);
        $this->assertSame($user->id, $crawlRun->user_id);
        $this->assertNull($crawlRun->started_at);

        Queue::assertPushed(CrawlJob::class, fn (CrawlJob $job): bool => $job->crawlRun->is($crawlRun));
    }

    /**
     * Test that a platform already being crawled is not queued twice.
     */
    public function test_it_returns_the_in_flight_run_instead_of_queueing_a_second(): void
    {
        $platform = Platform::factory()->create();
        $inFlight = CrawlRun::factory()->running()->create(['platform_id' => $platform->id]);

        $crawlRun = $this->dispatcher->dispatchFor($platform);

        $this->assertTrue($crawlRun->is($inFlight));
        Queue::assertNothingPushed();
    }

    /**
     * Test that forcing bypasses the in-flight guard.
     */
    public function test_force_queues_a_second_run(): void
    {
        $platform = Platform::factory()->create();
        CrawlRun::factory()->running()->create(['platform_id' => $platform->id]);

        $this->dispatcher->dispatchFor($platform, force: true);

        Queue::assertPushed(CrawlJob::class, 1);
    }

    /**
     * Test that a finished run does not block the next one.
     */
    public function test_a_finished_run_does_not_block_a_new_one(): void
    {
        $platform = Platform::factory()->create();
        CrawlRun::factory()->succeeded()->create(['platform_id' => $platform->id]);

        $this->dispatcher->dispatchFor($platform);

        Queue::assertPushed(CrawlJob::class, 1);
    }

    /**
     * Test that recording a run does not queue it.
     *
     * This is what the console --sync path uses; queueing here would run the crawl twice.
     */
    public function test_create_run_records_a_queued_run_without_dispatching(): void
    {
        $platform = Platform::factory()->create();

        $crawlRun = $this->dispatcher->createRun($platform, CrawlTrigger::Console);

        $this->assertSame(CrawlStatus::Queued, $crawlRun->status);
        Queue::assertNothingPushed();
    }

    /**
     * Test that dispatching them all skips inactive platforms.
     */
    public function test_it_queues_a_run_for_every_active_platform_only(): void
    {
        Platform::factory()->create(['active' => true]);
        Platform::factory()->create(['active' => true]);
        $inactive = Platform::factory()->create(['active' => false]);

        $runs = $this->dispatcher->dispatchForAllActive(CrawlTrigger::Dashboard);

        $this->assertCount(2, $runs);
        Queue::assertPushed(CrawlJob::class, 2);
        Queue::assertNotPushed(CrawlJob::class, fn (CrawlJob $job): bool => $job->crawlRun->platform_id === $inactive->id);
    }

    /**
     * Test that runs abandoned by a dead worker are closed out.
     */
    public function test_reap_stale_runs_fails_runs_older_than_the_threshold(): void
    {
        $stale = CrawlRun::factory()->stale()->create();

        $reaped = $this->dispatcher->reapStaleRuns(600);

        $this->assertSame(1, $reaped);
        $this->assertSame(CrawlStatus::Failed, $stale->fresh()->status);
        $this->assertNotNull($stale->fresh()->finished_at);
    }

    /**
     * Test that a run which is merely slow is left alone.
     */
    public function test_reap_stale_runs_leaves_recent_runs_alone(): void
    {
        $running = CrawlRun::factory()->running()->create();

        $this->assertSame(0, $this->dispatcher->reapStaleRuns(600));
        $this->assertSame(CrawlStatus::Running, $running->fresh()->status);
    }
}
