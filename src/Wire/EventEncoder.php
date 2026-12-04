<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Wire;

use AgentDesk\Sensor\Scrub\Scrubber;
use AgentDesk\Sensor\Sensor;

/**
 * The scrubbed event as the ingest contract's batch member (ARCHITECTURE.md §5.1, the hub's `ReceiveEventsRequest`).
 * Closed shapes only: `request_context` is `{http_method, url_path, headers: [{name, value}], input: [{name, value}]}`,
 * because the hub refuses open arrays on its routes. The sensor-local `fingerprint` is dropped: the hub computes its
 * own and counts a supplied one.
 */
final class EventEncoder
{
    /** Pairs per list: the scrubber already caps each array's entries; flattening nested input must not exceed it. */
    public const MAX_PAIRS = Scrubber::MAX_ENTRIES;

    /** @param  ?string  $releaseCommit  the commit the host runs; sent only when it is exactly 40 lowercase hex, else the field is omitted (the hub would reject the event for a malformed one) */
    public function __construct(private readonly ?string $releaseCommit = null) {}

    /**
     * @param  array<string, mixed>  $event  a scrubbed event
     * @return array<string, mixed>
     */
    public function event(array $event): array
    {
        $encoded = [
            'sensor_version' => Sensor::VERSION,
            'exception_class' => $event['exception_class'],
            'environment_name' => $event['environment_name'],
            'release_version' => $event['release_version'],
            'occurred_at' => $event['occurred_at'],
            'message' => $event['message'],
            'route' => $event['route'],
            'stack_frames' => $event['stack_frames'],
        ];
        if (is_string($event['sensor_event_id'] ?? null) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $event['sensor_event_id']) === 1) {
            $encoded['sensor_event_id'] = $event['sensor_event_id'];
        }
        if (is_string($event['message_basis'] ?? null) && preg_match('/^[0-9a-f]{64}\z/', $event['message_basis']) === 1) {
            $encoded['message_basis'] = $event['message_basis'];
        }
        if ($this->releaseCommit !== null && preg_match('/^[0-9a-f]{40}\z/', $this->releaseCommit) === 1) {
            $encoded['release_commit'] = $this->releaseCommit;
        }
        foreach (['duration_ms', 'status', 'peak_memory', 'node_id', 'breadcrumbs', 'environment'] as $key) {
            if (isset($event[$key]) && $event[$key] !== [] && $event[$key] !== '') {
                $encoded[$key] = $event[$key];
            }
        }
        if ($event['http_method'] !== null) {
            $encoded['request_context'] = [
                'http_method' => $event['http_method'],
                'url_path' => $event['url_path'],
                'headers' => $this->pairs($event['headers']),
                'input' => $this->pairs($event['input']),
            ];
        }

        return $encoded;
    }

    /**
     * A batch envelope for a sender (S6-006): the sensor version and its events.
     *
     * @param  list<array<string, mixed>>  $events  already encoded
     * @return array{sensor_version: string, events: list<array<string, mixed>>}
     */
    public function batch(array $events): array
    {
        return ['sensor_version' => Sensor::VERSION, 'events' => $events];
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return list<array{name: string, value: string}>
     */
    private function pairs(array $values, string $prefix = ''): array
    {
        $pairs = [];
        foreach ($values as $key => $value) {
            $name = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            if (is_array($value)) {
                array_push($pairs, ...$this->pairs($value, $name));
            } else {
                $pairs[] = ['name' => $name, 'value' => is_bool($value) ? ($value ? 'true' : 'false') : (string) $value];
            }
            if (count($pairs) >= self::MAX_PAIRS) {
                return array_slice($pairs, 0, self::MAX_PAIRS);
            }
        }

        return $pairs;
    }
}
