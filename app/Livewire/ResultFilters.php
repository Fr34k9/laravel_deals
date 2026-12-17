<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Models\Platform;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Component;

class ResultFilters extends Component
{
    /**
     * The ID of the currently selected platform (0 represents all platforms).
     */
    public int $selectedPlatformId = 0;

    /**
     * Update the active platform and dispatch the filter event.
     */
    public function filterByPlatform(int $platformId): void
    {
        $this->selectedPlatformId = $platformId > 0 ? $platformId : 0;

        $this->dispatch('filterByPlatform', $this->selectedPlatformId);
    }

    /**
     * Render the component.
     */
    public function render(): View
    {
        $platforms = Platform::query()
            ->active()
            ->withCount([
                'deals as active_deals_count' => fn (Builder $query): Builder => $query
                    ->visible()
                    ->inStock()
                    ->recentlyUpdated(),
            ])
            ->get();

        return view('livewire.result-filters', [
            'platforms' => $platforms,
            'totalDealsCount' => (int) $platforms->sum('active_deals_count'),
        ]);
    }
}
