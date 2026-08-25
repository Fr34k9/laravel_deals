<?php

declare(strict_types=1);

namespace App\Enums;

enum CrawlTrigger: string
{
    case Schedule = 'schedule';
    case Console = 'console';
    case Dashboard = 'dashboard';

    /**
     * Human readable label for the admin interface.
     */
    public function label(): string
    {
        return ucfirst($this->value);
    }
}
