<div class="mb-6">
    <div class="border-b border-gray-200 dark:border-gray-700">
        <nav class="flex gap-4 -mb-px overflow-x-auto" aria-label="Tabs">
            @php($allSelected = $selectedPlatformId === 0)
            <button type="button" wire:click="filterByPlatform(0)"
                @if ($allSelected) aria-current="page" @endif
                @class([
                    'inline-flex items-center gap-2 px-2 pb-2.5 text-sm font-medium border-b-2 shrink-0 cursor-pointer transition-colors',
                    'border-blue-500 text-gray-900 dark:border-blue-400 dark:text-white' => $allSelected,
                    'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-800 dark:text-gray-400 dark:hover:border-gray-500 dark:hover:text-gray-200' => ! $allSelected,
                ])>
                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" fill="currentColor" aria-hidden="true"
                    class="w-7 h-7 md:w-5 md:h-5">
                    <path fill-rule="evenodd"
                        d="M11.293 3.293a1 1 0 0 1 1.414 0l6 6 2 2a1 1 0 0 1-1.414 1.414L19 12.414V19a2 2 0 0 1-2 2h-3a1 1 0 0 1-1-1v-3h-2v3a1 1 0 0 1-1 1H7a2 2 0 0 1-2-2v-6.586l-.293.293a1 1 0 0 1-1.414-1.414l2-2 6-6Z"
                        clip-rule="evenodd" />
                </svg>
                <span class="hidden md:inline">All</span>
                <span @class([
                    'inline-flex items-center justify-center rounded-full px-2 py-0.5 text-xs font-semibold tabular-nums',
                    'bg-blue-100 text-blue-700 dark:bg-blue-500/20 dark:text-blue-300' => $allSelected,
                    'bg-gray-200/80 text-gray-700 dark:bg-gray-700 dark:text-gray-300' => ! $allSelected && $totalDealsCount > 0,
                    'bg-gray-100 text-gray-400 dark:bg-gray-700/50 dark:text-gray-500' => ! $allSelected && $totalDealsCount === 0,
                ])>
                    {{ $totalDealsCount }}
                </span>
            </button>

            @foreach ($platforms as $platform)
                @php($isSelected = $selectedPlatformId === $platform->id)
                @php($dealCount = (int) $platform->active_deals_count)
                <button wire:key="platform-filter-{{ $platform->id }}" type="button"
                    wire:click="filterByPlatform({{ $platform->id }})"
                    @if ($isSelected) aria-current="page" @endif
                    @class([
                        'inline-flex items-center gap-2 px-2 pb-2.5 text-sm font-medium border-b-2 shrink-0 cursor-pointer transition-colors',
                        'border-blue-500 text-gray-900 dark:border-blue-400 dark:text-white' => $isSelected,
                        'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-800 dark:text-gray-400 dark:hover:border-gray-500 dark:hover:text-gray-200' => ! $isSelected,
                    ])>
                    <img src="{{ asset('platforms/' . $platform->name . '.png') }}" alt="{{ $platform->name }}"
                        class="w-7 h-7 md:w-5 md:h-5">

                    <span class="hidden md:inline">{{ $platform->name }}</span>

                    <span @class([
                        'inline-flex items-center justify-center rounded-full px-2 py-0.5 text-xs font-semibold tabular-nums',
                        'bg-blue-100 text-blue-700 dark:bg-blue-500/20 dark:text-blue-300' => $isSelected,
                        'bg-gray-200/80 text-gray-700 dark:bg-gray-700 dark:text-gray-300' => ! $isSelected && $dealCount > 0,
                        'bg-gray-100 text-gray-400 dark:bg-gray-700/50 dark:text-gray-500' => ! $isSelected && $dealCount === 0,
                    ])>
                        {{ $dealCount }}
                    </span>
                </button>
            @endforeach
        </nav>
    </div>
</div>
