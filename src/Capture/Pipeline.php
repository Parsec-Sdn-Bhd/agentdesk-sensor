<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Capture;

use AgentDesk\Sensor\Capture\Breadcrumbs\BreadcrumbRing;
use AgentDesk\Sensor\Capture\Breadcrumbs\EnvironmentSnapshot;
use AgentDesk\Sensor\Contracts\Counter;
use AgentDesk\Sensor\Contracts\Sink;
use AgentDesk\Sensor\Scrub\Scrubber;
use AgentDesk\Sensor\Wire\EventEncoder;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Capture, scrub, deliver (flow A2). It never raises into the host. A scrub that fails on a value redacts that
 * value and the event is delivered (no rule may blind bug
 * detection); the redacted values are counted in `redacted_values`. An event that cannot be captured, encoded or delivered is
 * not delivered: the local `dropped_events` counter increments. Both counters reach the hub in the counts report. The event exists
 * only after the scrubber returned, and only the scrubbed values are ever put in it.
 */
final class Pipeline
{
    public const DROPPED = 'dropped_events';

    public const CAPTURED = 'captured_events';

    public const REDACTED = 'redacted_values';

    /**
     * The fields no client `value_pattern` rule reaches: the built-in floor still runs on them. `exception_class` is never scrubbed. The message is a LocalFingerprint input too, but it
     * is the free-text channel a client's rule exists for, so the STORED message stays under the rules. What GROUPS the event is `message_basis`, a keyed digest of the floor-only scrub (S40-011, DEV 8430).
     *
     * @return list<string>
     */
    public static function structural(): array
    {
        return ['stack_frames'];
    }

    public function __construct(
        private readonly CaptureException $capture,
        private readonly Scrubber $scrubber,
        private readonly EventEncoder $encoder,
        private readonly Sink $sink,
        private readonly Counter $counter,
        private readonly string $environment,
        private readonly ?string $release,
        private readonly string $basePath,
        private readonly ?BreadcrumbRing $ring = null,
        private readonly ?string $nodeId = null,
        private readonly ?string $fingerprintKey = null,
    ) {}

    public function handle(Throwable $e, ?Request $request): void
    {
        try {
            $raw = $this->capture->build($e, $request, $this->environment, $this->release, $this->basePath) + $this->requestPath($e, $request);
            $scrubbed = $this->scrubbed($raw);
            $this->sink->deliver($this->encoder->event($scrubbed));
            $this->captured();
        } catch (Throwable) {
            try {
                $this->counter->increment(self::DROPPED);
            } catch (Throwable) {
                // The counter must not become the outage either.
            }
        }
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed> the event, free text scrubbed, with the sensor-local fingerprint of the scrubbed values
     */
    private function scrubbed(array $raw): array
    {
        $event = $raw;
        $redacted = 0;
        $message = fn (): string => in_array('message', self::structural(), true) ? (string) $this->scrubber->scrubStructural((string) $raw['message']) : $this->scrubber->scrubText((string) $raw['message']);
        $event['message'] = $this->field($message, $redacted, Scrubber::REDACTED);
        foreach (['stack_frames', 'route', 'url_path', 'headers', 'input'] as $field) {
            $event[$field] = $this->field(fn (): mixed => in_array($field, self::structural(), true) ? $this->scrubber->scrubStructural($raw[$field]) : $this->scrubber->scrub($raw[$field]), $redacted, is_array($raw[$field]) ? [] : Scrubber::REDACTED);
        }
        if ($this->ring?->active() === true) {
            // The setting is on for this request: the SQL shapes go through the built-in floor ONCE, joined, never through a client's rules (T05), and a failure drops the field, not the event.
            $event['breadcrumbs'] = $this->field(fn (): array => $this->breadcrumbs(), $redacted, []);
            $event['environment'] = EnvironmentSnapshot::get();
        }
        $redacted += $this->scrubber->takeRedacted();
        $event['message_basis'] = $this->messageBasis((string) $raw['message']);
        if ($redacted > 0) {
            $this->count(self::REDACTED, $redacted);
        }
        $event['fingerprint'] = LocalFingerprint::of((string) $raw['exception_class'], $event['message'], $event['stack_frames']);

        return $event;
    }

    /**
     * The keyed digest of the floor-scrubbed, normalised message: HMAC-SHA256 with the client's own key, which is never sent. No key, or a floor scrub that
     * fails: null, and the hub groups by the message it was sent (version 1). The key's value never reaches an event, a log or an exception message.
     */
    private function messageBasis(string $message): ?string
    {
        if ($this->fingerprintKey === null || $this->fingerprintKey === '') {
            return null;
        }
        try {
            $floor = $this->scrubber->floorText($message);

            return $floor === null ? null : hash_hmac('sha256', LocalFingerprint::normalise($floor), $this->fingerprintKey);
        } catch (Throwable) {
            // Nothing here may drop a bug event: no basis, and the hub falls back to version 1.
            return null;
        }
    }

    /** @return list<string> */
    private function breadcrumbs(): array
    {
        $shapes = $this->ring?->take() ?? [];
        if ($shapes === []) {
            return [];
        }
        $text = (string) $this->scrubber->scrubStructural(implode("\n", $shapes));

        return BreadcrumbRing::bounded(explode("\n", $text));
    }

    /**
     * The request-path keys (numbers and one configured identifier, nothing free-text, so nothing to scrub). Only for an event raised inside an HTTP request.
     *
     * @return array<string, int|string>
     */
    private function requestPath(Throwable $e, ?Request $request): array
    {
        if ($request === null) {
            return [];
        }
        $start = $request->server('REQUEST_TIME_FLOAT');
        $out = [
            'duration_ms' => is_numeric($start) ? max(0, min(3_600_000, (int) round((microtime(true) - (float) $start) * 1000))) : 0,
            'status' => max(100, min(599, $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500)),
            'peak_memory' => max(0, min(1_099_511_627_776, memory_get_peak_usage(true))),
        ];
        if ($this->nodeId !== null && preg_match('/^[A-Za-z0-9._:\/-]{1,64}$/D', $this->nodeId) === 1) {
            $out['node_id'] = $this->nodeId;
        }

        return $out;
    }

    /** A field whose scrub throws as a whole is replaced by $fallback (the mark for text, an empty list for a list: nothing of it is sent) and counted; the event is delivered. */
    private function field(callable $scrub, int &$redacted, mixed $fallback): mixed
    {
        try {
            return $scrub();
        } catch (Throwable) {
            $redacted++;

            return $fallback;
        }
    }

    private function count(string $name, int $by): void
    {
        try {
            for ($i = 0; $i < min($by, 100); $i++) {
                $this->counter->increment($name);
            }
        } catch (Throwable) {
            // The counter must not become the outage either.
        }
    }

    /** The error-rate sample's source; a lost increment is only a lower rate, and it never counts as a dropped event. */
    private function captured(): void
    {
        try {
            $this->counter->increment(self::CAPTURED);
        } catch (Throwable) {
            // Never.
        }
    }
}
