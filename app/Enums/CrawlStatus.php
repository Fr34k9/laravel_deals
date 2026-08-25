<?php

declare(strict_types=1);

namespace App\Enums;

enum CrawlStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Success = 'success';
    case Partial = 'partial';
    case Failed = 'failed';

    /**
     * Whether the run has been dispatched but has not reported back yet.
     */
    public function isInFlight(): bool
    {
        return in_array($this, [self::Queued, self::Running], true);
    }

    /**
     * Whether the run has reached a terminal state.
     */
    public function isFinished(): bool
    {
        return ! $this->isInFlight();
    }

    /**
     * Human readable label for the admin interface.
     */
    public function label(): string
    {
        return ucfirst($this->value);
    }
}
