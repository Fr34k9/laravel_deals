<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire\Admin;

use App\Enums\CrawlStatus;
use App\Enums\CrawlTrigger;
use App\Jobs\CrawlJob;
use App\Livewire\Admin\CrawlerManager;
use App\Models\CrawlRun;
use App\Models\Platform;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class CrawlerManagerTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        /** Without this the sync queue would run the crawler inline and hit the network. */
        Queue::fake();

        $this->admin = User::factory()->create();
    }

    /**
     * Test that the admin page is behind authentication.
     */
    public function test_guests_cannot_access_the_admin_page(): void
    {
        $this->get(route('admin'))->assertRedirect(route('login'));
    }

    /**
     * Test that a signed in user gets the page with the component on it.
     */
    public function test_authenticated_users_can_access_the_admin_page(): void
    {
        $this->actingAs($this->admin)
            ->get(route('admin'))
            ->assertOk()
            ->assertSeeLivewire(CrawlerManager::class);
    }

    /**
     * Test that the component renders.
     */
    public function test_it_renders_successfully(): void
    {
        Livewire::actingAs($this->admin)
            ->test(CrawlerManager::class)
            ->assertStatus(200);
    }

    /**
     * Test that paused platforms stay visible, so they can be reactivated.
     */
    public function test_it_lists_active_and_inactive_platforms(): void
    {
        Platform::factory()->create(['active' => true]);
        Platform::factory()->create(['active' => false]);

        Livewire::actingAs($this->admin)
            ->test(CrawlerManager::class)
            ->assertViewHas('platforms', fn ($platforms): bool => $platforms->count() === 2);
    }

    /**
     * Test that the latest run summary is shown for each platform.
     */
    public function test_it_shows_the_latest_run_summary_for_each_platform(): void
    {
        $platform = Platform::factory()->create(['name' => 'Daydeal']);
        CrawlRun::factory()->succeeded()->create(['platform_id' => $platform->id]);

        Livewire::actingAs($this->admin)
            ->test(CrawlerManager::class)
            ->assertSee('Daydeal')
            ->assertSee('Success')
            ->assertSee('12')
            ->assertSee('8.2s');
    }

    /**
     * Test that a failed run shows why it failed.
     */
    public function test_it_shows_the_error_message_for_a_failed_run(): void
    {
        CrawlRun::factory()->failed()->create();

        Livewire::actingAs($this->admin)
            ->test(CrawlerManager::class)
            ->assertSee('__NEXT_DATA__ script not found');
    }

    /**
     * Test that an in-flight run turns polling on.
     */
    public function test_it_reports_a_run_in_flight_so_polling_starts(): void
    {
        CrawlRun::factory()->running()->create();

        Livewire::actingAs($this->admin)
            ->test(CrawlerManager::class)
            ->assertViewHas('hasRunInFlight', true)
            ->assertSeeHtml('wire:poll.2s');
    }

    /**
     * Test that polling stops once every run has reported back.
     */
    public function test_it_does_not_report_a_run_in_flight_when_all_runs_have_finished(): void
    {
        CrawlRun::factory()->succeeded()->create();

        Livewire::actingAs($this->admin)
            ->test(CrawlerManager::class)
            ->assertViewHas('hasRunInFlight', false)
            /** The element must be absent, not just inert: a lingering poller never gets cleaned up. */
            ->assertDontSeeHtml('wire:poll');
    }

    /**
     * Test that a platform can be paused and resumed.
     */
    public function test_it_toggles_a_platform_active_state(): void
    {
        $platform = Platform::factory()->create(['active' => true]);

        $component = Livewire::actingAs($this->admin)->test(CrawlerManager::class);

        $component->call('togglePlatform', $platform->id);
        $this->assertFalse($platform->fresh()->active);

        $component->call('togglePlatform', $platform->id);
        $this->assertTrue($platform->fresh()->active);
    }

    /**
     * Test that running a platform queues the job.
     */
    public function test_running_a_platform_dispatches_a_crawl_job(): void
    {
        $platform = Platform::factory()->create(['active' => true]);

        Livewire::actingAs($this->admin)
            ->test(CrawlerManager::class)
            ->call('runPlatform', $platform->id);

        Queue::assertPushed(CrawlJob::class, fn (CrawlJob $job): bool => $job->crawlRun->platform_id === $platform->id);
    }

    /**
     * Test that the queued run is recorded straight away, so the page has something to show.
     */
    public function test_running_a_platform_records_a_queued_run(): void
    {
        $platform = Platform::factory()->create(['active' => true]);

        Livewire::actingAs($this->admin)
            ->test(CrawlerManager::class)
            ->call('runPlatform', $platform->id);

        $crawlRun = CrawlRun::where('platform_id', $platform->id)->firstOrFail();

        $this->assertSame(CrawlStatus::Queued, $crawlRun->status);
        $this->assertSame(CrawlTrigger::Dashboard, $crawlRun->trigger);
        $this->assertSame($this->admin->id, $crawlRun->user_id);
    }

    /**
     * Test that a double click cannot start a second crawl of the same platform.
     */
    public function test_it_does_not_dispatch_a_second_job_while_a_run_is_in_flight(): void
    {
        $platform = Platform::factory()->create(['active' => true]);
        CrawlRun::factory()->running()->create(['platform_id' => $platform->id]);

        Livewire::actingAs($this->admin)
            ->test(CrawlerManager::class)
            ->call('runPlatform', $platform->id);

        Queue::assertNothingPushed();
    }

    /**
     * Test that a paused platform cannot be crawled.
     */
    public function test_it_does_not_dispatch_a_job_for_an_inactive_platform(): void
    {
        $platform = Platform::factory()->create(['active' => false]);

        Livewire::actingAs($this->admin)
            ->test(CrawlerManager::class)
            ->call('runPlatform', $platform->id);

        Queue::assertNothingPushed();
    }

    /**
     * Test that running them all skips paused platforms.
     */
    public function test_running_all_only_dispatches_jobs_for_active_platforms(): void
    {
        Platform::factory()->create(['active' => true]);
        Platform::factory()->create(['active' => true]);
        $inactive = Platform::factory()->create(['active' => false]);

        Livewire::actingAs($this->admin)
            ->test(CrawlerManager::class)
            ->call('runAll');

        Queue::assertPushed(CrawlJob::class, 2);
        Queue::assertNotPushed(CrawlJob::class, fn (CrawlJob $job): bool => $job->crawlRun->platform_id === $inactive->id);
    }

    /**
     * Test that running them all does not pile onto a platform already being crawled.
     */
    public function test_running_all_skips_platforms_that_are_already_running(): void
    {
        $running = Platform::factory()->create(['active' => true]);
        CrawlRun::factory()->running()->create(['platform_id' => $running->id]);
        Platform::factory()->create(['active' => true]);

        Livewire::actingAs($this->admin)
            ->test(CrawlerManager::class)
            ->call('runAll');

        Queue::assertPushed(CrawlJob::class, 1);
    }

    /**
     * Test that the run history expands and collapses.
     */
    public function test_it_expands_and_collapses_run_history_for_a_platform(): void
    {
        $platform = Platform::factory()->create();
        CrawlRun::factory()->succeeded()->count(3)->create(['platform_id' => $platform->id]);

        Livewire::actingAs($this->admin)
            ->test(CrawlerManager::class)
            ->call('toggleHistory', $platform->id)
            ->assertSet('expandedPlatformId', $platform->id)
            ->assertViewHas('recentRuns', fn ($runs): bool => $runs->count() === 3)
            ->call('toggleHistory', $platform->id)
            ->assertSet('expandedPlatformId', null);
    }

    /**
     * Test that history is not queried until it is asked for.
     */
    public function test_it_does_not_load_run_history_until_a_platform_is_expanded(): void
    {
        $platform = Platform::factory()->create();
        CrawlRun::factory()->succeeded()->create(['platform_id' => $platform->id]);

        Livewire::actingAs($this->admin)
            ->test(CrawlerManager::class)
            ->assertViewHas('recentRuns', fn ($runs): bool => $runs->isEmpty());
    }

    /**
     * Test that the authorization check lives in the action, not just on the route.
     *
     * Livewire actions post to /livewire/update, so route middleware alone would not stop a
     * guest calling these directly. Livewire turns the denial into a 403 rather than letting
     * the exception escape, so the state is asserted too.
     */
    public function test_guests_cannot_toggle_a_platform(): void
    {
        $platform = Platform::factory()->create(['active' => true]);

        Livewire::test(CrawlerManager::class)
            ->call('togglePlatform', $platform->id)
            ->assertForbidden();

        $this->assertTrue($platform->fresh()->active);
    }

    /**
     * Test that a guest cannot start a crawl.
     */
    public function test_guests_cannot_run_a_platform(): void
    {
        $platform = Platform::factory()->create(['active' => true]);

        Livewire::test(CrawlerManager::class)
            ->call('runPlatform', $platform->id)
            ->assertForbidden();

        Queue::assertNothingPushed();
        $this->assertDatabaseCount('crawl_runs', 0);
    }

    /**
     * Test that a guest cannot start every crawl.
     */
    public function test_guests_cannot_run_all_platforms(): void
    {
        Platform::factory()->create(['active' => true]);

        Livewire::test(CrawlerManager::class)
            ->call('runAll')
            ->assertForbidden();

        Queue::assertNothingPushed();
        $this->assertDatabaseCount('crawl_runs', 0);
    }
}
