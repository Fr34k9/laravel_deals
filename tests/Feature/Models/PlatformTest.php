<?php

declare(strict_types=1);

namespace Tests\Feature\Models;

use App\Models\CrawlRun;
use App\Models\Platform;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlatformTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test that a platform can be created with all of its columns.
     *
     * Regression: $fillable listed only active and name, so url and image were silently dropped
     * on create. url is NOT NULL, which made PlatformSeeder throw on a fresh database.
     */
    public function test_url_and_image_are_fillable(): void
    {
        $platform = Platform::create([
            'name' => 'Daydeal',
            'url' => 'https://daydeal.ch',
            'image' => 'daydeal.png',
            'active' => true,
        ]);

        $this->assertSame('https://daydeal.ch', $platform->fresh()->url);
        $this->assertSame('daydeal.png', $platform->fresh()->image);
    }

    /**
     * Test that a crawl can stamp the platform.
     *
     * Regression: last_crawled was not fillable, so this update was silently discarded and the
     * column was never written in production.
     */
    public function test_last_crawled_is_fillable(): void
    {
        $platform = Platform::factory()->create(['last_crawled' => null]);

        $platform->update(['last_crawled' => now()]);

        $this->assertNotNull($platform->fresh()->last_crawled);
    }

    /**
     * Test that the latest run relation returns the newest one.
     */
    public function test_latest_crawl_run_returns_the_newest_run(): void
    {
        $platform = Platform::factory()->create();

        CrawlRun::factory()->succeeded()->create(['platform_id' => $platform->id]);
        $newest = CrawlRun::factory()->running()->create(['platform_id' => $platform->id]);

        $this->assertTrue($platform->latestCrawlRun->is($newest));
    }

    /**
     * Test that the latest run relation ignores other platforms.
     */
    public function test_latest_crawl_run_is_scoped_to_its_platform(): void
    {
        $platform = Platform::factory()->create();
        $own = CrawlRun::factory()->succeeded()->create(['platform_id' => $platform->id]);
        CrawlRun::factory()->running()->create();

        $this->assertTrue($platform->latestCrawlRun->is($own));
    }

    /**
     * Test that eager loading the latest run does not query per platform.
     */
    public function test_eager_loading_latest_crawl_run_does_not_n_plus_one(): void
    {
        Platform::factory()->count(6)->create()->each(
            fn (Platform $platform) => CrawlRun::factory()->succeeded()->create(['platform_id' => $platform->id])
        );

        $queries = 0;
        \DB::listen(function () use (&$queries): void {
            $queries++;
        });

        Platform::query()->with('latestCrawlRun')->get()->each(
            fn (Platform $platform) => $platform->latestCrawlRun?->status
        );

        $this->assertSame(2, $queries);
    }
}
