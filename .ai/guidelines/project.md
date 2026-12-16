# Laravel Deals — Project Guidelines

## Overview
- Swiss daily-deals aggregator deployed at `https://deals.fr34k.ch` (German UI locale `de`, timezone `Europe/Zurich`).
- Single-admin application: the first registered user becomes the sole admin, registration closes afterwards, and authorization for crawler management uses the `manage-crawlers` gate in `app/Providers/AppServiceProvider.php`.

## Architecture
- **Crawlers (`app/Crawlers/`)**: Platform crawlers (`Blick`, `Daydeal`, `Digitec`, `Galaxus`, `Qoqa`, `Twentymin`) extend `BaseCrawler`, implement `CrawlerInterface`, are resolved through `CrawlerFactory::CRAWLER_MAPPING`, and return `DealData` DTOs (`spatie/laravel-data`).
- **Orchestration**: `CrawlDispatcher` creates `CrawlRun` records, skips duplicate in-flight runs per platform unless forced, reaps stale runs (`config('services.crawler.stale_run_seconds')`), and dispatches `CrawlJob`.
- **Scheduling**: `routes/console.php` runs `crawl:start --source=schedule` every 15 minutes (`withoutOverlapping`) and prunes `CrawlRun` records older than 30 days daily (`model:prune`).
- **Frontend**: Livewire 4 components (`ResultFilters`, `ResultList`, `ResultsCard`, `ThemeToggle`, `Footer`, `Admin\CrawlerManager`) styled with Tailwind CSS 4 and Alpine.js (bundled with Livewire; dark mode persisted via `$persist`).
- **Guest Visibility**: Public listing queries `Deal::visible()->inStock()->recentlyUpdated()->latest()`.

## Common Commands
- Run tests: `php artisan test` (Pest 5)
- Format PHP: `vendor/bin/pint --dirty`
- Debug a crawler inline: `php artisan crawl:start {platform?} --sync`
- Build frontend assets: `npm run build`
- Refresh Boost guidelines/skills/rules: `php artisan boost:update --no-discover --no-interaction`

## Conventions & Constraints
- Use `declare(strict_types=1);` in application PHP classes.
- Production deploys via `nixpacks.toml` behind Traefik (Nginx + PHP-FPM + 12 queue workers + scheduler under Supervisor) targeting **PHP 8.5** (`"php": "^8.5"` in `composer.json`).
- Read crawler/proxy settings via `config('services.proxy.url')` and `config('services.crawler.*')` rather than calling `env()` outside `config/`.
