<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire;

use App\Livewire\ResultFilters;
use App\Models\Deal;
use App\Models\Platform;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ResultFiltersTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_renders_active_platforms_with_visible_deal_counts(): void
    {
        $daydeal = Platform::factory()->create(['name' => 'Daydeal', 'active' => true]);
        $digitec = Platform::factory()->create(['name' => 'Digitec', 'active' => true]);
        $paused = Platform::factory()->create(['name' => 'PausedShop', 'active' => false]);

        // 2 visible, fresh, in-stock deals for Daydeal
        Deal::factory()->count(2)->create([
            'platform_id' => $daydeal->id,
            'products_left' => 10,
            'invalid' => false,
            'updated_at' => now(),
        ]);

        // Excluded for guests: out of stock, stale, and invalid
        Deal::factory()->create([
            'platform_id' => $daydeal->id,
            'products_left' => 0,
            'invalid' => false,
            'updated_at' => now(),
        ]);
        Deal::factory()->create([
            'platform_id' => $daydeal->id,
            'products_left' => 10,
            'invalid' => false,
            'updated_at' => now()->subMinutes(45),
        ]);
        Deal::factory()->create([
            'platform_id' => $daydeal->id,
            'products_left' => 10,
            'invalid' => true,
            'updated_at' => now(),
        ]);

        // 1 valid deal for paused platform (should not be listed or counted)
        Deal::factory()->create([
            'platform_id' => $paused->id,
            'products_left' => 10,
            'invalid' => false,
            'updated_at' => now(),
        ]);

        Livewire::test(ResultFilters::class)
            ->assertSet('selectedPlatformId', 0)
            ->assertViewHas('totalDealsCount', 2)
            ->assertViewHas('platforms', function ($platforms) use ($daydeal, $digitec, $paused): bool {
                $daydealRow = $platforms->firstWhere('id', $daydeal->id);
                $digitecRow = $platforms->firstWhere('id', $digitec->id);

                return $daydealRow !== null
                    && (int) $daydealRow->active_deals_count === 2
                    && $digitecRow !== null
                    && (int) $digitecRow->active_deals_count === 0
                    && $platforms->doesntContain('id', $paused->id);
            })
            ->assertSee('Daydeal')
            ->assertSee('Digitec')
            ->assertDontSee('PausedShop');
    }

    public function test_it_updates_selected_platform_and_dispatches_filter_event(): void
    {
        $platform = Platform::factory()->create(['name' => 'Qoqa', 'active' => true]);

        Livewire::test(ResultFilters::class)
            ->assertSet('selectedPlatformId', 0)
            ->call('filterByPlatform', $platform->id)
            ->assertSet('selectedPlatformId', $platform->id)
            ->assertDispatched('filterByPlatform', $platform->id)
            ->assertSeeHtml('aria-current="page"')
            ->call('filterByPlatform', 0)
            ->assertSet('selectedPlatformId', 0)
            ->assertDispatched('filterByPlatform', 0);
    }

    public function test_authenticated_admin_counts_include_invalid_deals(): void
    {
        $platform = Platform::factory()->create(['name' => 'Qoqa', 'active' => true]);

        Deal::factory()->create([
            'platform_id' => $platform->id,
            'products_left' => 5,
            'invalid' => true,
            'updated_at' => now(),
        ]);

        $this->actingAs(User::factory()->create());

        Livewire::test(ResultFilters::class)
            ->assertViewHas('totalDealsCount', 1);
    }
}
