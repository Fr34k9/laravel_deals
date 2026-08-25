<?php

declare(strict_types=1);

namespace App\Data;

use Spatie\LaravelData\Data;

class UrlFailureData extends Data
{
    public function __construct(
        public string $url,
        public string $reason,
        public ?int $status,
        public int $attempts,
        public bool $retryable,
    ) {}
}
