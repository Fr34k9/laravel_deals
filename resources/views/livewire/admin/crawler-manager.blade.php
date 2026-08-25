@use('App\Enums\CrawlStatus')

<div>
    {{--
        Poll from a dedicated element, not the component root. The poll directive registers no
        cleanup, so toggling the attribute on a surviving element would leave the old poller
        running and register a second one on the next crawl. Removing the element instead lets
        Livewire clear it properly. The wire:key stops morph from recycling a neighbour here.
    --}}
    @if ($hasRunInFlight)
        <div wire:key="crawl-poll" wire:poll.2s
            class="flex items-center gap-2 px-4 py-3 mb-6 text-sm text-blue-800 rounded-md bg-blue-50 dark:bg-blue-900/40 dark:text-blue-200">
            <svg class="w-4 h-4 animate-spin shrink-0" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z" />
            </svg>
            {{ __('A crawl is running. This page updates automatically.') }}
        </div>
    @endif

    <div class="flex flex-wrap items-center justify-between gap-4 mb-4">
        <h3 class="text-lg font-semibold">{{ __('Crawlers') }}</h3>

        <x-primary-button type="button" wire:click="runAll" wire:target="runAll" wire:loading.attr="disabled"
            wire:confirm="{{ __('Start a crawl for every active platform?') }}">
            <span wire:loading.remove wire:target="runAll">{{ __('Run all') }}</span>
            <span wire:loading wire:target="runAll">{{ __('Starting...') }}</span>
        </x-primary-button>
    </div>

    <ul class="divide-y divide-gray-200 dark:divide-gray-700">
        @foreach ($platforms as $platform)
            @php($run = $platform->latestCrawlRun)

            <li wire:key="platform-{{ $platform->id }}" class="py-4">
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <img src="{{ asset('platforms/' . $platform->name . '.png') }}" alt=""
                                class="w-6 h-6" aria-hidden="true">

                            <span class="font-medium">{{ $platform->name }}</span>

                            <span @class([
                                'rounded-full px-2 py-0.5 text-xs font-medium',
                                'bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200' => $platform->active,
                                'bg-gray-100 text-gray-600 dark:bg-gray-700 dark:text-gray-300' => ! $platform->active,
                            ])>
                                {{ $platform->active ? __('Active') : __('Paused') }}
                            </span>

                            @if ($run)
                                <span @class([
                                    'rounded-full px-2 py-0.5 text-xs font-medium',
                                    'bg-blue-100 text-blue-800 dark:bg-blue-900 dark:text-blue-200' => $run->status->isInFlight(),
                                    'bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200' => $run->status === CrawlStatus::Success,
                                    'bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-200' => $run->status === CrawlStatus::Partial,
                                    'bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200' => $run->status === CrawlStatus::Failed,
                                ])>{{ $run->status->label() }}</span>
                            @endif
                        </div>

                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                            {{ __('Last crawled') }}:
                            {{ $platform->last_crawled?->diffForHumans() ?? __('never') }}
                        </p>

                        @if ($run)
                            <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">
                                @if ($run->status->isInFlight())
                                    {{ $run->started_at ? __('Started') . ' ' . $run->started_at->diffForHumans() : __('Waiting for a worker') }}
                                @else
                                    {{ $run->duration_ms === null ? '-' : round($run->duration_ms / 1000, 1) . 's' }}
                                    &middot; {{ $run->urls_succeeded }}/{{ $run->urls_attempted }} {{ __('urls') }}
                                    &middot; {{ $run->deals_found }} {{ __('found (raw)') }}
                                    &middot; {{ $run->deals_created }} {{ __('new') }}
                                    &middot; {{ $run->deals_updated }} {{ __('updated') }}
                                    @if ($run->urls_failed > 0)
                                        &middot; <span class="text-red-600 dark:text-red-400">
                                            {{ $run->urls_failed }} {{ __('failed') }}
                                        </span>
                                    @endif
                                @endif
                            </p>

                            @if ($run->error_message)
                                <p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $run->error_message }}</p>
                            @endif
                        @endif
                    </div>

                    <div class="flex flex-wrap items-center gap-2 shrink-0">
                        <x-secondary-button type="button" wire:click="toggleHistory({{ $platform->id }})"
                            wire:target="toggleHistory({{ $platform->id }})" wire:loading.attr="disabled">
                            {{ $expandedPlatformId === $platform->id ? __('Hide runs') : __('Recent runs') }}
                        </x-secondary-button>

                        <x-secondary-button type="button" wire:click="togglePlatform({{ $platform->id }})"
                            wire:target="togglePlatform({{ $platform->id }})" wire:loading.attr="disabled">
                            {{ $platform->active ? __('Deactivate') : __('Activate') }}
                        </x-secondary-button>

                        <x-primary-button type="button" wire:click="runPlatform({{ $platform->id }})"
                            wire:target="runPlatform({{ $platform->id }})" wire:loading.attr="disabled"
                            :disabled="! $platform->active || $run?->status->isInFlight()">
                            {{ __('Run') }}
                        </x-primary-button>
                    </div>
                </div>

                @if ($expandedPlatformId === $platform->id)
                    <div class="p-4 mt-4 rounded-md bg-gray-50 dark:bg-gray-900">
                        @forelse ($recentRuns as $recentRun)
                            <div wire:key="run-{{ $recentRun->id }}"
                                class="py-2 text-sm border-b border-gray-200 last:border-0 dark:border-gray-700">
                                <div class="flex flex-wrap justify-between gap-2">
                                    <span>{{ $recentRun->created_at->diffForHumans() }}</span>
                                    <span>{{ $recentRun->status->label() }}</span>
                                    <span>{{ $recentRun->trigger->label() }}</span>
                                    <span>
                                        {{ $recentRun->deals_found }} {{ __('found') }} &rarr;
                                        {{ $recentRun->deals_created }} {{ __('new') }},
                                        {{ $recentRun->deals_updated }} {{ __('updated') }}
                                    </span>
                                </div>

                                @if ($recentRun->error_message)
                                    <p class="mt-1 text-red-600 dark:text-red-400">{{ $recentRun->error_message }}</p>
                                @endif

                                @if ($recentRun->urls_failed > 0)
                                    <details class="mt-1">
                                        <summary class="text-red-600 cursor-pointer dark:text-red-400">
                                            {{ $recentRun->urls_failed }} {{ __('failed urls') }}
                                        </summary>
                                        <ul class="mt-1 ml-4 text-xs list-disc">
                                            @foreach ($recentRun->failed_urls ?? [] as $failure)
                                                <li class="break-all">
                                                    {{ $failure['url'] }} &mdash; {{ $failure['reason'] }}
                                                    ({{ $failure['attempts'] }} {{ __('attempts') }})
                                                </li>
                                            @endforeach
                                        </ul>
                                    </details>
                                @endif
                            </div>
                        @empty
                            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('No runs yet.') }}</p>
                        @endforelse
                    </div>
                @endif
            </li>
        @endforeach
    </ul>
</div>
