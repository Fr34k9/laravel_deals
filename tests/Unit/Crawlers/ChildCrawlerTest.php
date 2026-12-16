<?php

declare(strict_types=1);

namespace Tests\Unit\Crawlers;

use App\Crawlers\Blick;
use App\Crawlers\Digitec;
use App\Crawlers\Galaxus;
use App\Crawlers\Qoqa;
use App\Crawlers\Twentymin;
use App\Data\DealData;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class ChildCrawlerTest extends TestCase
{
    /**
     * The bot-block recovery tests exercise the retry backoff; faking the sleeps keeps them instant.
     */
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
     * @param  array<int, array{title: string, price: string, elsePrice: string, productsLeft: string, image: string, url: string, valid?: bool, invalid?: bool}>  $items
     */
    private function fakeBlickHtml(array $items): string
    {
        $li = '';
        foreach ($items as $item) {
            $validMarker = ($item['valid'] ?? true)
                ? '<span class="visually-hidden">Brack Logo rot transparent RGB</span>'
                : '';
            $invalidMarker = ($item['invalid'] ?? false)
                ? '<h2>Aktuell gibt es hier keinen Deal</h2>'
                : '';

            $li .= '<li class="deals__item">'
                .$invalidMarker
                .$validMarker
                .'<span class="deal__name">'.$item['title'].'</span>'
                .'<span class="deal__price h3" data-dealprice>CHF '.$item['price'].'</span>'
                .'<span data-dealregularprice>CHF '.$item['elsePrice'].'</span>'
                .'<span class="dealstripe__amount">'.$item['productsLeft'].'%</span>'
                .'<figure class="deal__figure" data-dealproductimage><picture>'
                .'<source type="image/webp" srcset="'.$item['image'].'-1x.webp, '.$item['image'].'-2x.webp 2x">'
                .'</picture></figure>'
                .'<a class="deal__link--overlay" href="'.$item['url'].'" target="_blank">'
                .'</li>';
        }

        return '<body>'.$li.'</body>';
    }

    public function test_blick_only_keeps_deals_with_brack_logo_marker(): void
    {
        $html = $this->fakeBlickHtml([
            [
                'title' => 'Saug- und Wischroboter von Roborock',
                'price' => '539.–',
                'elsePrice' => '799.–',
                'productsLeft' => '92',
                'image' => 'https://box.blick.ch/imager/deals/roborock',
                'url' => 'https://box.blick.ch/deals/roborock',
                'valid' => true,
            ],
            [
                'title' => 'Rundgang in der Gotthardfestung',
                'price' => '35.–',
                'elsePrice' => '50.–',
                'productsLeft' => '60',
                'image' => 'https://box.blick.ch/imager/deals/gotthard',
                'url' => 'https://box.blick.ch/deals/gotthard',
                'valid' => false,
            ],
            [
                'title' => 'Eintritte fuer Heimspiele von Como',
                'price' => '320.–',
                'elsePrice' => '400.–',
                'productsLeft' => '10',
                'image' => 'https://box.blick.ch/imager/deals/como',
                'url' => 'https://box.blick.ch/deals/como',
                'valid' => false,
            ],
        ]);

        Http::fake([
            'https://box.blick.ch/*' => Http::response($html),
        ]);

        $crawler = new Blick;
        $deals = $crawler->crawlDeals();

        $dealsForUrl = $deals['https://box.blick.ch/deals'];
        $this->assertCount(1, $dealsForUrl);
        $this->assertInstanceOf(DealData::class, $dealsForUrl[0]);
        $this->assertEquals('Saug- und Wischroboter von Roborock', $dealsForUrl[0]->title);
        $this->assertEquals(539.0, $dealsForUrl[0]->price);
        $this->assertEquals(799.0, $dealsForUrl[0]->else_price);
        $this->assertEquals(92, $dealsForUrl[0]->products_left);
        $this->assertEquals(2, $dealsForUrl[0]->platform_id);
        $this->assertFalse($dealsForUrl[0]->invalid);
    }

    public function test_blick_marks_sold_out_deals_as_invalid(): void
    {
        $html = $this->fakeBlickHtml([
            [
                'title' => 'Sold Out Deal',
                'price' => '10.–',
                'elsePrice' => '20.–',
                'productsLeft' => '0',
                'image' => 'https://box.blick.ch/imager/deals/soldout',
                'url' => 'https://box.blick.ch/deals/soldout',
                'valid' => true,
                'invalid' => true,
            ],
        ]);

        Http::fake([
            'https://box.blick.ch/*' => Http::response($html),
        ]);

        $crawler = new Blick;
        $deals = $crawler->crawlDeals();

        $dealsForUrl = $deals['https://box.blick.ch/deals'];
        $this->assertTrue($dealsForUrl[0]->invalid);
        $this->assertEquals(0, $dealsForUrl[0]->products_left);
    }

    private function fakeDigitecHtml(array $products): string
    {
        $json = json_encode([
            'props' => [
                'pageProps' => [
                    'preloadedQuery' => [
                        'rawResponse' => [
                            'data' => [
                                'dailyDealProducts' => $products,
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        return '<body><script id="__NEXT_DATA__" type="application/json" crossorigin="anonymous">'.$json.'</script></body>';
    }

    public function test_digitec_returns_deal_data_objects(): void
    {
        $html = $this->fakeDigitecHtml([
            [
                'product' => [
                    'brand' => ['name' => 'Samsung'],
                    'name' => 'Galaxy S25',
                    'nameExtensions' => ['properties' => '128GB Black'],
                    'price' => ['amountInclusive' => 799.0],
                    'insteadOfPrice' => ['price' => ['amountInclusive' => 999.0]],
                    'salesInformation' => ['numberOfItems' => 500, 'numberOfItemsSold' => 200],
                    'previewImage' => ['relativeUrl' => 'img/samsung-s25'],
                    'relativeUrl' => 'en/product/samsung-galaxy-s25',
                ],
            ],
        ]);

        Http::fake([
            'https://www.digitec.ch/*' => Http::response($html),
        ]);

        $crawler = new Digitec;
        $deals = $crawler->crawlDeals();

        $this->assertArrayHasKey('https://www.digitec.ch/de/daily-deal', $deals);
        $dealsForUrl = $deals['https://www.digitec.ch/de/daily-deal'];
        $this->assertCount(1, $dealsForUrl);
        $this->assertInstanceOf(DealData::class, $dealsForUrl[0]);
        $this->assertEquals('Samsung Galaxy S25', $dealsForUrl[0]->title);
        $this->assertEquals('128GB Black', $dealsForUrl[0]->subtitle);
        $this->assertEquals(799.0, $dealsForUrl[0]->price);
        $this->assertEquals(999.0, $dealsForUrl[0]->else_price);
        $this->assertEquals(500, $dealsForUrl[0]->products_total);
        $this->assertEquals(300, $dealsForUrl[0]->products_left);
        $this->assertEquals(4, $dealsForUrl[0]->platform_id);
        $this->assertEquals('https://static01.galaxus.com/img/samsung-s25_720.avif', $dealsForUrl[0]->image);
        $this->assertEquals('https://www.digitec.ch/en/product/samsung-galaxy-s25', $dealsForUrl[0]->url);
    }

    public function test_digitec_skips_sold_out_products(): void
    {
        $html = $this->fakeDigitecHtml([
            [
                'product' => [
                    'brand' => ['name' => 'Apple'],
                    'name' => 'iPhone 15',
                    'nameExtensions' => ['properties' => '256GB'],
                    'price' => ['amountInclusive' => 899.0],
                    'insteadOfPrice' => ['price' => ['amountInclusive' => 1099.0]],
                    'salesInformation' => ['numberOfItems' => 100, 'numberOfItemsSold' => 100],
                    'previewImage' => ['relativeUrl' => 'img/iphone'],
                    'relativeUrl' => 'en/product/iphone-15',
                ],
            ],
        ]);

        Http::fake([
            'https://www.digitec.ch/*' => Http::response($html),
        ]);

        $crawler = new Digitec;
        $deals = $crawler->crawlDeals();

        $this->assertEmpty($deals['https://www.digitec.ch/de/daily-deal'] ?? []);
    }

    public function test_digitec_logs_warning_when_next_data_missing(): void
    {
        Http::fake([
            'https://www.digitec.ch/*' => Http::response('<body><p>Access Denied</p></body>'),
        ]);

        Log::spy();

        $crawler = new Digitec;
        $deals = $crawler->crawlDeals();

        Log::shouldHaveReceived('warning')
            ->once()
            ->with(\Mockery::pattern('/__NEXT_DATA__ script not found/'), \Mockery::any());

        $this->assertEmpty($deals['https://www.digitec.ch/de/daily-deal'] ?? []);
    }

    public function test_galaxus_returns_deal_data_objects(): void
    {
        $html = $this->fakeDigitecHtml([
            [
                'product' => [
                    'brand' => ['name' => 'Sony'],
                    'name' => 'WH-1000XM5',
                    'nameExtensions' => ['properties' => 'Noise Cancelling'],
                    'price' => ['amountInclusive' => 299.0],
                    'insteadOfPrice' => ['price' => ['amountInclusive' => 399.0]],
                    'salesInformation' => ['numberOfItems' => 200, 'numberOfItemsSold' => 50],
                    'previewImage' => ['relativeUrl' => 'img/sony-xm5'],
                    'relativeUrl' => 'en/product/sony-wh1000xm5',
                ],
            ],
        ]);

        Http::fake([
            'https://www.galaxus.ch/*' => Http::response($html),
        ]);

        $crawler = new Galaxus;
        $deals = $crawler->crawlDeals();

        $this->assertArrayHasKey('https://www.galaxus.ch/de/daily-deal', $deals);
        $dealsForUrl = $deals['https://www.galaxus.ch/de/daily-deal'];
        $this->assertCount(1, $dealsForUrl);
        $this->assertInstanceOf(DealData::class, $dealsForUrl[0]);
        $this->assertEquals('Sony WH-1000XM5', $dealsForUrl[0]->title);
        $this->assertEquals(299.0, $dealsForUrl[0]->price);
        $this->assertEquals(150, $dealsForUrl[0]->products_left);
        $this->assertEquals(5, $dealsForUrl[0]->platform_id);
        $this->assertEquals('https://static01.galaxus.com/img/sony-xm5_720.avif', $dealsForUrl[0]->image);
    }

    public function test_galaxus_logs_warning_when_next_data_missing(): void
    {
        Http::fake([
            'https://www.galaxus.ch/*' => Http::response('<body><p>Access Denied</p></body>'),
        ]);

        Log::spy();

        $crawler = new Galaxus;
        $deals = $crawler->crawlDeals();

        Log::shouldHaveReceived('warning')
            ->once()
            ->with(\Mockery::pattern('/__NEXT_DATA__ script not found/'), \Mockery::any());

        $this->assertEmpty($deals['https://www.galaxus.ch/de/daily-deal'] ?? []);
    }

    public function test_qoqa_returns_deal_data_objects(): void
    {
        $jsonBody = json_encode([
            (object) [
                'website_tracking_id' => 'qoqa-main',
                'offers' => [
                    (object) [
                        'title' => 'Robot Vacuum',
                        'subtitle' => 'Roborock S8',
                        'offer_price_text' => '399.-',
                        'best_price_text' => '599.-',
                        'remaining_stock_percent' => 65,
                        'cover_image_urls' => (object) [
                            'large_webp' => (object) ['url' => 'https://public-storage.qoqa.ch/vacuum-large.webp'],
                            'medium' => (object) ['url' => 'https://public-storage.qoqa.ch/vacuum-medium.jpg'],
                        ],
                        'url' => 'https://qoqa.ch/deal/vacuum',
                    ],
                ],
            ],
        ]);

        Http::fake([
            'https://api.qoqa.ch/*' => Http::response('<body>'.$jsonBody.'</body>'),
        ]);

        $crawler = new Qoqa;
        $deals = $crawler->crawlDeals();

        $this->assertArrayHasKey('https://api.qoqa.ch/v2/universes?locale=de', $deals);
        $dealsForUrl = $deals['https://api.qoqa.ch/v2/universes?locale=de'];
        $this->assertCount(1, $dealsForUrl);
        $this->assertInstanceOf(DealData::class, $dealsForUrl[0]);
        $this->assertEquals('Robot Vacuum', $dealsForUrl[0]->title);
        $this->assertEquals('Roborock S8', $dealsForUrl[0]->subtitle);
        $this->assertEquals(65, $dealsForUrl[0]->products_left);
        $this->assertEquals(3, $dealsForUrl[0]->platform_id);
        $this->assertEquals('https://public-storage.qoqa.ch/vacuum-large.webp', $dealsForUrl[0]->image);
    }

    public function test_qoqa_falls_back_to_landscape_image_when_cover_image_is_missing(): void
    {
        $jsonBody = json_encode([
            (object) [
                'website_tracking_id' => 'qoqa-main',
                'offers' => [
                    (object) [
                        'title' => 'Coffee Machine',
                        'subtitle' => 'Solis Barista',
                        'offer_price_text' => '349.-',
                        'best_price_text' => '399.-',
                        'remaining_stock_percent' => 50,
                        'landscape_image_urls' => (object) [
                            'medium_webp' => (object) ['url' => 'https://public-storage.qoqa.ch/coffee-landscape.webp'],
                        ],
                        'url' => 'https://qoqa.ch/deal/coffee',
                    ],
                ],
            ],
        ]);

        Http::fake([
            'https://api.qoqa.ch/*' => Http::response('<body>'.$jsonBody.'</body>'),
        ]);

        $crawler = new Qoqa;
        $deals = $crawler->crawlDeals();

        $dealsForUrl = $deals['https://api.qoqa.ch/v2/universes?locale=de'];
        $this->assertCount(1, $dealsForUrl);
        $this->assertEquals('https://public-storage.qoqa.ch/coffee-landscape.webp', $dealsForUrl[0]->image);
    }

    public function test_qoqa_includes_wine_categories(): void
    {
        $jsonBody = json_encode([
            (object) [
                'website_tracking_id' => 'qwine-main',
                'offers' => [
                    (object) [
                        'title' => 'Wine Deal',
                        'subtitle' => 'Red Wine',
                        'offer_price_text' => '29.-',
                        'best_price_text' => '49.-',
                        'remaining_stock_percent' => 80,
                        'cover_image_urls' => (object) [
                            'large_webp' => (object) ['url' => 'https://public-storage.qoqa.ch/wine.webp'],
                        ],
                        'url' => 'https://qoqa.ch/deal/wine',
                    ],
                ],
            ],
        ]);

        Http::fake([
            'https://api.qoqa.ch/*' => Http::response('<body>'.$jsonBody.'</body>'),
        ]);

        $crawler = new Qoqa;
        $deals = $crawler->crawlDeals();

        $dealsForUrl = $deals['https://api.qoqa.ch/v2/universes?locale=de'];
        $this->assertCount(1, $dealsForUrl);
        $this->assertEquals('Wine Deal', $dealsForUrl[0]->title);
        $this->assertEquals('https://public-storage.qoqa.ch/wine.webp', $dealsForUrl[0]->image);
    }

    public function test_twentymin_returns_deal_data_objects(): void
    {
        $jsonBody = json_encode([
            'hydra:member' => [
                [
                    'title' => 'Bluetooth Speaker',
                    'homeDescription' => 'JBL Flip 6',
                    'price' => 7990,
                    'originalPrice' => 12900,
                    'remainingStockPercent' => 42,
                    'coverPhotoPath' => 'https://20min.ch/img/speaker.jpg',
                    'forthLink' => '/deals/speaker',
                    'isSoldOut' => false,
                ],
            ],
        ]);

        Http::fake([
            'https://myshop.20min.ch/*' => Http::response('<body>'.$jsonBody.'</body>'),
        ]);

        $crawler = new Twentymin;
        $deals = $crawler->crawlDeals();

        $this->assertArrayHasKey('https://myshop.20min.ch/api/proxy/shop/deals?navigation_sections_filter=wochenangebot', $deals);
        $dealsForUrl = $deals['https://myshop.20min.ch/api/proxy/shop/deals?navigation_sections_filter=wochenangebot'];
        $this->assertCount(1, $dealsForUrl);
        $this->assertInstanceOf(DealData::class, $dealsForUrl[0]);
        $this->assertEquals('Bluetooth Speaker', $dealsForUrl[0]->title);
        $this->assertEquals('JBL Flip 6', $dealsForUrl[0]->subtitle);
        $this->assertEquals(79.90, $dealsForUrl[0]->price);
        $this->assertEquals(129.0, $dealsForUrl[0]->else_price);
        $this->assertEquals(42, $dealsForUrl[0]->products_left);
        $this->assertFalse($dealsForUrl[0]->invalid);
        $this->assertEquals(6, $dealsForUrl[0]->platform_id);
    }

    public function test_twentymin_marks_sold_out_deals(): void
    {
        $jsonBody = json_encode([
            'hydra:member' => [
                [
                    'title' => 'Sold Out Item',
                    'homeDescription' => 'Gone',
                    'price' => 5000,
                    'originalPrice' => 10000,
                    'remainingStockPercent' => 0,
                    'coverPhotoPath' => 'https://20min.ch/img/gone.jpg',
                    'forthLink' => '/deals/gone',
                    'isSoldOut' => true,
                ],
            ],
        ]);

        Http::fake([
            'https://myshop.20min.ch/*' => Http::response('<body>'.$jsonBody.'</body>'),
        ]);

        $crawler = new Twentymin;
        $deals = $crawler->crawlDeals();

        $dealsForUrl = $deals['https://myshop.20min.ch/api/proxy/shop/deals?navigation_sections_filter=wochenangebot'];
        $this->assertInstanceOf(DealData::class, $dealsForUrl[0]);
        $this->assertTrue($dealsForUrl[0]->invalid);
        $this->assertEquals(0, $dealsForUrl[0]->products_left);
    }

    /**
     * The live payload's `relativeUrl` values already begin with a slash.
     *
     * @return array<int, array<string, mixed>>
     */
    private function leadingSlashProduct(): array
    {
        return [
            [
                'product' => [
                    'brand' => ['name' => 'Plaud'],
                    'name' => 'Note Pro',
                    'nameExtensions' => ['properties' => '64 GB'],
                    'price' => ['amountInclusive' => 125.0],
                    'insteadOfPrice' => ['price' => ['amountInclusive' => 162.0]],
                    'salesInformation' => ['numberOfItems' => 100, 'numberOfItemsSold' => 56],
                    'previewImage' => ['relativeUrl' => '/productimages/3/5/1/abc'],
                    'relativeUrl' => '/de/s1/product/plaud-note-pro-62250673',
                ],
            ],
        ];
    }

    public function test_digitec_builds_urls_without_double_slashes(): void
    {
        Http::fake([
            'https://www.digitec.ch/*' => Http::response($this->fakeDigitecHtml($this->leadingSlashProduct())),
        ]);

        Log::spy();

        $deals = (new Digitec)->crawlDeals()['https://www.digitec.ch/de/daily-deal'];

        $this->assertEquals('https://www.digitec.ch/de/s1/product/plaud-note-pro-62250673', $deals[0]->url);
        $this->assertEquals('https://static01.galaxus.com/productimages/3/5/1/abc_720.avif', $deals[0]->image);
    }

    public function test_galaxus_builds_urls_without_double_slashes(): void
    {
        Http::fake([
            'https://www.galaxus.ch/*' => Http::response($this->fakeDigitecHtml($this->leadingSlashProduct())),
        ]);

        Log::spy();

        $deals = (new Galaxus)->crawlDeals()['https://www.galaxus.ch/de/daily-deal'];

        $this->assertEquals('https://www.galaxus.ch/de/s1/product/plaud-note-pro-62250673', $deals[0]->url);
        $this->assertEquals('https://static01.galaxus.com/productimages/3/5/1/abc_720.avif', $deals[0]->image);
    }

    public function test_digitec_recovers_from_a_bot_block(): void
    {
        // The exact production symptom: a 403 captcha page, previously never retried.
        Http::fake([
            'https://www.digitec.ch/*' => Http::sequence()
                ->pushStatus(403)
                ->push($this->fakeDigitecHtml($this->leadingSlashProduct())),
        ]);

        Log::spy();

        $deals = (new Digitec)->crawlDeals()['https://www.digitec.ch/de/daily-deal'];

        $this->assertCount(1, $deals);
        $this->assertInstanceOf(DealData::class, $deals[0]);
        $this->assertEquals('Plaud Note Pro', $deals[0]->title);
        Http::assertSentCount(2);
        Log::shouldNotHaveReceived('error');
    }

    public function test_galaxus_recovers_from_a_bot_block(): void
    {
        Http::fake([
            'https://www.galaxus.ch/*' => Http::sequence()
                ->pushStatus(403)
                ->push($this->fakeDigitecHtml($this->leadingSlashProduct())),
        ]);

        Log::spy();

        $deals = (new Galaxus)->crawlDeals()['https://www.galaxus.ch/de/daily-deal'];

        $this->assertCount(1, $deals);
        $this->assertEquals(5, $deals[0]->platform_id);
        Http::assertSentCount(2);
        Log::shouldNotHaveReceived('error');
    }

    public function test_digitec_does_not_spoof_browser_headers(): void
    {
        Http::fake([
            'https://www.digitec.ch/*' => Http::response($this->fakeDigitecHtml($this->leadingSlashProduct())),
        ]);

        Log::spy();

        (new Digitec)->crawlDeals();

        // Akamai Bot Manager rejects spoofed Chrome/Firefox/Edge UAs over PHP/libcurl's TLS stack with HTTP 403.
        Http::assertSent(fn ($request) => $request->header('Accept-Language')[0] === 'de-CH,de;q=0.9'
            && $request->header('sec-ch-ua') === []
            && ! str_contains($request->header('User-Agent')[0] ?? '', 'Mozilla/5.0'));
        Http::assertSentCount(1);
    }

    public function test_digitec_falls_back_to_advent_calendar_when_daily_deals_are_paused(): void
    {
        $homepageJson = json_encode([
            'props' => [
                'pageProps' => [
                    'preloadedQuery' => [
                        'rawResponse' => [
                            'data' => [
                                'dailyDealPreviews' => [],
                                'currentAdventCalendar' => [
                                    '__typename' => 'AdventCalendar',
                                    'title' => 'Adventskalender',
                                    'currentDay' => ['date' => '2026-12-17'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $adventJson = json_encode([
            'props' => [
                'pageProps' => [
                    'preloadedQuery' => [
                        'rawResponse' => [
                            'data' => [
                                'currentAdventCalendar' => [
                                    'days' => [
                                        [
                                            'date' => '2026-12-16',
                                            'isToday' => false,
                                            'products' => [
                                                'edges' => [
                                                    [
                                                        'node' => [
                                                            'brand' => ['name' => 'OldBrand'],
                                                            'name' => 'Yesterday Deal',
                                                            'price' => ['amountInclusive' => 99.0],
                                                            'salesInformation' => ['numberOfItems' => 50, 'numberOfItemsSold' => 10],
                                                            'previewImage' => ['relativeUrl' => '/productimages/old'],
                                                            'relativeUrl' => '/de/s1/product/old',
                                                        ],
                                                    ],
                                                ],
                                            ],
                                        ],
                                        [
                                            'date' => '2026-12-17',
                                            'isToday' => true,
                                            'products' => [
                                                'edges' => [
                                                    [
                                                        'node' => [
                                                            'brand' => ['name' => 'AMD'],
                                                            'name' => 'Ryzen 7 5800X3D',
                                                            'nameExtensions' => ['properties' => 'AM4, 3.40 GHz'],
                                                            'price' => ['amountInclusive' => 265.0],
                                                            'insteadOfPrice' => ['price' => ['amountInclusive' => 319.0]],
                                                            'salesInformation' => ['numberOfItems' => 500, 'numberOfItemsSold' => 3],
                                                            'previewImage' => ['relativeUrl' => '/productimages/amd-5800x3d'],
                                                            'relativeUrl' => '/de/s1/product/amd-ryzen-7-5800x3d',
                                                        ],
                                                    ],
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        Http::fake([
            'https://www.digitec.ch/de/daily-deal' => Http::response('<body><script id="__NEXT_DATA__" type="application/json" nonce="abc">'.$homepageJson.'</script></body>'),
            'https://www.digitec.ch/de/adventcalendar' => Http::response('<body><script id="__NEXT_DATA__" type="application/json" nonce="def">'.$adventJson.'</script></body>'),
        ]);

        Log::spy();

        $crawler = new Digitec;
        $deals = $crawler->crawlDeals()['https://www.digitec.ch/de/daily-deal'];

        $this->assertCount(1, $deals);
        $this->assertInstanceOf(DealData::class, $deals[0]);
        $this->assertEquals('AMD Ryzen 7 5800X3D', $deals[0]->title);
        $this->assertEquals('AM4, 3.40 GHz', $deals[0]->subtitle);
        $this->assertEquals(265.0, $deals[0]->price);
        $this->assertEquals(319.0, $deals[0]->else_price);
        $this->assertEquals(497, $deals[0]->products_left);
        $this->assertEquals('https://static01.galaxus.com/productimages/amd-5800x3d_720.avif', $deals[0]->image);
        $this->assertEquals('https://www.digitec.ch/de/s1/product/amd-ryzen-7-5800x3d', $deals[0]->url);
        $this->assertEquals(2, $crawler->result()->urlsAttempted);
        $this->assertEquals(2, $crawler->result()->urlsSucceeded);
        Http::assertSentCount(2);
    }

    public function test_galaxus_falls_back_to_advent_calendar_when_daily_deals_are_paused(): void
    {
        $homepageJson = json_encode([
            'props' => [
                'pageProps' => [
                    'preloadedQuery' => [
                        'rawResponse' => [
                            'data' => [
                                'dailyDealPreviews' => [],
                                'currentAdventCalendar' => [
                                    '__typename' => 'AdventCalendar',
                                    'title' => 'Adventskalender',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $adventJson = json_encode([
            'props' => [
                'pageProps' => [
                    'preloadedQuery' => [
                        'rawResponse' => [
                            'data' => [
                                'currentAdventCalendar' => [
                                    'days' => [
                                        [
                                            'date' => '2026-12-17',
                                            'isToday' => true,
                                            'products' => [
                                                'edges' => [
                                                    [
                                                        'node' => [
                                                            'brand' => ['name' => 'WaterRower'],
                                                            'name' => 'Rudergerät',
                                                            'price' => ['amountInclusive' => 399.0],
                                                            'insteadOfPrice' => ['price' => ['amountInclusive' => 502.0]],
                                                            'salesInformation' => ['numberOfItems' => 95, 'numberOfItemsSold' => 2],
                                                            'previewImage' => ['relativeUrl' => '/productimages/rower'],
                                                            'relativeUrl' => '/de/s3/product/rower',
                                                        ],
                                                    ],
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        Http::fake([
            'https://www.galaxus.ch/de/daily-deal' => Http::response('<body><script id="__NEXT_DATA__" type="application/json">'.$homepageJson.'</script></body>'),
            'https://www.galaxus.ch/de/adventcalendar' => Http::response('<body><script id="__NEXT_DATA__" type="application/json">'.$adventJson.'</script></body>'),
        ]);

        Log::spy();

        $deals = (new Galaxus)->crawlDeals()['https://www.galaxus.ch/de/daily-deal'];

        $this->assertCount(1, $deals);
        $this->assertEquals(5, $deals[0]->platform_id);
        $this->assertEquals('WaterRower Rudergerät', $deals[0]->title);
        $this->assertEquals('https://www.galaxus.ch/de/s3/product/rower', $deals[0]->url);
    }

    public function test_twentymin_still_sends_its_pinned_headers(): void
    {
        Http::fake([
            'https://myshop.20min.ch/*' => Http::response('<body>'.json_encode(['hydra:member' => []]).'</body>'),
        ]);

        Log::spy();

        (new Twentymin)->crawlDeals();

        // Api crawlers keep exactly the headers they configured, with no browser profile merged in.
        Http::assertSent(fn ($request) => $request->header('Accept-language')[0] === 'de_DE'
            && $request->header('Referer')[0] === 'https://myshop.20min.ch/de'
            && $request->header('sec-ch-ua') === []);
    }
}
