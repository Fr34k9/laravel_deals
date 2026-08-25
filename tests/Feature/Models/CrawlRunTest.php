<?php

declare(strict_types=1);

namespace Tests\Feature\Models;

use App\Data\CrawlResultData;
use App\Data\UrlFailureData;
use App\Enums\CrawlStatus;
use App\Enums\CrawlTrigger;
use App\Models\CrawlRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class CrawlRunTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test that status and trigger come back as enums.
     */
    public function test_status_and_trigger_cast_to_enums(): void
    {
        $crawlRun = CrawlRun::factory()->create([
            'status' => CrawlStatus::Running,
            'trigger' => CrawlTrigger::Dashboard,
        ]);

        $this->assertSame(CrawlStatus::Running, $crawlRun->fresh()->status);
        $this->assertSame(CrawlTrigger::Dashboard, $crawlRun->fresh()->trigger);
    }

    /**
     * Test that failed urls survive the round trip through the json column.
     */
    public function test_failed_urls_round_trip_through_the_json_cast(): void
    {
        $crawlRun = CrawlRun::factory()->create();

        $crawlRun->markFinished(new CrawlResultData(
            urlsAttempted: 2,
            urlsSucceeded: 1,
            urlsFailed: 1,
            failedUrls: [new UrlFailureData('https://example.com/blocked', 'HTTP 403', 403, 4, true)],
        ), 1200);

        $failure = $crawlRun->fresh()->failed_urls[0];

        $this->assertSame('https://example.com/blocked', $failure['url']);
        $this->assertSame(403, $failure['status']);
        $this->assertSame(4, $failure['attempts']);
        $this->assertTrue($failure['retryable']);
    }

    /**
     * Test that a run with unreachable urls is partial rather than a plain success.
     */
    public function test_a_run_with_failed_urls_is_marked_partial(): void
    {
        $crawlRun = CrawlRun::factory()->create();

        $crawlRun->markFinished(new CrawlResultData(urlsAttempted: 2, urlsSucceeded: 1, urlsFailed: 1), 900);

        $this->assertSame(CrawlStatus::Partial, $crawlRun->fresh()->status);
    }

    /**
     * Test that an exception outranks the url counters when deciding the status.
     */
    public function test_a_run_that_threw_is_marked_failed(): void
    {
        $crawlRun = CrawlRun::factory()->create();

        $crawlRun->markFinished(new CrawlResultData(urlsAttempted: 1, urlsSucceeded: 1), 900, new RuntimeException('boom'));

        $this->assertSame(CrawlStatus::Failed, $crawlRun->fresh()->status);
        $this->assertSame(RuntimeException::class, $crawlRun->fresh()->error_class);
    }

    /**
     * Test that the deals dropped by validation can be derived.
     */
    public function test_deals_skipped_is_the_gap_between_found_and_stored(): void
    {
        $crawlRun = CrawlRun::factory()->create([
            'deals_found' => 12,
            'deals_created' => 3,
            'deals_updated' => 7,
        ]);

        $this->assertSame(2, $crawlRun->dealsSkipped());
    }

    /**
     * Test that the unfinished scope matches only in-flight runs.
     */
    public function test_unfinished_scope_matches_queued_and_running_only(): void
    {
        CrawlRun::factory()->queued()->create();
        CrawlRun::factory()->running()->create();
        CrawlRun::factory()->succeeded()->create();
        CrawlRun::factory()->failed()->create();

        $this->assertSame(2, CrawlRun::query()->unfinished()->count());
    }

    /**
     * Test that only unfinished runs past the threshold are considered stale.
     */
    public function test_stale_scope_only_matches_old_unfinished_runs(): void
    {
        CrawlRun::factory()->stale()->create();
        CrawlRun::factory()->running()->create();
        CrawlRun::factory()->succeeded()->create(['created_at' => now()->subHour()]);

        $this->assertSame(1, CrawlRun::query()->stale(600)->count());
    }

    /**
     * Test that old runs are pruned and recent ones kept.
     */
    public function test_prunable_targets_runs_older_than_thirty_days(): void
    {
        $old = CrawlRun::factory()->succeeded()->create(['created_at' => now()->subDays(40)]);
        $recent = CrawlRun::factory()->succeeded()->create();

        $this->artisan('model:prune', ['--model' => [CrawlRun::class]])->assertSuccessful();

        $this->assertModelMissing($old);
        $this->assertModelExists($recent);
    }
}
