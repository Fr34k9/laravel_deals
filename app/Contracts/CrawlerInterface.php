<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Data\CrawlResultData;
use App\Data\DealData;

interface CrawlerInterface
{
    /**
     * Crawl deals from the platform.
     *
     * Regex driven crawlers return raw associative arrays; crawlers with custom parsing return
     * DealData. Both shapes are normalised by BaseCrawler::prepare_store() inside store().
     *
     * @return array<string, list<DealData|array<string, mixed>>>
     */
    public function crawlDeals(): array;

    /**
     * Store the crawled deals into the database.
     *
     * @param  array<string, list<DealData|array<string, mixed>>>  $dealsByUrl
     */
    public function store(array $dealsByUrl): void;

    /**
     * A snapshot of what this crawler instance has done so far.
     *
     * Safe to call at any point, including from a catch block after crawlDeals() or store()
     * threw: the partial counts are what make a failed run diagnosable.
     */
    public function result(): CrawlResultData;
}
