# parsec/agentdesk-sensor

Read-only mirror of the AgentDesk sensor; issues welcome.

AgentDesk's client-side sensor: it captures an exception in a Laravel application, scrubs personal data on the client,
buffers the event locally and sends it to the hub's ingest contract (`POST /ingest/v{n}/events`).

## Install

```bash
composer require parsec/agentdesk-sensor
```

Supported: PHP 8.2 or later and Laravel 11, 12 or 13 (the package is auto-discovered: no provider to register). Then set these in the application's `.env` (the endpoint and the key come from your AgentDesk operator; the key is shown once when it is issued):

```dotenv
AGENTDESK_ENDPOINT=https://your-agency.agentdesk.example
AGENTDESK_API_KEY=...
AGENTDESK_RELEASE=v1.4.2
AGENTDESK_ENVIRONMENT=production
```

then run `php artisan agentdesk-sensor:verify` once: it sends the handshake and one test event, which the hub's onboarding Verify step waits for (that event is marked as a test: it is stored but never becomes a ticket). It prints only status lines and exits non-zero, with a plain reason, if the hub cannot be reached or refuses the key.

Also make sure the application's scheduler runs (`php artisan schedule:run` every minute, see below). The next uncaught exception is captured, scrubbed on your server and sent to AgentDesk. Every other key is optional and listed in the table that follows.

Every setting (the installation's key is issued by the operator, `POST /sensors`):

| Variable | Meaning |
|---|---|
| `AGENTDESK_ENDPOINT` | The hub's tenant host, e.g. `https://acme.agentdesk.example` |
| `AGENTDESK_API_KEY` | This installation's API key (shown once when issued) |
| `AGENTDESK_CONTRACT` | The ingest contract major (default 4) |
| `AGENTDESK_RELEASE`, `AGENTDESK_ENVIRONMENT` | The release the app runs and its environment name |
| `AGENTDESK_RELEASE_COMMIT` | Optional: the exact 40-character lowercase git commit the app runs; sent with each event so a diagnosis checks out that code. Omitted when unset or malformed |
| `AGENTDESK_FINGERPRINT_KEY` | Optional secret that lets the hub group one bug the same way whatever a PII rule redacts. The sensor sends only a keyed digest of the message, never the key. Every node of one system must share the same value; changing it splits that system's open groups once. Unset: no digest is sent and the hub groups by the message it receives |
| `AGENTDESK_BUFFER_PATH` | Where the ring buffer lives (default `storage/agentdesk-sensor/buffer`) |
| `AGENTDESK_SENSOR_ENABLED` | `false` installs no hook (default `true`) |
| `AGENTDESK_WIDGET_PREFIX` | Route prefix of the widget relay (default `agentdesk`) |
| `AGENTDESK_REPORT_BUFFER_MAX` | Most widget reports buffered during a hub outage (default 1000) |
| `AGENTDESK_METRICS_ENABLED`, `AGENTDESK_METRICS_INTERVAL` | Host health sampling: on by default, every 60 seconds |
| `AGENTDESK_INSTANCE` | Optional name of this node in the hub |
| `AGENTDESK_METRICS_QUEUES`, `AGENTDESK_METRICS_MOUNTS` | Optional lists of queues and disk mounts to sample (at most 20 each) |
| `AGENTDESK_REQUESTS_ENABLED` | Request timing windows for the performance view (default `true`) |
| `AGENTDESK_FACTS_ENABLED`, `AGENTDESK_SLOW_QUERY_MS`, `AGENTDESK_FACTS_PACKAGES`, `AGENTDESK_FACTS_HOSTS_ALLOW` | App facts, see below (off by default; 500 ms; packages on; no extra hosts) |

Without both an endpoint and a key nothing is sent and nothing is buffered.

## The host must run `schedule:run`

Events are written to a local ring buffer first. Where the web server detaches the client before the application finishes (PHP-FPM, LiteSpeed) they are also sent right after the response; under mod_php, `artisan serve` or CGI the client would wait for that, so the sensor does not try and only the scheduler sends. A failed send leaves the event
in the buffer, and retries (30 s, doubling to 5 minutes, with up to 20 % jitter on top) are driven by the scheduled command
`agentdesk-sensor:flush`, which the package schedules every minute. **The application must run Laravel's scheduler
(`php artisan schedule:run` every minute)**: without it a buffered event leaves only when the next exception is captured.

## Maintenance windows

While the hub is in a planned maintenance window it keeps accepting events and may add `data.buffer_until` (an RFC 3339 UTC instant) to a 202. The flusher then sends no further batch that round and makes its next call at that instant, or five minutes later if that is sooner, so it calls less often but never stops. A past, malformed or missing value changes nothing.

## The buffer

At most 10,000 events or 48 hours, whichever binds first; the oldest is evicted first, counted, and reported to the hub as
an overflow (dropped count and window) once the hub is reachable again. The buffer holds the scrubbed wire event and the
time it was buffered, nothing else. If the buffer cannot be written (a full disk) the event is dropped and counted in
`dropped_events`; the sensor never raises into the application.

## Server metrics (sensor contract v4)

The package also samples the host's health once a minute (`agentdesk-sensor:sample`, scheduled with the flush; the same `schedule:run`): queue depth, oldest job age and failed jobs, worker heartbeat, scheduler tick, cache reachability and latency, errors per minute, load, memory, disk and the database's ping, connections and size. Each reading is a number with a name from a closed list; there is no free text, and `subject` and `instance` are identifiers only. Set `AGENTDESK_INSTANCE` when the app runs on several servers; `AGENTDESK_METRICS_INTERVAL` (60-300 seconds, default 60) and `AGENTDESK_METRICS_ENABLED=false` control the rest. `AGENTDESK_METRICS_QUEUES` (`default,emails`) names the queues to read, one set of readings each, and `AGENTDESK_METRICS_MOUNTS` (`app=/var/www,data=/var/data`) names the disk mounts; what is sent is the name, never the path. Up to 20 of each; a malformed entry is skipped and counted in `sampler_failures`. Unset, the connection's own queue and the app's volume (`app`) are read, as before. Nothing is discovered.

The sampler never runs in a request. Every collector is isolated (a failing one costs its own metrics and a count, `sampler_failures`), the whole run has a 5 second budget, the database reads are three read-only statements on the default connection, and a queue worker's loop writes one cache key at most every 15 seconds as its heartbeat. A metric a collector cannot read is left out, never sent as 0.

Contract fallback: events are sent on the configured major and, on a 426, resent on the next one down (3 is the floor) with the answer remembered for ten minutes; metrics are sent on major 4 only and, where the hub does not accept it, are dropped and counted as `metrics_dropped_contract`. Metrics are droppable and never touch the event buffer: a batch is queued (own directory, at most 120 batches or 2 hours) only while the event buffer holds under half its cap, otherwise it is dropped and counted; the dropped count rides in the next batch as `dropped` and is cleared only by a 2xx. A hub that refuses metrics (a 4xx other than 429) costs the sensor nothing: the batch is discarded and counted in `metrics_rejected`. **The hub must publish a platform-settings version with `sensor_contract_majors` `[4, 3]` before this version is installed**, because the package now speaks `/ingest/v4`.

## App facts (off by default)

`AGENTDESK_FACTS_ENABLED=true` turns on a second, separate document (`POST /ingest/v4/facts`): PHP, framework and release versions, the scheduled jobs' last runs, the outside hosts the app calls (host name only) and its slow queries with every literal removed. It needs the scheduler and a hub that accepts it; an older hub answers 404 and the sensor stops asking for a day, silently. Off, nothing listens and nothing is written. [docs/facts.md](docs/facts.md) lists exactly what is sent, what never is, the cleaning rules and the JSON shape.

## The reporter widget's relay

The widget (`resources/dist/agentdesk-widget.js`) never talks to the hub and never holds the key. It posts to **your** application, and the package relays the report with the
installation's key. Three routes are registered, under `AGENTDESK_WIDGET_PREFIX` (default `agentdesk`), with **no** `web` middleware: no session, no CSRF token and no cookie,
because the reporter is anonymous. Add a throttle with `agentdesk-sensor.widget.middleware`. With no endpoint and key, or `AGENTDESK_SENSOR_ENABLED=false`, all three answer the same 404.

| Route | What it does |
|---|---|
| `GET /agentdesk/agentdesk-widget.js` | The bundle, with `ETag: "sha256-<hex>"` and `Content-Digest`: the hash the release process names, **`shasum -a 256 packages/sensor/resources/dist/agentdesk-widget.js`**. Rebuild with `npm run build:widget` (a test fails when the committed file is stale). |
| `POST /agentdesk/report` | Validates the report (the hub's own rules), forwards it to `POST /ingest/v{n}/tickets` and answers what the hub answered. |
| `GET /agentdesk/config` | The hub's `GET /ingest/v{n}/config` (`locale`, `widget_enabled`), kept for 60 seconds (the hub allows 60 requests a minute per installation). |

Mount it with `AgentDeskWidget.mount({ endpoint: '/agentdesk/report', configEndpoint: '/agentdesk/config' })`.

- **Same origin only.** A request whose `Origin` is another host or not an `http(s)` URL, or whose `Sec-Fetch-Site` is not `same-origin`, is `403 forbidden_origin` and nothing is forwarded. The port and the scheme are not compared with the request's (behind a TLS-terminating proxy an honest page would be refused), so a page on the same host at another port, in a browser that sends no `Sec-Fetch-Site`, is not refused. No CORS header is ever sent.
- **What comes back.** The hub's 2xx and 4xx pass through (status, an integer `Retry-After`, the JSON body; no other hub header). A 5xx other than 502/503/504 is `502 {"error":"upstream_error"}`.
- **A hub that cannot be reached** (no answer, 502, 503, 504) leaves the report in the buffer under `storage/agentdesk-sensor/buffer/reports` (mode 0600) and answers `202 {"data":{"buffered":true}}`: no reference is promised.
  `agentdesk-sensor:flush` (the scheduler, as for events) delivers it later with the same `Idempotency-Key`, the reporter's address and the original submission time (`submitted_at`).
  If the buffer cannot be written, is full (`AGENTDESK_REPORT_BUFFER_MAX`, default 1000) or one address already has 20 undelivered reports, the answer is `503 {"error":"capture_failed"}`; a full buffer refuses, it never drops an older report. A report is kept at most 48 hours.
- **What the buffer holds.** The free text of a buffered report (`description`, `route`, `browser`, `release_version`) is scrubbed with the PII rules of your client (the built-ins plus the rules you set in the console) BEFORE it is written, and the contact email is encrypted with your application's key (`APP_KEY`; if the key changes, an old entry is still delivered, without its contact email). If the scrub or the encryption fails, the answer is `503 capture_failed` and nothing is buffered. The reporter's IP address is still held in the clear until the report is delivered or expires, and a report buffered by an older version of the package is delivered as it was written. The hub therefore receives `[REDACTED]` in place of matched text for a report that was delivered after an outage.
- **The reporter's address** sent to the hub is Laravel's `$request->ip()`; the package reads no forwarding header and ignores a `reporter_address` in the body. **Behind a load balancer, configure Laravel's trusted proxies**: otherwise `ip()` is the balancer's address, every reporter shares one bucket (20 reports an hour) and the hub will answer 429 to all of them.


## One user for php-fpm and the scheduler (or a shared group)

The sensor's disk store (`storage/agentdesk-sensor`) is written by php-fpm (request and facts windows) and drained by `schedule:run`. If those run as different unix users and the scheduler's user cannot read, rename or delete what fpm wrote, the drain finds nothing to do and telemetry silently stops.

Recommended: run php-fpm and the scheduler as the SAME user. Otherwise use a shared group: put both users in it, make `storage/agentdesk-sensor` group-owned with mode `2770` (setgid), and give php-fpm (`UMask=0007` in its unit or `umask` in the pool) and the scheduler the umask `0007`. The sensor itself never changes owners and never widens a mode beyond the owner's `0700`/`0600`.

Check it as each user: `php artisan agentdesk-sensor:doctor` (alias `agentdesk-sensor:status`) prints unix ids, modes, window counts and the drain marker, names each problem with its remedy and exits 1 on a problem. The scheduled sampler runs the same check, counts `store_unhealthy`, writes at most one fixed log line an hour (problem codes only, no path or content) and, when the facts document is enabled, reports the same problem codes (a closed list, no path, user id or content) as `health: {codes: [...]}` on the facts document whenever they change and once a day.

## Installing from a private repository

Until the package is published on Packagist, install it from a private source: in the application's `composer.json` add a `path` repository (a checkout of this monorepo's `packages/sensor`, `options.symlink` false) or a `vcs` repository on the monorepo with a `packages/sensor` subdirectory strategy such as a split repository, then `composer require parsec/agentdesk-sensor:@dev`. It needs PHP 8.2+ and Laravel 11, 12 or 13 (`illuminate/*` `^11.0|^12.0|^13.0`; Laravel 10 is not supported). The service provider is discovered automatically; there is no `version` field, so Composer takes the version from the branch or tag.
