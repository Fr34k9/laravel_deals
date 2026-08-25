<?php

declare(strict_types=1);

namespace Tests\Unit\Crawlers;

use App\Crawlers\BaseCrawler;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class BaseCrawlerTest extends TestCase
{
    /** Faking the sleeps keeps these instant and makes the backoff assertable. */
    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();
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

    private function makeHeaderProbe(): object
    {
        return new class extends BaseCrawler
        {
            public function __construct()
            {
                parent::__construct([]);
            }

            public function headers(?string $referer = null): array
            {
                return $this->randomBrowserHeaders($referer);
            }
        };
    }

    private function makeInternalsProbe(array $config = []): object
    {
        return new class($config) extends BaseCrawler
        {
            public function __construct(array $config)
            {
                parent::__construct($config);
            }

            public function proxy(): ?string
            {
                return $this->getProxyUrl();
            }

            public function delay(int $attempt): int
            {
                return $this->retryDelayMs($attempt);
            }
        };
    }

    /** Deterministic headers, so rotation is asserted exactly rather than hoping two random draws differ. */
    private function makeFingerprintProbe(array $config, int $retries): BaseCrawler
    {
        return new class($config, $retries) extends BaseCrawler
        {
            public int $headerDraws = 0;

            public function __construct(array $config, int $retries)
            {
                parent::__construct($config);
                $this->retries = $retries;
            }

            protected function randomBrowserHeaders(?string $referer = null): array
            {
                $this->headerDraws++;

                return ['User-Agent' => 'probe-agent-'.$this->headerDraws];
            }
        };
    }

    public function test_random_browser_headers_are_internally_consistent(): void
    {
        $probe = $this->makeHeaderProbe();

        for ($i = 0; $i < 30; $i++) {
            $headers = $probe->headers();

            $this->assertArrayHasKey('User-Agent', $headers);
            $this->assertArrayHasKey('Accept-Language', $headers);

            // A Chromium-based UA must carry sec-ch-ua headers; Firefox never sends them.
            $isChromium = str_contains($headers['User-Agent'], 'Chrome') || str_contains($headers['User-Agent'], 'Edg/');
            $isFirefox = str_contains($headers['User-Agent'], 'Firefox');

            if ($isChromium) {
                $this->assertArrayHasKey('sec-ch-ua', $headers);
                $this->assertArrayHasKey('sec-ch-ua-platform', $headers);
            }

            if ($isFirefox) {
                $this->assertArrayNotHasKey('sec-ch-ua', $headers);
            }
        }
    }

    public function test_random_browser_headers_include_referer_when_given(): void
    {
        $probe = $this->makeHeaderProbe();

        $headers = $probe->headers('https://example.com/');

        $this->assertEquals('https://example.com/', $headers['Referer']);
    }

    public function test_random_browser_headers_report_same_origin_when_referer_is_given(): void
    {
        $probe = $this->makeHeaderProbe();

        for ($i = 0; $i < 30; $i++) {
            $headers = $probe->headers('https://example.com/');

            // The key is lower-cased on the Chromium profiles and title-cased on Firefox.
            $secFetchSite = $headers['sec-fetch-site'] ?? $headers['Sec-Fetch-Site'] ?? null;

            $this->assertEquals('same-origin', $secFetchSite);
        }
    }

    public function test_random_browser_headers_report_none_without_a_referer(): void
    {
        $probe = $this->makeHeaderProbe();

        for ($i = 0; $i < 30; $i++) {
            $headers = $probe->headers();

            $secFetchSite = $headers['sec-fetch-site'] ?? $headers['Sec-Fetch-Site'] ?? null;

            $this->assertEquals('none', $secFetchSite);
        }
    }

    public function test_crawl_continues_to_next_url_after_all_retries_fail(): void
    {
        Http::fake([
            'https://fail.example.com/*' => Http::sequence()
                ->pushFailedConnection('Proxy error')
                ->pushFailedConnection('Proxy error'),
            'https://ok.example.com/*' => Http::response('<body><h1>Test Deal</h1></body>'),
        ]);

        Log::spy();

        $crawler = $this->makeCrawler([
            'urls' => ['https://fail.example.com/', 'https://ok.example.com/'],
            'regex' => ['title' => '/<h1>([^<]*)<\/h1>/s'],
        ]);

        $deals = $crawler->crawlDeals();

        // The failed URL should be skipped, successful URL should have deals
        $this->assertArrayNotHasKey('https://fail.example.com/', $deals);
        $this->assertArrayHasKey('https://ok.example.com/', $deals);
        $this->assertEquals('Test Deal', $deals['https://ok.example.com/'][0]['title']);

        Log::shouldHaveReceived('warning')->once();
        Log::shouldHaveReceived('error')->once();
    }

    public function test_crawl_succeeds_on_retry(): void
    {
        Http::fake([
            'https://retry.example.com/*' => Http::sequence()
                ->pushFailedConnection('Proxy error')
                ->push('<body><h1>Recovered Deal</h1></body>'),
        ]);

        Log::spy();

        $crawler = $this->makeCrawler([
            'urls' => ['https://retry.example.com/'],
            'regex' => ['title' => '/<h1>([^<]*)<\/h1>/s'],
        ]);

        $deals = $crawler->crawlDeals();

        $this->assertArrayHasKey('https://retry.example.com/', $deals);
        $this->assertEquals('Recovered Deal', $deals['https://retry.example.com/'][0]['title']);

        Log::shouldHaveReceived('warning')->once();
        Log::shouldNotHaveReceived('error');
    }

    public function test_retries_property_controls_retry_count(): void
    {
        Http::fake([
            'https://multi-retry.example.com/*' => Http::sequence()
                ->pushFailedConnection('Fail 1')
                ->pushFailedConnection('Fail 2')
                ->push('<body><h1>Third Try</h1></body>'),
        ]);

        Log::spy();

        $crawler = $this->makeCrawler([
            'urls' => ['https://multi-retry.example.com/'],
            'regex' => ['title' => '/<h1>([^<]*)<\/h1>/s'],
        ], retries: 2);

        $deals = $crawler->crawlDeals();

        $this->assertArrayHasKey('https://multi-retry.example.com/', $deals);
        $this->assertEquals('Third Try', $deals['https://multi-retry.example.com/'][0]['title']);

        Log::shouldHaveReceived('warning')->twice();
        Log::shouldNotHaveReceived('error');
    }

    public function test_proxy_url_is_read_from_config(): void
    {
        config()->set('services.proxy.url', 'user-rotate:secret@p.webshare.io:80');

        $probe = $this->makeInternalsProbe();

        // Was read via env(), which returns null once the config is cached.
        $this->assertEquals('http://user-rotate:secret@p.webshare.io:80', $probe->proxy());
    }

    public function test_proxy_url_keeps_an_explicit_scheme(): void
    {
        config()->set('services.proxy.url', 'socks5://proxy.example.com:1080');

        $this->assertEquals('socks5://proxy.example.com:1080', $this->makeInternalsProbe()->proxy());
    }

    public function test_proxy_url_is_null_when_config_is_empty(): void
    {
        config()->set('services.proxy.url', null);
        $this->assertNull($this->makeInternalsProbe()->proxy());

        config()->set('services.proxy.url', '   ');
        $this->assertNull($this->makeInternalsProbe()->proxy());
    }

    public function test_proxy_is_skipped_when_crawler_opts_out(): void
    {
        config()->set('services.proxy.url', 'user:secret@p.webshare.io:80');

        $this->assertNull($this->makeInternalsProbe(['use_proxy' => false])->proxy());
    }

    public function test_forbidden_response_is_retried_and_recovers(): void
    {
        // The production symptom: a 403 captcha page was parsed as a crawl with no deals.
        Http::fake([
            'https://blocked.example.com/*' => Http::sequence()
                ->pushStatus(403)
                ->push('<body><h1>Recovered Deal</h1></body>'),
        ]);

        Log::spy();

        $crawler = $this->makeCrawler([
            'urls' => ['https://blocked.example.com/'],
            'regex' => ['title' => '/<h1>([^<]*)<\/h1>/s'],
        ]);

        $deals = $crawler->crawlDeals();

        $this->assertEquals('Recovered Deal', $deals['https://blocked.example.com/'][0]['title']);
        Http::assertSentCount(2);
        Sleep::assertSleptTimes(1);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_service_unavailable_response_is_retried(): void
    {
        Http::fake([
            'https://flaky.example.com/*' => Http::sequence()
                ->pushStatus(503)
                ->push('<body><h1>Recovered Deal</h1></body>'),
        ]);

        Log::spy();

        $crawler = $this->makeCrawler([
            'urls' => ['https://flaky.example.com/'],
            'regex' => ['title' => '/<h1>([^<]*)<\/h1>/s'],
        ]);

        $deals = $crawler->crawlDeals();

        $this->assertEquals('Recovered Deal', $deals['https://flaky.example.com/'][0]['title']);
        Http::assertSentCount(2);
    }

    public function test_forbidden_response_gives_up_after_all_retries(): void
    {
        Http::fake([
            'https://always-blocked.example.com/*' => Http::sequence()
                ->pushStatus(403)
                ->pushStatus(403)
                ->pushStatus(403),
        ]);

        Log::spy();

        $crawler = $this->makeCrawler([
            'urls' => ['https://always-blocked.example.com/'],
            'regex' => ['title' => '/<h1>([^<]*)<\/h1>/s'],
        ], retries: 2);

        $deals = $crawler->crawlDeals();

        $this->assertArrayNotHasKey('https://always-blocked.example.com/', $deals);
        Http::assertSentCount(3);
        Log::shouldHaveReceived('warning')->twice();
        Log::shouldHaveReceived('error')->once();
    }

    public function test_not_found_response_is_not_retried(): void
    {
        // A 404 is permanent; retrying it every run would only bury the fact that the page moved.
        Http::fake([
            'https://gone.example.com/*' => Http::response('Not Found', 404),
        ]);

        Log::spy();

        $crawler = $this->makeCrawler([
            'urls' => ['https://gone.example.com/'],
            'regex' => ['title' => '/<h1>([^<]*)<\/h1>/s'],
        ], retries: 3);

        $deals = $crawler->crawlDeals();

        $this->assertArrayNotHasKey('https://gone.example.com/', $deals);
        Http::assertSentCount(1);
        Sleep::assertNeverSlept();
        Log::shouldHaveReceived('error')->once();
        Log::shouldNotHaveReceived('warning');
    }

    public function test_each_attempt_draws_fresh_browser_headers(): void
    {
        Http::fake([
            'https://rotate.example.com/*' => Http::sequence()
                ->pushStatus(403)
                ->pushStatus(403)
                ->push('<body><h1>Recovered Deal</h1></body>'),
        ]);

        Log::spy();

        $crawler = $this->makeFingerprintProbe([
            'urls' => ['https://rotate.example.com/'],
            'regex' => ['title' => '/<h1>([^<]*)<\/h1>/s'],
            'randomize_headers' => true,
        ], retries: 2);

        $crawler->crawlDeals();

        // The profile used to be drawn once in the constructor, so retries replayed a blocked fingerprint.
        $this->assertEquals(3, $crawler->headerDraws);

        $sentAgents = [];
        Http::assertSent(function ($request) use (&$sentAgents) {
            $sentAgents[] = $request->header('User-Agent')[0];

            return true;
        });

        $this->assertEquals(['probe-agent-1', 'probe-agent-2', 'probe-agent-3'], $sentAgents);
    }

    public function test_configured_headers_are_not_randomised(): void
    {
        Http::fake(['https://api.example.com/*' => Http::response('<body><h1>Deal</h1></body>')]);

        Log::spy();

        $crawler = $this->makeCrawler([
            'urls' => ['https://api.example.com/'],
            'regex' => ['title' => '/<h1>([^<]*)<\/h1>/s'],
            'headers' => ['Accept-language' => 'de_DE'],
        ]);

        $crawler->crawlDeals();

        // Guards the api-style crawlers (Twentymin) from having a browser profile forced on them.
        Http::assertSent(fn ($request) => $request->header('Accept-language')[0] === 'de_DE'
            && $request->header('sec-ch-ua') === []);
    }

    public function test_configured_headers_win_over_the_random_profile(): void
    {
        Http::fake(['https://mixed.example.com/*' => Http::response('<body><h1>Deal</h1></body>')]);

        Log::spy();

        $crawler = $this->makeCrawler([
            'urls' => ['https://mixed.example.com/'],
            'regex' => ['title' => '/<h1>([^<]*)<\/h1>/s'],
            'randomize_headers' => true,
            'headers' => ['Accept-Language' => 'fr-CH'],
        ]);

        $crawler->crawlDeals();

        Http::assertSent(fn ($request) => $request->header('Accept-Language')[0] === 'fr-CH'
            && str_contains($request->header('User-Agent')[0], 'Mozilla/5.0'));
    }

    public function test_retry_backoff_grows_exponentially_and_is_capped(): void
    {
        $probe = $this->makeInternalsProbe();

        // Jitter of up to 500ms is added on top of each step.
        $this->assertGreaterThanOrEqual(2000, $probe->delay(1));
        $this->assertLessThanOrEqual(2500, $probe->delay(1));

        $this->assertGreaterThanOrEqual(4000, $probe->delay(2));
        $this->assertLessThanOrEqual(4500, $probe->delay(2));

        $this->assertGreaterThanOrEqual(8000, $probe->delay(3));
        $this->assertLessThanOrEqual(8500, $probe->delay(3));

        $this->assertLessThanOrEqual(10500, $probe->delay(8));
    }

    public function test_politeness_delay_happens_between_urls_only(): void
    {
        Http::fake(['*' => Http::response('<body><h1>Deal</h1></body>')]);

        Log::spy();

        $crawler = $this->makeCrawler([
            'urls' => ['https://one.example.com/', 'https://two.example.com/'],
            'regex' => ['title' => '/<h1>([^<]*)<\/h1>/s'],
        ]);

        $crawler->crawlDeals();

        Sleep::assertSleptTimes(1);
        Sleep::assertSlept(fn ($duration) => (int) $duration->totalMilliseconds === 1000);
    }

    public function test_crawl_start_is_logged_with_a_redacted_proxy(): void
    {
        config()->set('services.proxy.url', 'user-rotate:supersecret@p.webshare.io:80');

        Http::fake(['*' => Http::response('<body><h1>Deal</h1></body>')]);

        Log::spy();

        $this->makeCrawler([
            'urls' => ['https://one.example.com/'],
            'regex' => ['title' => '/<h1>([^<]*)<\/h1>/s'],
        ])->crawlDeals();

        Log::shouldHaveReceived('info')
            ->once()
            ->with(
                \Mockery::pattern('/starting/'),
                \Mockery::on(fn (array $context) => $context['proxy'] === 'http://***@p.webshare.io:80')
            );
    }

    public function test_unexpected_exceptions_are_not_swallowed(): void
    {
        Http::fake(['*' => fn () => throw new \RuntimeException('boom')]);

        Log::spy();

        $crawler = $this->makeCrawler([
            'urls' => ['https://boom.example.com/'],
            'regex' => ['title' => '/<h1>([^<]*)<\/h1>/s'],
        ]);

        // Only http failures are retried; a genuine bug must reach CrawlJob.
        $this->expectException(\RuntimeException::class);

        $crawler->crawlDeals();
    }
}
