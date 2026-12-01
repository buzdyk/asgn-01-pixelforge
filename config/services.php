<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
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

    'pixelforge' => [
        'driver' => env('PIXELFORGE_DRIVER', 'fake'), // 'fake' | 'http'
        'base_url' => env('PIXELFORGE_BASE_URL', 'https://pixelforge.promptedit.dev/v1'),
        'api_key' => env('PIXELFORGE_API_KEY'),
        'webhook_secret' => env('PIXELFORGE_WEBHOOK_SECRET'),
        // Seconds. A create answers 202 at once; the image is made in the background.
        'connect_timeout' => 5,
        'timeout' => 15,
        // Seconds that a fetched price list of GET /v1/pricing stays fresh (ADR 0006).
        'pricing_ttl' => 3600,
        'fake' => [
            // A small share of creates answer 503 overloaded, a small share of generations fail
            // with internal_error, and about 1 webhook event in 20 is delivered twice, as the real
            // API does at random.
            'random_failures' => (bool) env('PIXELFORGE_FAKE_RANDOM_FAILURES', false),
            // false sends no webhook, as the real API with no tunnel: the poll settles each
            // generation (ADR 0015, ADR 0020).
            'webhooks' => (bool) env('PIXELFORGE_FAKE_WEBHOOKS', true),
            // The documented limits: requests per fixed UTC minute (all calls but GET /pricing),
            // and generations created per UTC day. The minute counter is in the cache store.
            'rate_per_minute' => (int) env('PIXELFORGE_FAKE_RATE_PER_MINUTE', 60),
            'daily_limit' => (int) env('PIXELFORGE_FAKE_DAILY_LIMIT', 500),
            // true answers each call 401 invalid_api_key, as for a revoked key.
            'reject_key' => (bool) env('PIXELFORGE_FAKE_REJECT_KEY', false),
        ],
        // The retry of a failed call (ADR 0012). Seconds, except max_attempts.
        'retry' => [
            'max_attempts' => (int) env('PIXELFORGE_RETRY_MAX_ATTEMPTS', 5),
            'base_seconds' => (int) env('PIXELFORGE_RETRY_BASE_SECONDS', 5),
            'cap_seconds' => (int) env('PIXELFORGE_RETRY_CAP_SECONDS', 120),
            'max_retry_after_seconds' => (int) env('PIXELFORGE_RETRY_MAX_RETRY_AFTER_SECONDS', 600),
        ],
        // The wait of a submit for a free slot of the account (ADR 0014). Seconds, except limit.
        'slot_wait' => [
            'limit' => (int) env('PIXELFORGE_CONCURRENCY_LIMIT', 3),
            'max_seconds' => (int) env('PIXELFORGE_SLOT_WAIT_MAX_SECONDS', 600),
        ],
        // The poll of stuck generations (ADR 0015). Seconds, except batch. A value below 1 is
        // refused, and dead_pending_seconds must be more than the largest of
        // retry.max_retry_after_seconds, retry.cap_seconds and the 10 s top of a slot-wait jitter.
        // A row whose poll keeps failing backs off up to max_backoff_seconds, and after
        // give_up_seconds of failures it does not count in the local slot gate (ADR 0016).
        'poll' => [
            // 60, or one of 1, 2, 5, 10, 15, 20, 30 for a local run with no webhooks.
            'every_seconds' => (int) env('PIXELFORGE_POLL_EVERY_SECONDS', 60),
            'stale_seconds' => (int) env('PIXELFORGE_POLL_STALE_SECONDS', 60),
            'dead_pending_seconds' => (int) env('PIXELFORGE_POLL_DEAD_PENDING_SECONDS', 660),
            'batch' => (int) env('PIXELFORGE_POLL_BATCH', 10),
            'give_up_seconds' => (int) env('PIXELFORGE_POLL_GIVE_UP_SECONDS', 600),
            'max_backoff_seconds' => (int) env('PIXELFORGE_POLL_MAX_BACKOFF_SECONDS', 3600),
        ],
    ],

];
