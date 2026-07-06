<?php

declare(strict_types=1);

namespace App\Crawlers;

use App\Data\DealData;

class Blick extends BaseCrawler
{
    public function __construct(?array $config = null)
    {
        $config = array_merge([
            'id' => 2,
            'urls' => [
                'https://box.blick.ch/deals',
            ],
            'multiple_products' => true,
            'regex' => [
                'title' => '/<span class="deal__name">([^<]*)<\/span>/s',
                'subtitle' => '/deal__name">[^<]*<\/span>[^<]*<\/h2>[^<]*<p class="font-size-h4">([^<]*)<\/p>/s',
                'price' => '/data-dealprice>A?b? ?CHF ([^<]*)<\/span>/s',
                'else_price' => '/data-dealregularprice>CHF ([^<]*)<\/span>/s',
                'products_left' => '/dealstripe__amount"*>([^<\%]*)\%?<\/span>/s',
                'image' => '/data-dealproductimage>.*?<source type="image\/webp" srcset="[^,]*, ([^ ]*) 2x"/s',
                'url' => '/deal__link--overlay" href="([^"]*)" target/s',
                'invalid' => '/(<h2> ?Aktuell gibt es hier keinen Deal<\/h2>)/s',
                'valid' => '/(<span class="visually-hidden">Brack Logo rot transparent RGB<\/span>)/s',
            ],
        ], $config ?? []);

        parent::__construct($config);
    }

    public function image_prefix(): string
    {
        return 'https://box.blick.ch';
    }

    /**
     * The page lists deals as sibling `<li class="deals__item">` elements that themselves
     * contain nested `<li>` tags, so a single non-greedy regex across the whole page mis-aligns
     * deal boundaries. Slicing from one item's start to the next item's start keeps each deal's
     * markup intact, so the "valid" (Brack/Blick-branded) marker is checked against the deal it
     * actually belongs to instead of bleeding into a neighbouring deal.
     *
     * @return DealData[]
     */
    protected function crawlMultipleDeals(string $html): array
    {
        preg_match_all('/<li class="deals__item[^>]*>/i', $html, $itemMatches, PREG_OFFSET_CAPTURE);

        $starts = array_column($itemMatches[0], 1);
        if (empty($starts)) {
            return [];
        }

        $regexes = $this->config->regex ?? [];
        $deals = [];

        foreach ($starts as $index => $start) {
            $end = $starts[$index + 1] ?? strlen($html);
            $dealHtml = substr($html, $start, $end - $start);

            $deal = [];
            foreach ($regexes as $key => $regex) {
                $deal[$key] = $this->searchRegex($dealHtml, $regex);
            }

            if (empty($deal['valid'])) {
                continue;
            }

            $productsLeft = $this->clean_product_count_left($deal['products_left'] ?: '100');
            if (! empty($deal['invalid'])) {
                $productsLeft = 0;
            }

            $dealUrl = isset($deal['url']) && filter_var($deal['url'], FILTER_VALIDATE_URL) ? $deal['url'] : $this->config->urls[0];

            $deals[] = new DealData(
                platform_id: $this->config->id ?? null,
                title: $this->clean($deal['title'] ?: ''),
                subtitle: $this->clean($deal['subtitle'] ?: ''),
                price: $this->clean_price($deal['price'] ?: '0'),
                else_price: $this->clean_price($deal['else_price'] ?: '0'),
                products_total: 100,
                products_left: $productsLeft,
                image: $this->image_prefix().$this->clean($deal['image'] ?: ''),
                url: $dealUrl,
                invalid: ! empty($deal['invalid']),
            );
        }

        return $deals;
    }
}
