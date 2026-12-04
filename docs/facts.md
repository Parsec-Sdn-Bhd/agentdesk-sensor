# App facts (`POST /ingest/v4/facts`)

One closed document, sent by `agentdesk-sensor:facts` (scheduled every minute, only when `AGENTDESK_FACTS_ENABLED=true`; it sends at most one document a minute, one per closed 5-minute window, and at least one a day).
Same bearer key, `Accept`/`Content-Type: application/json`, timeouts, major-4-only rule and silence as the metrics path. The hub's schema is `AgentDesk\Sensor\Facts\FactsSchema` (the allowlist lives there and nowhere else).

## What is sent, and what never is

| Fact | Sent | Never sent |
|---|---|---|
| Versions | PHP version, Laravel version, the release id the host already reports (`AGENTDESK_RELEASE`, omitted when unset) | extensions, packages, paths, environment |
| Packages | `[{name, version}]` of the installed Composer packages (name and pretty version only, root package excluded, at most 300, sorted), on the daily document only; switch `AGENTDESK_FACTS_PACKAGES` (default true, within facts); a version that is not a release shape (`v12.0.1`, `1.2`, `3.0.0-RC1`) such as `dev-main` or a branch alias is sent as the literal `dev`, so a branch name never leaves the host | install paths, reference hashes, source URLs, anything not name/version-shaped (dropped) |
| Scheduled jobs | the command SIGNATURE without arguments (`reports:send`), or the label the host gave with `->name()` when it matches `[A-Za-z0-9 ._:\\-]{1,64}` (any other label is sent as `task`), or `closure`; the cron expression; when it last ran; how long; `ok`/`failed`/`skipped` | arguments, options, the shell line, output, exception messages |
| Outside services | the lower-case host NAME (`api.vendor.com`) per 5-minute window (a host with more than 3 labels, or more than 20 subdomains of one parent in a window, is sent as `*.parent`; `AGENTDESK_FACTS_HOSTS_ALLOW=a.b.com,c.d.com` lists names never collapsed): calls, errors (connection failures and 5xx), p95 ms; at most 50 hosts | scheme, port, user, password, path, query, request or response; IP literals; single-label and internal names (`.internal`, `.local`, `.svc`, `.test`, ...); the hub's own host |
| Slow queries | the statement TEXT with every literal removed, its sha256, count, max and p95 ms, the route TEMPLATE (`/orders/{id}`, or `null` outside a request) per window; at most 50 | bindings (never read), values, comments, the connection name, the table's data; any statement the normaliser does not fully understand is sent as `SELECT unparsed` (its verb and the word) |

## Slow queries: how the statement is cleaned

From `QueryExecuted->sql` only. Removed: strings (`''` doubled, backslash, `E''`, `X''`, `B''`, `N''`, `U&''`, `_utf8''`, `$$..$$`, `$tag$..$tag$`, and every double-quoted token on mysql, mariadb and sqlite), numbers, hex, `TRUE`/`FALSE`/`NULL`, `$1` parameters, comments (`--`, `#` in MySQL, `/* */`), `IN (...)` lists and extra `VALUES` rows. Identifiers are kept (schema-qualified names too); a quoted identifier that is not `[A-Za-z0-9_.$]{1,64}` (a dynamic name that may carry data) becomes `?`; quotes around kept ones are dropped. Comments, including sqlcommenter tags, are removed whole. Over 2000 bytes the text is cut at 2000. **The statement is read under every reading a server setting allows** (a backslash that escapes a quote or not; `standard_conforming_strings`, `NO_BACKSLASH_ESCAPES`, `ANSI_QUOTES`) **and the readings must agree**; MySQL's `--x` (not a comment), `/*! */` executable comments, and a bare CR inside a line comment are not understood. **If the tokenizer meets anything it does not fully understand the whole statement is replaced by `<VERB> unparsed`** (unterminated string or comment, control character, invalid UTF-8, a driver other than mysql/mariadb/pgsql/sqlite/sqlsrv, a stray backslash or brace; a backslash read two ways that disagree).
`SELECT unparsed` statements share one fingerprint: the hub cannot tell them apart, by design.

Threshold `AGENTDESK_SLOW_QUERY_MS` (default 500, clamped 50 to 60000). At most 20 slow statements per process per 5-minute window are recorded (the sampling and memory bound); `count` is of the recorded ones.

Residual risk, stated: a host name under 4 or fewer labels can still carry data (`ali-acme.vendor.com`); the sensor cannot tell. On sqlite and mysql the quoted identifiers are given up (`?`) because those engines read a double-quoted token as a string.

## Cost, off and failure

Off (the default): no listener is registered, nothing is written, nothing is scheduled. On: one try/catch listener per event; a line is appended to a file under `storage/agentdesk-sensor/facts` (bounded: 14 slots a kind, 1 MiB a file, nothing when no `schedule:run` has drained for two hours); no query of its own; nothing is thrown into the host; the only line it ever writes to the host's log is one fixed sentence, once a day, when the hub drops a document (413, 422). Turn facts off and the next `agentdesk-sensor:flush` removes everything they left under `storage/agentdesk-sensor`. A hub that answers 404, 426 or any other 4xx but 401, 413, 422 and 429 is not asked again for a day, silently (counted locally as `facts_rejected`); 413 and 422 drop that one document only (counted, one fixed local warning a day with no content) and sending continues; 401 keeps the document, asks again in an hour (not every minute) and leaves the stop to the sensor's shared halt rule; a 429, 5xx or no answer keeps the same document (same `document_id`) for the next run.

## Exact shape

```json
{
  "sensor_version": "0.3.0",
  "contract_version": 4,
  "payload_type": "facts",
  "document_id": "3f6a2c1e-8b4d-4e2a-9c7f-1a2b3c4d5e6f",
  "instance": "web-1",
  "observed_at": "2026-12-01T10:00:00Z",
  "versions": { "php": "8.4.1", "framework": "12.0.0", "app": "v2.9.1" },
  "packages": [ { "name": "laravel/framework", "version": "v12.0.1" } ],
  "scheduled_jobs": [
    { "name": "reports:send", "cron": "*/5 * * * *", "last_run_at": "2026-12-01T09:55:00Z", "duration_ms": 1200, "outcome": "ok" }
  ],
  "outside_services": [
    { "host": "api.vendor.com", "window_start": "2026-12-01T09:50:00Z", "window_seconds": 300, "calls": 10, "errors": 1, "p95_ms": 400 }
  ],
  "slow_queries": [
    {
      "fingerprint": "<sha256 hex of sql>",
      "sql": "select * from users where id = ?",
      "count": 3, "max_ms": 900, "p95_ms": 800,
      "route": "/users/{id}",
      "window_start": "2026-12-01T09:50:00Z", "window_seconds": 300
    }
  ]
}
```

Rules the hub applies (`FactsSchema::errors`): every level is closed (an unknown key refuses the whole document); `packages` is optional (present only on the daily document, at most 300); `instance` and `app` are optional and absent, never null; `route` is always present and is a route template or `null`; `scheduled_jobs` at most 100, `outside_services` at most 50, `slow_queries` at most 50, each possibly empty; `errors <= calls`; `p95_ms <= max_ms` for queries; `outcome` is `ok`, `failed` or `skipped`; `sql` holds no quote, no backslash and no control character; all times are UTC `Z`. A document with no activity (only `versions`) is the daily heartbeat. `scheduled_jobs` is the latest run of each job seen in the window: the hub keeps the newest `last_run_at` per `name`.

Old hub, old sensor: a hub with no `/facts` route answers 404 (or 426) and the sensor stops for a day; an old sensor never calls it, which the hub must read as "not reported", never unhealthy.

## Error percentage per route

Not changed. The `requests` rollup already carries a status class (`2xx`..`5xx`) per route template with counts, so the failed share per route is `(4xx+5xx) / all` computed hub-side from what is already sent.

On sqlite every double-quoted token is `?`, so Laravel's quoted identifiers (`"users"`) become `?` and statements of one shape share a fingerprint there; the slow-query fact is much less useful on sqlite by design.

## Sensor health (optional `health` object)

When the sensor's own disk store cannot be used by the user running the scheduler (php-fpm and the scheduler as different users, S99-007), the facts document carries `"health": {"codes": ["store_foreign", "drain_stale"]}`. It is sent whenever the codes change (an empty list once on recovery) and on the daily document. The codes come from the closed list `drain_stale`, `store_foreign`, `store_missing`, `store_unwritable`, `windows_stuck`, sorted; the object has no other key, and the schema refuses anything else. No unix id, path or user name is ever in it. It is built in memory, not read from the store, so an unusable store can still report itself.
