<?php

declare(strict_types=1);

namespace Tests\Feature\Crawlers;

use App\Crawlers\BaseCrawler;
use App\Models\Deal;
use App\Models\Platform;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CrawlerStoreTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        /** Keeps store() from reaching for a webhook when it creates a deal. */
        config()->set('discord-alerts.webhook_urls.default', null);
    }

    /**
     * Create a concrete test crawler that extends BaseCrawler.
     */
    private function makeCrawler(array $config): BaseCrawler
    {
        return new class($config) extends BaseCrawler
        {
            public function __construct(array $config)
            {
                parent::__construct($config);
            }
        };
    }

    /**
     * Build the raw shape a regex crawler hands to store().
     */
    private function rawDeal(string $title, array $overrides = []): array
    {
        return array_merge([
            'title' => $title,
            'subtitle' => 'Subtitle',
            'price' => '10',
            'else_price' => '20',
            'products_total' => '100',
            'products_left' => '50',
            'image' => 'image.png',
            'url' => 'https://example.com/deal',
        ], $overrides);
    }

    /**
     * Test that created and updated deals are counted separately.
     */
    public function test_store_counts_created_and_updated_deals(): void
    {
        $platform = Platform::factory()->create();

        Deal::factory()->create([
            'platform_id' => $platform->id,
            'title' => 'Existing Deal',
            'updated_at' => now(),
        ]);

        $crawler = $this->makeCrawler(['id' => $platform->id]);

        $crawler->store(['https://example.com/' => [
            $this->rawDeal('Existing Deal'),
            $this->rawDeal('Brand New Deal'),
        ]]);

        $result = $crawler->result();

        $this->assertSame(1, $result->dealsUpdated);
        $this->assertSame(1, $result->dealsCreated);
        $this->assertDatabaseHas('deals', ['title' => 'Brand New Deal', 'platform_id' => $platform->id]);
    }

    /**
     * Test that a deal older than the dedup window is treated as a new one.
     */
    public function test_store_treats_a_stale_deal_as_a_new_one(): void
    {
        $platform = Platform::factory()->create();

        Deal::factory()->create([
            'platform_id' => $platform->id,
            'title' => 'Old Deal',
            'updated_at' => now()->subDays(2),
        ]);

        $crawler = $this->makeCrawler(['id' => $platform->id]);

        $crawler->store(['https://example.com/' => [$this->rawDeal('Old Deal')]]);

        $this->assertSame(1, $crawler->result()->dealsCreated);
        $this->assertSame(0, $crawler->result()->dealsUpdated);
    }

    /**
     * Test that deals dropped by validation are never counted as stored.
     */
    public function test_store_does_not_count_deals_filtered_out_by_validation(): void
    {
        $platform = Platform::factory()->create();

        $crawler = $this->makeCrawler(['id' => $platform->id]);

        $crawler->store(['https://example.com/' => [
            $this->rawDeal('Kept Deal'),
            $this->rawDeal('Dropped Deal', ['valid' => false]),
        ]]);

        $result = $crawler->result();

        $this->assertSame(1, $result->dealsCreated);
        $this->assertSame(0, $result->dealsUpdated);
        $this->assertDatabaseMissing('deals', ['title' => 'Dropped Deal']);
    }
}
