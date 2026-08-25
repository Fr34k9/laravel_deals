<?php

declare(strict_types=1);

namespace App\Livewire\Admin;

use App\Enums\CrawlTrigger;
use App\Models\CrawlRun;
use App\Models\Platform;
use App\Services\CrawlDispatcher;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class CrawlerManager extends Component
{
    /**
     * The platform whose run history is currently expanded, if any.
     */
    public ?int $expandedPlatformId = null;

    /**
     * Activate or deactivate a platform.
     */
    public function togglePlatform(int $platformId): void
    {
        $this->authorize('manage-crawlers');

        $platform = Platform::find($platformId);

        if (! $platform) {
            return;
        }

        $platform->update(['active' => ! $platform->active]);
    }

    /**
     * Queue a crawl for a single platform.
     */
    public function runPlatform(int $platformId): void
    {
        $this->authorize('manage-crawlers');

        $platform = Platform::find($platformId);

        if (! $platform || ! $platform->active) {
            return;
        }

        app(CrawlDispatcher::class)->dispatchFor($platform, CrawlTrigger::Dashboard, auth()->id());
    }

    /**
     * Queue a crawl for every active platform.
     */
    public function runAll(): void
    {
        $this->authorize('manage-crawlers');

        app(CrawlDispatcher::class)->dispatchForAllActive(CrawlTrigger::Dashboard, auth()->id());
    }

    /**
     * Expand or collapse the run history for a platform.
     */
    public function toggleHistory(int $platformId): void
    {
        $this->authorize('manage-crawlers');

        $this->expandedPlatformId = $this->expandedPlatformId === $platformId ? null : $platformId;
    }

    /**
     * Render the component.
     */
    public function render(): View
    {
        $platforms = Platform::query()
            ->with('latestCrawlRun')
            ->orderBy('name')
            ->get();

        return view('livewire.admin.crawler-manager', [
            'platforms' => $platforms,
            /** Derived from the loaded collection rather than a second query, since this runs on every poll tick. */
            'hasRunInFlight' => $platforms->contains(
                fn (Platform $platform): bool => (bool) $platform->latestCrawlRun?->isInFlight()
            ),
            'recentRuns' => $this->expandedPlatformId === null
                ? collect()
                : CrawlRun::query()
                    ->where('platform_id', $this->expandedPlatformId)
                    ->latest('id')
                    ->limit(10)
                    ->get(),
        ]);
    }
}
