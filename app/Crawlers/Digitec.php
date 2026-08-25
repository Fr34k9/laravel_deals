<?php

declare(strict_types=1);

namespace App\Crawlers;

use App\Data\DealData;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class Digitec extends BaseCrawler
{
    private const BASE_URL = 'https://www.digitec.ch';

    private const IMAGE_BASE_URL = 'https://static01.galaxus.com';

    public function __construct(?array $config = null)
    {
        $config = array_merge([
            'id' => 4,
            'urls' => [
                self::BASE_URL.'/de/daily-deal',
            ],
            'multiple_products' => true,
            'randomize_headers' => true,
            'referer' => self::BASE_URL.'/',
        ], $config ?? []);

        parent::__construct($config);
    }

    /**
     * @return DealData[]
     */
    protected function crawlMultipleDeals(string $html): array
    {
        preg_match('/<script id="__NEXT_DATA__" type="application\/json" [^>]*>(.*?)<\/script>/s', $html, $matches);
        $json = $matches[1] ?? null;
        if (! $json) {
            Log::warning('Digitec: __NEXT_DATA__ script not found in response (likely bot-blocked or page structure changed)', [
                'html_length' => strlen($html),
                'html_snippet' => Str::limit($html, 300),
            ]);

            return [];
        }

        $response = json_decode($json, true);
        $dailyDealProducts = $response['props']['pageProps']['preloadedQuery']['rawResponse']['data']['dailyDealProducts'] ?? [];

        $deals = [];
        foreach ($dailyDealProducts as $item) {
            $data = $item['product'] ?? null;
            if (! $data) {
                continue;
            }

            $productsTotal = (int) ($data['salesInformation']['numberOfItems'] ?? 100);
            $productsSold = (int) ($data['salesInformation']['numberOfItemsSold'] ?? 0);
            $productsLeft = $productsTotal - $productsSold;

            if ($productsLeft <= 0) {
                continue;
            }

            $previewImage = $data['previewImage']['relativeUrl'] ?? '';

            $deals[] = new DealData(
                platform_id: $this->config->id ?? null,
                title: ($data['brand']['name'] ?? '').' '.($data['name'] ?? ''),
                subtitle: $data['nameExtensions']['properties'] ?? '',
                price: (float) ($data['price']['amountInclusive'] ?? 0),
                else_price: (float) ($data['insteadOfPrice']['price']['amountInclusive'] ?? 0),
                products_total: $productsTotal,
                products_left: $productsLeft,
                image: $previewImage === ''
                    ? ''
                    : $this->absoluteUrl(self::IMAGE_BASE_URL, $previewImage).'_720.avif',
                url: $this->absoluteUrl(self::BASE_URL, $data['relativeUrl'] ?? ''),
            );
        }

        return $deals;
    }
}
