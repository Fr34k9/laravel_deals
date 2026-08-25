<?php

declare(strict_types=1);

namespace App\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

class CrawlResultData extends Data
{
    /**
     * Every field defaults to nothing, so `new CrawlResultData` is a valid "the crawl
     * never got far enough to do anything" value.
     *
     * @param  list<UrlFailureData>  $failedUrls
     */
    public function __construct(
        public int $urlsAttempted = 0,
        public int $urlsSucceeded = 0,
        public int $urlsFailed = 0,
        public int $dealsFound = 0,
        public int $dealsCreated = 0,
        public int $dealsUpdated = 0,
        #[DataCollectionOf(UrlFailureData::class)]
        public array $failedUrls = [],
    ) {}
}
