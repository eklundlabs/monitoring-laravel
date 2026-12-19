<?php

return [

    // Turn the whole package off without uninstalling it.
    'enabled' => env('EKLUNDLABS_MONITORING_ENABLED', true),

    // Only needed to report somewhere else, such as a local copy of Monitoring.
    'url' => env('EKLUNDLABS_MONITORING_URL', 'https://monitoring.eklundlabs.dev'),

    // The site's key, from its page in the dashboard. The key decides which
    // site the data belongs to. Check it with: php artisan eklundlabs-monitoring:test
    'token' => env('EKLUNDLABS_MONITORING_KEY'),

    // Sent along for reference. The dashboard names the site itself.
    'app' => env('APP_NAME', 'laravel'),
    // Lets you tell production, staging and local apart within one site.
    'env' => env('EKLUNDLABS_MONITORING_ENV', env('APP_ENV', 'production')),
    // The version of your code, such as a git sha or "2.3.12". Monitoring marks
    // each new one as a deploy and tells you which release an exception came
    // from. Left out, nothing is guessed: there are just no releases.
    'release' => env('EKLUNDLABS_MONITORING_RELEASE'),

    // Share of successful requests to keep (0.0 - 1.0). Failed requests,
    // requests with exceptions and slow requests are always kept.
    'sample_rate' => (float) env('EKLUNDLABS_MONITORING_SAMPLE_RATE', 1.0),
    'always_keep_slower_than_ms' => 1000,

    'capture' => [
        'queries' => true,
        'query_location' => true,   // file:line in your code that ran the query
        'events' => true,
        'cache' => true,
        'http' => true,
        'mail' => true,
        'notifications' => true,
        'logs' => 'warning',        // lowest log level to keep, or false
    ],

    // Send SQL with ? placeholders only. Bound values can hold personal data
    // (emails, names), so they stay in your app unless you turn this on.
    'query_bindings' => false,

    // Requests whose path matches one of these are not recorded.
    'ignore_paths' => [
        'up',
        'telescope*',
        'horizon*',
        'pulse*',
        '_debugbar*',
        'livewire/livewire.js*',
    ],

    // Long-running and noisy commands that should not become traces.
    'ignore_commands' => [
        'queue:work',
        'queue:listen',
        'horizon',
        'horizon:*',
        'schedule:run',
        'schedule:work',
        'eklundlabs-monitoring:*',
        'octane:*',
        'reverb:*',
        'tinker',
        'list',
        'help',
        'vendor:publish',
        'package:discover',
    ],

    // Events whose name starts with one of these are skipped (framework noise).
    'ignore_event_prefixes' => [
        'Illuminate\\',
        'Laravel\\',
        'eloquent.',
        'bootstrapped:',
        'bootstrapping:',
        'creating:',
        'composing:',
        'EklundLabs\\Monitoring\\',
    ],

    // Hard cap so one runaway request can't build a huge payload.
    'max_spans_per_trace' => 2000,

    'transport' => [
        // Seconds. Sending happens after the response has gone to the user,
        // but a hung connection still holds a PHP worker, so keep these short.
        'connect_timeout' => 1.0,
        'timeout' => 2.0,
        // After a failed send, stop trying for this many seconds.
        'backoff_seconds' => 30,
        // Queue workers and commands send in batches of this size, or every
        // flush_interval seconds, whichever comes first.
        'batch_size' => 50,
        'flush_interval' => 2.0,
    ],
];
