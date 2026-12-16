<?php

declare(strict_types=1);

namespace App\Crawlers;

use App\Data\DealData;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

abstract class DigitecGalaxusCrawler extends BaseCrawler
{
    private const IMAGE_BASE_URL = 'https://static01.galaxus.com';

    abstract protected function baseUrl(): string;

    abstract protected function defaultPlatformId(): int;

    public function __construct(?array $config = null)
    {
        /**
         * Do not enable `randomize_headers` here: Digitec/Galaxus sit behind Akamai Bot Manager,
         * which rejects spoofed Chrome/Firefox/Edge User-Agent headers sent over PHP/libcurl's TLS
         * stack with HTTP 403. Default Guzzle headers with Accept-Language succeed reliably.
         */
        $config = array_merge([
            'id' => $this->defaultPlatformId(),
            'urls' => [
                $this->baseUrl().'/de/daily-deal',
            ],
            'multiple_products' => true,
            'headers' => [
                'Accept-Language' => 'de-CH,de;q=0.9',
            ],
        ], $config ?? []);

        parent::__construct($config);
    }

    /**
     * @return DealData[]
     */
    protected function crawlMultipleDeals(string $html): array
    {
        $data = $this->extractPreloadedData($html);
        if ($data === null) {
            return [];
        }

        $dailyDealProducts = $data['dailyDealProducts'] ?? [];
        if ($dailyDealProducts !== []) {
            return $this->mapProductItems($dailyDealProducts, 'product');
        }

        if (! empty($data['currentAdventCalendar'])) {
            return $this->crawlAdventCalendar($data['currentAdventCalendar']);
        }

        return [];
    }

    /**
     * During December (Dec 1–24), `/de/daily-deal` 307-redirects to `/de` where
     * `currentAdventCalendar` is present without its `days` list. Fetch `/de/adventcalendar`
     * only in that case so Jan–Nov crawls never hit a dead seasonal route.
     *
     * @param  array<string, mixed>  $calendar
     * @return DealData[]
     */
    private function crawlAdventCalendar(array $calendar): array
    {
        $days = $calendar['days'] ?? null;

        if (! is_array($days)) {
            $adventUrl = $this->baseUrl().'/de/adventcalendar';
            $proxyLabel = $this->redactedProxy($this->getProxyUrl());

            Sleep::for($this->urlDelayMs)->milliseconds();
            $this->urlsAttempted++;

            $adventHtml = $this->crawlWithRetries($adventUrl, $proxyLabel);
            if ($adventHtml === null) {
                return [];
            }

            $this->urlsSucceeded++;

            $adventData = $this->extractPreloadedData($adventHtml);
            $days = $adventData['currentAdventCalendar']['days'] ?? [];
        }

        $deals = [];
        foreach ($days as $day) {
            if (! is_array($day) || empty($day['isToday'])) {
                continue;
            }

            $edges = $day['products']['edges'] ?? [];
            $deals = array_merge($deals, $this->mapProductItems($edges, 'node'));
        }

        return $deals;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function extractPreloadedData(string $html): ?array
    {
        preg_match('/<script id="__NEXT_DATA__" type="application\/json"[^>]*>(.*?)<\/script>/s', $html, $matches);
        $json = $matches[1] ?? null;

        if (! $json) {
            Log::warning(class_basename($this).': __NEXT_DATA__ script not found in response (likely bot-blocked or page structure changed)', [
                'html_length' => strlen($html),
                'html_snippet' => Str::limit($html, 300),
            ]);

            return null;
        }

        $response = json_decode($json, true);

        return $response['props']['pageProps']['preloadedQuery']['rawResponse']['data'] ?? [];
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return DealData[]
     */
    private function mapProductItems(array $items, string $productKey): array
    {
        $deals = [];

        foreach ($items as $item) {
            $product = $item[$productKey] ?? null;
            if (! is_array($product)) {
                continue;
            }

            $deal = $this->mapProductToDeal($product);
            if ($deal !== null) {
                $deals[] = $deal;
            }
        }

        return $deals;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function mapProductToDeal(array $data): ?DealData
    {
        $productsTotal = (int) ($data['salesInformation']['numberOfItems'] ?? 100);
        $productsSold = (int) ($data['salesInformation']['numberOfItemsSold'] ?? 0);
        $productsLeft = $productsTotal - $productsSold;

        if ($productsLeft <= 0) {
            return null;
        }

        $previewImage = (string) ($data['previewImage']['relativeUrl'] ?? '');

        return new DealData(
            platform_id: $this->config->id ?? null,
            title: trim(($data['brand']['name'] ?? '').' '.($data['name'] ?? '')),
            subtitle: (string) ($data['nameExtensions']['properties'] ?? ''),
            price: (float) ($data['price']['amountInclusive'] ?? 0),
            else_price: (float) ($data['insteadOfPrice']['price']['amountInclusive'] ?? 0),
            products_total: $productsTotal,
            products_left: $productsLeft,
            image: $previewImage === ''
                ? ''
                : $this->absoluteUrl(self::IMAGE_BASE_URL, $previewImage).'_720.avif',
            url: $this->absoluteUrl($this->baseUrl(), (string) ($data['relativeUrl'] ?? '')),
        );
    }
}
