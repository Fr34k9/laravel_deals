<?php

declare(strict_types=1);

namespace App\Crawlers;

class Digitec extends DigitecGalaxusCrawler
{
    protected function baseUrl(): string
    {
        return 'https://www.digitec.ch';
    }

    protected function defaultPlatformId(): int
    {
        return 4;
    }
}
