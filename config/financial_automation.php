<?php

return [
    'enabled' => env('FINANCIAL_AUTOMATION_ENABLED', false),
    'max_batches' => env('FINANCIAL_AUTOMATION_MAX_BATCHES', 1),
    'max_attempts' => env('FINANCIAL_AUTOMATION_MAX_ATTEMPTS', 3),
    'retry_seconds' => env('FINANCIAL_AUTOMATION_RETRY_SECONDS', 900),
    'limit_wait_seconds' => env('FINANCIAL_AUTOMATION_LIMIT_WAIT_SECONDS', 86400),
    'min_filesystem_free_bytes' => env('FINANCIAL_AUTOMATION_MIN_FILESYSTEM_FREE_BYTES'),
    'max_database_bytes' => env('FINANCIAL_AUTOMATION_MAX_DATABASE_BYTES'),
    'min_quota_free_bytes' => env('FINANCIAL_AUTOMATION_MIN_QUOTA_FREE_BYTES'),
    'quota_report_path' => env('FINANCIAL_AUTOMATION_QUOTA_REPORT_PATH'),
    'quota_report_max_age_seconds' => env('FINANCIAL_AUTOMATION_QUOTA_REPORT_MAX_AGE_SECONDS'),
    'max_memory_bytes' => env('FINANCIAL_AUTOMATION_MAX_MEMORY_BYTES'),
];
