<?php

declare(strict_types=1);

namespace App\Crawlers;

class Galaxus extends DigitecGalaxusCrawler
{
    protected function baseUrl(): string
    {
        return 'https://www.galaxus.ch';
    }

    protected function defaultPlatformId(): int
    {
        return 5;
    }
}
