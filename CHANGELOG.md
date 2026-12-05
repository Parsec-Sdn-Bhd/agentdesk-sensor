# Changelog

## 0.4.0

- Renamed from `parsec/agentdesk-sensor` to `parsec/runresq-sensor` (the product is now RunRESQ). No behaviour change.
- Namespace `RunResq\Sensor`, commands `runresq-sensor:*`, config file `config/runresq-sensor.php`, env keys `RUNRESQ_*`, headers `X-RunResq-*`.
- Upgrading from 0.3.x: `composer remove parsec/agentdesk-sensor`, `composer require parsec/runresq-sensor:^0.4.0`, rename the `AGENTDESK_*` keys in `.env` to `RUNRESQ_*`, and re-publish the config. Needs a hub on the same release.

## 0.3.2

- `php artisan agentdesk-sensor:verify`: sends the handshake and one test event, so the hub's onboarding Verify step can complete. Run it once after setting the env keys.

## 0.3.1

- Comment and documentation tidy; no behaviour change.

## 0.3.0

- Laravel 11, 12 and 13 supported (`illuminate/*` `^11.0|^12.0|^13.0`), PHP 8.2 or later.
- Captures uncaught exceptions, scrubs personal data on the client, buffers locally and sends to the hub's ingest contract (majors 4 and 3).
- Host metrics and request timing windows; optional app facts (off by default).
- Widget relay with a write-ahead report buffer.
- `agentdesk-sensor:doctor` checks the sensor's disk store as the current user.
