<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Crawler Proxy
    |--------------------------------------------------------------------------
    |
    | Rotating outbound proxy for the crawlers. Must be read here rather than via
    | env() in the crawler itself: env() returns null outside config files once
    | the config is cached, which silently disabled the proxy in production.
    |
    */

    'proxy' => [
        'url' => env('PROXY_URL'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Crawler
    |--------------------------------------------------------------------------
    |
    | "debug" turns on verbose per-deal logging inside the crawlers. It must be an
    | explicit switch: it used to be derived from runningInConsole(), which meant it
    | was on for every web request and dumped raw output into the response body.
    |
    | "stale_run_seconds" is how long a crawl run may sit unfinished before it is
    | treated as dead. A worker killed by SIGKILL or OOM never reports back, and the
    | abandoned run would otherwise block that platform forever.
    |
    */

    'crawler' => [
        'debug' => (bool) env('CRAWLER_DEBUG', false),
        'stale_run_seconds' => (int) env('CRAWLER_STALE_RUN_SECONDS', 600),
    ],

];
