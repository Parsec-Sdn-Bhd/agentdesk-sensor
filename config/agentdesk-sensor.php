<?php

declare(strict_types=1);

return [
    // The release the host app runs (the ingest contract requires it); 'unknown' when unset.
    'release_version' => env('AGENTDESK_RELEASE'),

    // Optional: the 40-character lowercase git commit the app runs. When valid it is sent with each event and the hub's sandbox checks out that commit; when unset or malformed it is omitted.
    'release_commit' => env('AGENTDESK_RELEASE_COMMIT'),

    // Optional secret that lets the hub group the same bug the same way whatever a PII rule redacts. The sensor sends only a keyed digest of the message, never the key.
    // Every node of one system must share the same value; changing it splits that system's open groups once. Unset: no digest is sent and the hub groups by the message it receives.
    'fingerprint_key' => env('AGENTDESK_FINGERPRINT_KEY'),

    // Defaults to the host's APP_ENV.
    'environment' => env('AGENTDESK_ENVIRONMENT'),

    // The hub's tenant host, e.g. https://acme.agentdesk.example, and this installation's API key (POST /sensors issues it).
    // Without both, nothing is sent and nothing is buffered.
    'endpoint' => env('AGENTDESK_ENDPOINT'),

    'api_key' => env('AGENTDESK_API_KEY'),

    // The ingest contract major this package speaks (POST /ingest/v{n}/events).
    'contract_major' => (int) env('AGENTDESK_CONTRACT', 4),

    // Where the ring buffer lives; storage/agentdesk-sensor/buffer when unset.
    'buffer_path' => env('AGENTDESK_BUFFER_PATH'),

    // The widget relay (the reporter widget posts to the client application, never to the hub). `prefix` is the URL path of the three routes
    // (POST report, GET config, GET agentdesk-widget.js); `middleware` is what the host adds to them (a throttle; never `web`: the reporter has no session);
    // `report_buffer_max` is how many undelivered reports the host's disk may hold (a full buffer refuses the next report; 1-10000).
    'widget' => [
        'prefix' => env('AGENTDESK_WIDGET_PREFIX', 'agentdesk'),
        'middleware' => [],
        'report_buffer_max' => (int) env('AGENTDESK_REPORT_BUFFER_MAX', 1000),
    ],

    // The metrics sampler (sensor contract v4). `interval` is seconds between samples (60-300; the scheduler ticks once a minute);
    // `instance` names this server when the app runs on several (letters, digits and . _ : / - only; omitted when unset).
    'metrics' => [
        'enabled' => (bool) env('AGENTDESK_METRICS_ENABLED', true),
        'interval' => (int) env('AGENTDESK_METRICS_INTERVAL', 60),
        'instance' => env('AGENTDESK_INSTANCE'),
        // Queues to read, by name (`default,emails`; up to 20), and mounts as `name=path` (`app=/var/www,data=/var/data`; up to 20).
        // The subject sent is the name, never the path. Unset: the connection's own queue and the app's volume as `app`.
        'queues' => env('AGENTDESK_METRICS_QUEUES'),
        'mounts' => env('AGENTDESK_METRICS_MOUNTS'),
    ],

    // Request-path telemetry: a terminable middleware appends one line per request to a window file; `enabled` false installs no middleware. Needs the metrics sampler on.
    'requests' => [
        'enabled' => (bool) env('AGENTDESK_REQUESTS_ENABLED', true),
    ],

    // App facts: the app's PHP, framework and release versions, the scheduled jobs' last runs (name, cron, duration, outcome), the outside services it calls (host NAME, calls, errors, p95) and its slow queries
    // (the statement with EVERY literal removed, never a value or a binding). One closed document, POST /ingest/v4/facts, every five minutes at most. OFF by default; docs/facts.md lists exactly what is sent.
    // `slow_query_ms` is the threshold (50-60000). Needs the endpoint, the API key and the Laravel scheduler.
    'facts' => [
        'enabled' => (bool) env('AGENTDESK_FACTS_ENABLED', false),
        'slow_query_ms' => (int) env('AGENTDESK_SLOW_QUERY_MS', 500),
        // Outside hosts with more than 3 labels, or more than 20 subdomains of one parent in a window, are sent as `*.parent`. Hosts listed here (comma separated, up to 50) are never collapsed.
        // The installed Composer packages (name and version only), once a day with the facts document. Within `enabled`.
        'packages' => (bool) env('AGENTDESK_FACTS_PACKAGES', true),
        'hosts_allow' => env('AGENTDESK_FACTS_HOSTS_ALLOW'),
    ],

    // Master switch: false installs no hook at all, and the widget relay answers 404.
    'enabled' => (bool) env('AGENTDESK_SENSOR_ENABLED', true),
];
