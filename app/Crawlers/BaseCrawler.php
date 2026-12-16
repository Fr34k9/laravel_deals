<?php

declare(strict_types=1);

namespace App\Crawlers;

use App\Contracts\CrawlerInterface;
use App\Data\CrawlResultData;
use App\Data\DealData;
use App\Data\UrlFailureData;
use App\Models\Deal;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Spatie\DiscordAlerts\Facades\DiscordAlert;

abstract class BaseCrawler implements CrawlerInterface
{
    public object $config;

    protected bool $debug = false;

    protected int $urlsAttempted = 0;

    protected int $urlsSucceeded = 0;

    protected int $dealsFound = 0;

    protected int $dealsCreated = 0;

    protected int $dealsUpdated = 0;

    /** @var list<UrlFailureData> */
    protected array $failedUrls = [];

    protected int $retries = 3;

    /**
     * Digitec and Galaxus answer a blocked request with a 403 captcha page, which a retry over a
     * fresh proxy exit ip usually clears. 407 is excluded on purpose: bad proxy credentials are a
     * misconfiguration and should surface, not burn every attempt on every run.
     *
     * @var list<int>
     */
    protected const RETRYABLE_STATUS_CODES = [403, 408, 425, 429, 500, 502, 503, 504, 520, 521, 522, 523, 524];

    protected int $retryBaseDelayMs = 2000;

    protected int $retryMaxDelayMs = 10000;

    protected int $urlDelayMs = 1000;

    /**
     * Realistic, internally-consistent desktop browser header sets. Each entry mirrors what
     * that exact browser actually sends (e.g. Firefox never sends `sec-ch-ua`), so mixing
     * fields across entries would itself look like a spoofed/incomplete browser.
     *
     * @var list<array<string, string>>
     */
    private const BROWSER_HEADER_PROFILES = [
        [
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36',
            'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8',
            'Accept-Language' => 'de-CH,de;q=0.9,en;q=0.8',
            'Accept-Encoding' => 'gzip, deflate, br',
            'sec-ch-ua' => '"Not/A)Brand";v="8", "Chromium";v="126", "Google Chrome";v="126"',
            'sec-ch-ua-mobile' => '?0',
            'sec-ch-ua-platform' => '"Windows"',
            'sec-fetch-dest' => 'document',
            'sec-fetch-mode' => 'navigate',
            'sec-fetch-site' => 'none',
            'sec-fetch-user' => '?1',
            'Upgrade-Insecure-Requests' => '1',
        ],
        [
            'User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/125.0.0.0 Safari/537.36',
            'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8',
            'Accept-Language' => 'de-CH,de;q=0.9,en;q=0.8',
            'Accept-Encoding' => 'gzip, deflate, br',
            'sec-ch-ua' => '"Not/A)Brand";v="8", "Chromium";v="125", "Google Chrome";v="125"',
            'sec-ch-ua-mobile' => '?0',
            'sec-ch-ua-platform' => '"macOS"',
            'sec-fetch-dest' => 'document',
            'sec-fetch-mode' => 'navigate',
            'sec-fetch-site' => 'none',
            'sec-fetch-user' => '?1',
            'Upgrade-Insecure-Requests' => '1',
        ],
        [
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:127.0) Gecko/20100101 Firefox/127.0',
            'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
            'Accept-Language' => 'de,en-US;q=0.7,en;q=0.3',
            'Accept-Encoding' => 'gzip, deflate, br',
            'Sec-Fetch-Dest' => 'document',
            'Sec-Fetch-Mode' => 'navigate',
            'Sec-Fetch-Site' => 'none',
            'Sec-Fetch-User' => '?1',
            'Upgrade-Insecure-Requests' => '1',
        ],
        [
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36 Edg/126.0.0.0',
            'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8',
            'Accept-Language' => 'de-CH,de;q=0.9,en;q=0.8',
            'Accept-Encoding' => 'gzip, deflate, br',
            'sec-ch-ua' => '"Microsoft Edge";v="126", "Chromium";v="126", "Not-A.Brand";v="99"',
            'sec-ch-ua-mobile' => '?0',
            'sec-ch-ua-platform' => '"Windows"',
            'sec-fetch-dest' => 'document',
            'sec-fetch-mode' => 'navigate',
            'sec-fetch-site' => 'none',
            'sec-fetch-user' => '?1',
            'Upgrade-Insecure-Requests' => '1',
        ],
    ];

    public function __construct(?array $config = null)
    {
        $this->config = (object) ($config ?? []);

        $this->debug = (bool) config('services.crawler.debug', false);
    }

    /**
     * Pick one complete, internally-consistent browser header profile at random.
     * Fields are never mixed across profiles — a Firefox UA paired with Chrome's `sec-ch-ua`
     * headers (or vice versa) is itself a bot-detection signal.
     *
     * @return array<string, string>
     */
    protected function randomBrowserHeaders(?string $referer = null): array
    {
        $profile = self::BROWSER_HEADER_PROFILES[array_rand(self::BROWSER_HEADER_PROFILES)];

        if ($referer) {
            $profile['Referer'] = $referer;

            /**
             * `none` means "typed url or bookmark", and a real browser sends no Referer with it,
             * so the pairing is itself a bot signal. Profiles differ in capitalisation.
             */
            foreach (array_keys($profile) as $header) {
                if (strcasecmp($header, 'sec-fetch-site') === 0) {
                    $profile[$header] = 'same-origin';
                }
            }
        }

        return $profile;
    }

    /**
     * A non-2xx response throws so the retry loop can react to it, rather than the parser being
     * handed a captcha page and reporting a successful crawl with zero deals.
     *
     * `Http::withHeaders()` builds a fresh Guzzle client per request, so each attempt gets a new
     * connection and therefore a new rotating-proxy exit ip. That is why a retry can succeed;
     * do not hoist this into a shared client.
     *
     * @param  array<string, string>  $headers
     *
     * @throws ConnectionException
     * @throws RequestException
     */
    protected function crawl(string $url, array $headers = []): string
    {
        $request = Http::withHeaders($headers)
            ->timeout(20)
            ->connectTimeout(10);

        $proxyUrl = $this->getProxyUrl();
        if ($proxyUrl) {
            $request->withOptions(['proxy' => $proxyUrl]);
        }

        $response = $request->get($url)->throw();

        return Str::between($response->body(), '<body>', '</body>');
    }

    /**
     * Config only, never `env()`: the previous fallback returned null once the config was cached,
     * so production crawled unproxied from the datacenter ip and was blocked for it.
     */
    protected function getProxyUrl(): ?string
    {
        if (isset($this->config->use_proxy) && ! $this->config->use_proxy) {
            return null;
        }

        $proxyUrl = trim((string) config('services.proxy.url'));

        if ($proxyUrl === '') {
            return null;
        }

        if (! str_contains($proxyUrl, '://')) {
            $proxyUrl = 'http://'.$proxyUrl;
        }

        return $proxyUrl;
    }

    protected function redactedProxy(?string $proxyUrl): string
    {
        if ($proxyUrl === null) {
            return 'none';
        }

        $parts = parse_url($proxyUrl);

        if (! is_array($parts) || ! isset($parts['host'])) {
            return 'unparseable';
        }

        return ($parts['scheme'] ?? 'http').'://'
            .(isset($parts['user']) || isset($parts['pass']) ? '***@' : '')
            .$parts['host']
            .(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    /**
     * Opt-in per attempt, so a retry never replays the fingerprint that was just blocked. Api
     * crawlers leave it off and keep exactly the headers they configured.
     *
     * @return array<string, string>
     */
    protected function requestHeaders(): array
    {
        /** @var array<string, string> $configured */
        $configured = (array) ($this->config->headers ?? []);

        if (! ($this->config->randomize_headers ?? false)) {
            return $configured;
        }

        return array_merge(
            $this->randomBrowserHeaders($this->config->referer ?? null),
            $configured
        );
    }

    /**
     * The digitec/galaxus payload returns `relativeUrl` values that already begin with a slash.
     */
    protected function absoluteUrl(string $base, string $relative): string
    {
        if ($relative === '') {
            return '';
        }

        return rtrim($base, '/').'/'.ltrim($relative, '/');
    }

    /**
     * Prepare crawled deals into DealData objects, applying cleaning and validation.
     * Deals that are already DealData instances are passed through with platform_id set.
     * Raw arrays from regex-based crawlers go through the full cleaning/conversion path.
     *
     * @param  array<string, list<DealData|array<string, mixed>>>  $urls
     * @return array<string, DealData[]>
     */
    protected function prepare_store(array $urls): array
    {
        $res = [];
        foreach ($urls as $url => $deals) {
            foreach ($deals as $deal) {
                // Already a DealData instance (from child crawlers with custom parsing)
                if ($deal instanceof DealData) {
                    $res[$url][] = $deal;

                    continue;
                }

                if (isset($deal['valid']) && empty($deal['valid'])) {
                    continue;
                }

                $productsLeft = $this->clean_product_count_left($deal['products_left'] ?? '100');
                if (isset($deal['invalid']) && ! empty($deal['invalid'])) {
                    $productsLeft = 0;
                }

                $deal_url = isset($deal['url']) && filter_var($deal['url'], FILTER_VALIDATE_URL) ? $deal['url'] : $url;

                $res[$url][] = new DealData(
                    platform_id: $this->config->id ?? null,
                    title: $this->clean($deal['title'] ?? ''),
                    subtitle: $this->clean($deal['subtitle'] ?? ''),
                    price: $this->clean_price($deal['price'] ?? '0'),
                    else_price: $this->clean_price($deal['else_price'] ?? '0'),
                    products_total: $this->clean_product_count_total($deal['products_total'] ?? '100'),
                    products_left: $productsLeft,
                    image: $this->image_prefix().$this->clean($deal['image'] ?? ''),
                    url: $deal_url,
                );
            }
        }

        return $res;
    }

    public function image_prefix(): string
    {
        return '';
    }

    public function clean_price(string|float|int $string): float
    {
        if (is_float($string) || is_int($string)) {
            return (float) $string;
        }

        $string = str_replace(['&#039;', '\'', 'CHF'], '', $string);

        return (float) filter_var($string, FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);
    }

    protected function clean_product_count_total(bool|string|int $string): int
    {
        $count = preg_replace('/[^0-9]/', '', (string) $string) ?: '100';

        return (int) $count;
    }

    protected function clean_product_count_left(bool|string|int $string): int
    {
        if ($string === '0' || $string === 0) {
            return 0;
        }

        $count = preg_replace('/[^0-9]/', '', (string) $string) ?: '100';

        return (int) $count;
    }

    /**
     * @param  array<string, DealData[]>  $dealsByUrl
     */
    public function store(array $dealsByUrl): void
    {
        if ($this->debug) {
            Log::debug('Deals before preparing', ['crawler' => class_basename($this), 'urls' => array_keys($dealsByUrl)]);
        }
        $preparedDealsByUrl = $this->prepare_store($dealsByUrl);
        if ($this->debug) {
            Log::debug('Deals before storing', ['crawler' => class_basename($this), 'urls' => array_keys($preparedDealsByUrl)]);
        }

        foreach ($preparedDealsByUrl as $deals) {
            foreach ($deals as $dealData) {
                $attributes = $dealData->toArray();
                $attributes['updated_at'] = now();

                /** @var Deal|null $existing_deal */
                $existing_deal = Deal::where('title', $dealData->title)
                    ->where('updated_at', '>', now()->subDay())
                    ->where('platform_id', $dealData->platform_id)
                    ->first();

                if ($existing_deal) {
                    if ($this->debug) {
                        Log::debug('Updating deal', ['title' => $dealData->title, 'platform_id' => $dealData->platform_id]);
                    }
                    $existing_deal->update($attributes);
                    $this->dealsUpdated++;
                } else {
                    if ($this->debug) {
                        Log::debug('Creating deal', ['title' => $dealData->title, 'platform_id' => $dealData->platform_id]);
                    }
                    $new_deal = Deal::create($attributes);
                    $this->dealsCreated++;
                    if ($new_deal) {
                        $this->sendDiscordMessage($new_deal);
                    }
                }

                if ($this->debug) {
                    Log::debug('Stored deal', $dealData->toArray());
                }
            }
        }
    }

    protected function searchRegex(string $string, ?string $regex): string|bool
    {
        if (empty($regex)) {
            return false;
        }

        preg_match($regex, $string, $matches);

        return $matches[1] ?? false;
    }

    protected function clean(string $string): string
    {
        return trim(preg_replace('/\s+/', ' ', $string));
    }

    /**
     * A snapshot of what this crawler instance has done so far.
     */
    public function result(): CrawlResultData
    {
        return new CrawlResultData(
            urlsAttempted: $this->urlsAttempted,
            urlsSucceeded: $this->urlsSucceeded,
            urlsFailed: count($this->failedUrls),
            dealsFound: $this->dealsFound,
            dealsCreated: $this->dealsCreated,
            dealsUpdated: $this->dealsUpdated,
            failedUrls: $this->failedUrls,
        );
    }

    /**
     * Remember a url the crawler gave up on, so the run can report it rather than skip it silently.
     *
     * Deliberately does not log: the callers have already logged with far more context.
     */
    private function recordUrlFailure(string $url, string $reason, ?int $status, int $attempts, bool $retryable): void
    {
        $this->failedUrls[] = new UrlFailureData(
            url: $url,
            reason: $reason,
            status: $status,
            attempts: $attempts,
            retryable: $retryable,
        );
    }

    /**
     * @return array<string, list<DealData|array<string, mixed>>>
     */
    public function crawlDeals(): array
    {
        $deals = [];
        $urls = $this->config->urls ?? [];
        $proxyLabel = $this->redactedProxy($this->getProxyUrl());

        Log::info('Crawler '.class_basename($this).' starting', [
            'platform_id' => $this->config->id ?? null,
            'urls' => count($urls),
            'proxy' => $proxyLabel,
            'retries' => $this->retries,
        ]);

        if ($this->debug) {
            Log::debug('Crawler proxy', ['proxy' => $proxyLabel]);
        }

        $isFirstUrl = true;
        foreach ($urls as $url) {
            if (! $isFirstUrl) {
                Sleep::for($this->urlDelayMs)->milliseconds();
            }
            $isFirstUrl = false;

            if ($this->debug) {
                Log::debug('Crawling url', ['url' => $url]);
            }

            $this->urlsAttempted++;

            $body = $this->crawlWithRetries($url, $proxyLabel);

            if ($body === null) {
                /** The failure has already been recorded by crawlWithRetries(). */
                continue;
            }

            $this->urlsSucceeded++;

            $parsed = ($this->config->multiple_products ?? false)
                ? $this->crawlMultipleDeals($body)
                : $this->crawlOneDeal($body);

            $this->dealsFound += count($parsed);
            $deals[$url] = $parsed;
        }

        return $deals;
    }

    /**
     * Each attempt draws a new fingerprint and a new proxy exit ip, so a retry looks like a
     * different client from a different address.
     */
    protected function crawlWithRetries(string $url, string $proxyLabel): ?string
    {
        $maxAttempts = $this->retries + 1;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $headers = $this->requestHeaders();
            $status = null;

            try {
                return $this->crawl($url, $headers);
            } catch (RequestException $e) {
                $status = $e->response->status();

                if (! in_array($status, static::RETRYABLE_STATUS_CODES, true)) {
                    Log::error("Crawl of {$url} returned HTTP {$status} and will not be retried", [
                        'status' => $status,
                        'attempt' => $attempt,
                        'proxy' => $proxyLabel,
                        'body_length' => strlen($e->response->body()),
                        'body_snippet' => Str::limit($e->response->body(), 300),
                    ]);

                    $this->recordUrlFailure($url, "HTTP {$status}", $status, $attempt, false);

                    return null;
                }

                $reason = "HTTP {$status}";
            } catch (ConnectionException $e) {
                $reason = 'connection error: '.$e->getMessage();
            }

            if ($attempt >= $maxAttempts) {
                Log::error("Crawl failed after {$attempt} attempts for {$url}: {$reason}", [
                    'proxy' => $proxyLabel,
                    'user_agent' => $headers['User-Agent'] ?? null,
                ]);

                $this->recordUrlFailure($url, $reason, $status, $attempt, true);

                return null;
            }

            Log::warning("Crawl attempt {$attempt} failed for {$url}: {$reason}. Retrying...", [
                'proxy' => $proxyLabel,
                'user_agent' => $headers['User-Agent'] ?? null,
            ]);

            Sleep::for($this->retryDelayMs($attempt))->milliseconds();
        }

        return null;
    }

    /**
     * The jitter keeps crawlers dispatched in the same scheduler tick from retrying in lockstep
     * against the same cdn.
     */
    protected function retryDelayMs(int $attempt): int
    {
        $delay = $this->retryBaseDelayMs * (2 ** ($attempt - 1));

        return min($delay, $this->retryMaxDelayMs) + random_int(0, 500);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function crawlOneDeal(string $html): array
    {
        $deal = [];
        $regexes = $this->config->regex ?? [];
        foreach ($regexes as $key => $regex) {
            $deal[$key] = $this->searchRegex($html, $regex);
        }

        return [$deal];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function crawlMultipleDeals(string $html): array
    {
        $multipleProductsRegex = $this->config->multiple_products ?? null;
        if (! $multipleProductsRegex) {
            return [];
        }

        preg_match_all($multipleProductsRegex, $html, $matches);

        $deals = [];
        foreach ($matches[1] as $deal_html) {
            $deal = [];
            $regexes = $this->config->regex ?? [];
            foreach ($regexes as $key => $regex) {
                $deal[$key] = $this->searchRegex($deal_html, $regex);
            }
            $deals[] = $deal;
        }

        return $deals;
    }

    private function sendDiscordMessage(Deal $deal): void
    {
        /** Not `env()`: that returns null once the config is cached, silencing every alert. */
        if (empty(config('discord-alerts.webhook_urls.default'))) {
            return;
        }

        if ($this->debug) {
            Log::debug('Sending Discord message for deal', ['title' => $deal->title]);
        }

        $discordPriceString = '**'.$deal->price.'.-** ';
        if ($deal->products_left > 0 && $deal->else_price > 0) {
            $discordPriceString .= ' / ~~'.$deal->else_price.'.-~~';
        }

        $appUrl = config('app.url', 'https://deals.fr34k.ch/');
        $discordDescription = $discordPriceString."\n[Alle Deals](".$appUrl.')';

        $discordImage = null;
        if (! empty($deal->image)) {
            $discordImage = [
                'url' => $deal->image,
            ];
        }

        DiscordAlert::message('', [
            [
                'title' => $deal->subtitle ?? '',
                'description' => $discordDescription,
                'image' => $discordImage,
                'color' => rand(0, 1) ? '#ef5350' : '#409fff',
                'author' => [
                    'name' => $deal->title ?? '',
                    'url' => $deal->url ?? $appUrl,
                ],
            ],
        ]);
    }
}
