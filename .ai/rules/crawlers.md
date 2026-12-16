---
paths:
  - app/Crawlers/**
  - app/Services/CrawlerFactory.php
  - app/Services/CrawlDispatcher.php
  - app/Jobs/CrawlJob.php
  - app/Models/Deal.php
  - routes/console.php
---

# Crawler & Deal Pipeline Rules

## Crawler Structure
- Every platform crawler must extend `App\Crawlers\BaseCrawler`, implement `App\Contracts\CrawlerInterface`, and be registered in `App\Services\CrawlerFactory::CRAWLER_MAPPING`.
- Parsers must return `App\Data\DealData` DTO instances rather than raw associative arrays.
- Never call `env()` inside crawlers or services; read `config('services.proxy.url')`, `config('services.crawler.debug')`, and `config('services.crawler.stale_run_seconds')` instead.

## Scheduling & Freshness Coupling
- `Deal::scopeRecentlyUpdated()` uses a 31-minute window (two 15-minute crawl intervals plus 1 minute slack) so one failed/skipped run does not blank the page. If you change the schedule frequency in `routes/console.php`, update `scopeRecentlyUpdated()` and its tests together.

## Testing Crawlers
- Use `Http::fake()` and `Sleep::fake()` in `tests/Unit/Crawlers/` and `tests/Feature/Crawlers/` so retry backoff and politeness delays stay fast and deterministic.
- Never make live HTTP requests in automated tests. For manual local debugging against a live site, run `php artisan crawl:start {platform} --sync`.
