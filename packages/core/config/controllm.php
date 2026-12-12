<?php

declare(strict_types=1);

return [
    'connection' => env('CONTROLLM_DB_CONNECTION', 'pgsql'),
    'table_prefix' => env('CONTROLLM_TABLE_PREFIX', 'llm_'),

    'logging' => [
        'channel' => env('CONTROLLM_LOG_CHANNEL'),
    ],

    'receipts' => [
        'disk' => env('LLM_RECEIPTS_DISK', 'local'),
        'prefix' => env('LLM_RECEIPTS_PREFIX', 'llm-receipts/v2'),
    ],

    'wire' => [
        'boundary_prefix' => 'controllm-',
        'connect_timeout_seconds' => 10,
        'total_timeout_seconds' => 120,
        'job_timeout_seconds' => 300,
        'allowed_private_hosts' => [],
    ],

    'routing' => [
        'paid_fallback_exempt_purposes' => [],
        'max_failover_attempts' => 3,
        'alias_conflict' => 'throw',
    ],

    'billing' => [
        'currency' => 'USD',
        'export_directory' => env('CONTROLLM_BILLING_EXPORT_DIR'),
    ],

    'locks' => [
        'prefix' => env('CONTROLLM_LOCKS_PREFIX', 'controllm'),
    ],
];
