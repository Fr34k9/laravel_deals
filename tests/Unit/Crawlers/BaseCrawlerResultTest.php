<?php

declare(strict_types=1);

namespace Tests\Unit\Crawlers;

use App\Crawlers\BaseCrawler;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use RuntimeException;
use Tests\TestCase;

class BaseCrawlerResultTest extends TestCase
{
    /** Faking the sleeps keeps these instant and makes the backoff assertable. */
    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();
        Log::spy();
    }

    protected function tearDown(): void
    {
        Sleep::fake(false);

        parent::tearDown();
    }

    /**
     * Create a concrete test crawler that extends BaseCrawler.
     */
    private function makeCrawler(array $config, int $retries = 1): BaseCrawler
    {
        return new class($config, $retries) extends BaseCrawler
        {
            public function __construct(array $config, int $retries)
            {
                parent::__construct($config);
                $this->retries = $retries;
            }
        };
    }

    /**
     * Test that a crawler which has not run yet reports nothing.
     */
    public function test_result_is_empty_before_crawling(): void
    {
        $result = $this->makeCrawler(['urls' => ['https://example.com/']])->result();

        $this->assertSame(0, $result->urlsAttempted);
        $this->assertSame(0, $result->urlsSucceeded);
        $this->assertSame(0, $result->urlsFailed);
        $this->assertSame(0, $result->dealsFound);
        $this->assertSame([], $result->failedUrls);
    }

    /**
     * Test that succeeded and failed urls are counted separately.
     */
    public function test_result_counts_succeeded_and_failed_urls(): void
    {
        Http::fake([
            'https://fail.example.com/*' => Http::sequence()
                ->pushFailedConnection('Proxy error')
                ->pushFailedConnection('Proxy error'),
            'https://ok.example.com/*' => Http::response('<body><h1>Test Deal</h1></body>'),
        ]);

        $crawler = $this->makeCrawler([
            'urls' => ['https://fail.example.com/', 'https://ok.example.com/'],
            'regex' => ['title' => '/<h1>([^<]*)<\/h1>/s'],
        ]);

        $crawler->crawlDeals();
        $result = $crawler->result();

        $this->assertSame(2, $result->urlsAttempted);
        $this->assertSame(1, $result->urlsSucceeded);
        $this->assertSame(1, $result->urlsFailed);
        $this->assertSame('https://fail.example.com/', $result->failedUrls[0]->url);
    }

    /**
     * Test that a url which exhausted its retries records how it failed.
     */
    public function test_result_records_a_retried_failure_with_its_reason(): void
    {
        Http::fake([
            'https://always-blocked.example.com/*' => Http::sequence()
                ->pushStatus(403)
                ->pushStatus(403)
                ->pushStatus(403),
        ]);

        $crawler = $this->makeCrawler([
            'urls' => ['https://always-blocked.example.com/'],
            'regex' => ['title' => '/<h1>([^<]*)<\/h1>/s'],
        ], retries: 2);

        $crawler->crawlDeals();
        $failure = $crawler->result()->failedUrls[0];

        $this->assertSame('HTTP 403', $failure->reason);
        $this->assertSame(403, $failure->status);
        $this->assertSame(3, $failure->attempts);
        $this->assertTrue($failure->retryable);
    }

    /**
     * Test that a permanent failure is recorded without burning retries.
     */
    public function test_result_records_a_permanent_failure_without_retrying(): void
    {
        Http::fake([
            'https://gone.example.com/*' => Http::response('Not Found', 404),
        ]);

        $crawler = $this->makeCrawler([
            'urls' => ['https://gone.example.com/'],
            'regex' => ['title' => '/<h1>([^<]*)<\/h1>/s'],
        ], retries: 3);

        $crawler->crawlDeals();
        $failure = $crawler->result()->failedUrls[0];

        Http::assertSentCount(1);
        $this->assertSame('HTTP 404', $failure->reason);
        $this->assertSame(1, $failure->attempts);
        $this->assertFalse($failure->retryable);
    }

    /**
     * Test that a connection failure records its reason without a status code.
     */
    public function test_result_records_a_connection_failure_without_a_status(): void
    {
        Http::fake([
            'https://down.example.com/*' => Http::sequence()
                ->pushFailedConnection('Proxy error')
                ->pushFailedConnection('Proxy error'),
        ]);

        $crawler = $this->makeCrawler([
            'urls' => ['https://down.example.com/'],
            'regex' => ['title' => '/<h1>([^<]*)<\/h1>/s'],
        ]);

        $crawler->crawlDeals();
        $failure = $crawler->result()->failedUrls[0];

        $this->assertNull($failure->status);
        $this->assertStringContainsString('connection error', $failure->reason);
    }

    /**
     * Test that every parsed deal is counted, before validation drops any.
     */
    public function test_result_counts_raw_parsed_deals(): void
    {
        Http::fake([
            'https://one.example.com/*' => Http::response('<body><h1>First Deal</h1></body>'),
            'https://two.example.com/*' => Http::response('<body><h1>Second Deal</h1></body>'),
        ]);

        $crawler = $this->makeCrawler([
            'urls' => ['https://one.example.com/', 'https://two.example.com/'],
            'regex' => ['title' => '/<h1>([^<]*)<\/h1>/s'],
        ]);

        $crawler->crawlDeals();

        $this->assertSame(2, $crawler->result()->dealsFound);
    }

    /**
     * Test that the counters gathered before an unexpected exception survive it.
     *
     * This is the whole reason the result accumulates on the instance instead of being returned:
     * a run that blew up halfway still has to be able to say how far it got.
     */
    public function test_result_survives_an_exception_mid_crawl(): void
    {
        Http::fake([
            'https://ok.example.com/*' => Http::response('<body><h1>Test Deal</h1></body>'),
            'https://boom.example.com/*' => fn () => throw new RuntimeException('boom'),
        ]);

        $crawler = $this->makeCrawler([
            'urls' => ['https://ok.example.com/', 'https://boom.example.com/'],
            'regex' => ['title' => '/<h1>([^<]*)<\/h1>/s'],
        ]);

        try {
            $crawler->crawlDeals();
            $this->fail('The exception should not have been swallowed.');
        } catch (RuntimeException) {
            // Expected: genuine bugs must reach the job.
        }

        $result = $crawler->result();

        $this->assertSame(2, $result->urlsAttempted);
        $this->assertSame(1, $result->urlsSucceeded);
        $this->assertSame(1, $result->dealsFound);
    }
}
