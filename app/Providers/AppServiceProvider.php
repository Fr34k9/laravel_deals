<?php

namespace App\Providers;

use App\Models\User;
use App\Services\CrawlerFactory;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(CrawlerFactory::class, fn ($app) => new CrawlerFactory);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        /**
         * This application has a single admin: whoever is logged in. Registration closes after
         * the first user. Tighten the check here when a real admin flag lands, and every crawler
         * action follows automatically. The non-nullable type hint denies guests for free.
         */
        Gate::define('manage-crawlers', static fn (User $user): bool => true);
    }
}
