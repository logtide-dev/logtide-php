<?php

declare(strict_types=1);

return [
    'dsn' => env('LOGTIDE_DSN'),

    'service' => env('LOGTIDE_SERVICE', env('APP_NAME', 'laravel')),

    'environment' => env('LOGTIDE_ENVIRONMENT', env('APP_ENV', 'production')),

    'release' => env('LOGTIDE_RELEASE'),

    // null: the machine's name; an empty string sends none
    'hostname' => env('LOGTIDE_HOSTNAME'),

    'batch_size' => (int) env('LOGTIDE_BATCH_SIZE', 100),

    'flush_interval' => (int) env('LOGTIDE_FLUSH_INTERVAL', 5000),

    'max_buffer_size' => (int) env('LOGTIDE_MAX_BUFFER_SIZE', 20000),

    'max_retries' => (int) env('LOGTIDE_MAX_RETRIES', 30),

    'max_buffer_bytes' => (int) env('LOGTIDE_MAX_BUFFER_BYTES', 16777216),

    'max_batch_bytes' => (int) env('LOGTIDE_MAX_BATCH_BYTES', 5242880),

    'flush_timeout' => (int) env('LOGTIDE_FLUSH_TIMEOUT', 10000),

    'traces_sample_rate' => (float) env('LOGTIDE_TRACES_SAMPLE_RATE', 1.0),

    'debug' => (bool) env('LOGTIDE_DEBUG', false),

    'send_default_pii' => (bool) env('LOGTIDE_SEND_DEFAULT_PII', false),

    'breadcrumbs' => [
        'db_queries' => true,
        'cache' => true,
        'queue' => true,
        'http_client' => true,
    ],

    'tracing' => [
        // every database query becomes a CLIENT span of the active span (query text only, never bindings)
        'db_queries' => (bool) env('LOGTIDE_TRACE_DB_QUERIES', true),

        // every queue job becomes a CONSUMER span, independent of breadcrumbs.queue
        'queue' => (bool) env('LOGTIDE_TRACE_QUEUE', true),

        // jobs continue the trace of the request that dispatched them
        'queue_context' => (bool) env('LOGTIDE_TRACE_QUEUE_CONTEXT', true),
    ],

    // Paths to skip in the HTTP middleware
    'skip_paths' => [
        '/health',
        '/healthz',
    ],
];
