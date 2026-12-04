<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Buffer;

use Closure;
use Throwable;

/**
 * The widget relay's write-ahead buffer (A3): reports the hub could not take, each acknowledged to the reporter as "received" and so a PROMISE.
 * Unlike the events ring it never evicts: a full buffer REFUSES the new report, because dropping an older one would break a promise already made.
 *
 * - One file per report in `entries/`, written under `add.lock` to `tmp/` and renamed into place (mode 0600 in a 0700 directory: it holds the reporter's words and
 *   address). The file name sorts in arrival order and ends `-<12 hex of sha256(reporter address)>` (or `-none`), so the per-address allowance is counted from names alone.
 * - At most `$max` undelivered entries in all and `$perAddress` per reporter address (the hub's own 20 an hour), so one address cannot fill the buffer during an
 *   outage; entries with no resolvable address share one allowance. `add()` returns null on success or the reason it refused.
 * - Its own send schedule (`meta.json`: attempt, next_attempt_at, halted_version), so a report 429 or 5xx never delays the events and the reverse.
 * - An entry older than `$maxAgeSeconds` (48 hours, as the events ring) is expired by `expire()`; a corrupt file is removed.
 */
final class ReportBuffer
{
    public const MAX_REPORTS = 1000;

    public const MAX_PER_ADDRESS = 20;

    public const MAX_AGE_SECONDS = 172_800;

    /** The body key under which a buffered report's contact email is held, encrypted (the plain `contact_email` of an entry written before the fix is still read). */
    public const ENCRYPTED_EMAIL = 'contact_email_enc';

    public const FULL = 'full';

    public const ADDRESS_FULL = 'address_full';

    public const WRITE_FAILED = 'write_failed';

    /** @var Closure(): float */
    private readonly Closure $clock;

    /** @var Closure(string, string): (int|false) */
    private readonly Closure $writer;

    /**
     * @param  Closure(): float|null  $clock  seconds since the epoch, `microtime(true)` by default
     * @param  Closure(string, string): (int|false)|null  $writer  what puts the bytes of an entry in its temporary file, `file_put_contents` by default; a test injects a short one (a full disk)
     */
    public function __construct(
        private readonly string $dir,
        ?Closure $clock = null,
        private readonly int $max = self::MAX_REPORTS,
        private readonly int $perAddress = self::MAX_PER_ADDRESS,
        private readonly int $maxAgeSeconds = self::MAX_AGE_SECONDS,
        ?Closure $writer = null,
    ) {
        $this->clock = $clock ?? fn (): float => microtime(true);
        $this->writer = $writer ?? fn (string $path, string $bytes): int|false => @file_put_contents($path, $bytes);
    }

    /**
     * @param  array{idempotency_key: string, reporter_address: ?string, submitted_at: string, body: array<string, string>}  $report
     * @return string|null null when stored, else FULL, ADDRESS_FULL or WRITE_FAILED
     */
    public function add(array $report): ?string
    {
        $lock = null;
        try {
            if (! $this->ensureDirectories()) {
                return self::WRITE_FAILED;
            }
            $lock = @fopen("{$this->dir}/add.lock", 'c');
            if ($lock === false || ! flock($lock, LOCK_EX)) {
                return self::WRITE_FAILED;
            }
            $names = $this->names();
            if (count($names) >= $this->max) {
                return self::FULL;
            }
            $key = self::addressKey($report['reporter_address']);
            $same = count(array_filter($names, fn (string $name): bool => str_ends_with($name, "-{$key}")));
            if ($same >= $this->perAddress) {
                return self::ADDRESS_FULL;
            }
            $now = ($this->clock)();
            $name = sprintf('%016d%07d%s-%s', (int) ($now * 1_000_000), (int) getmypid(), bin2hex(random_bytes(3)), $key);
            $json = json_encode($report + ['buffered_at' => RingBuffer::rfc($now), 'retry_at' => null], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

            return $this->write($name, $json) ? null : self::WRITE_FAILED;
        } catch (Throwable) {
            return self::WRITE_FAILED;
        } finally {
            if (is_resource($lock)) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /**
     * The oldest entries first, up to $max, each with the id `remove()` takes.
     *
     * @return list<array{id: string, idempotency_key: string, reporter_address: ?string, submitted_at: string, body: array<string, string>, retry_at: ?float}>
     */
    public function peek(int $max): array
    {
        $entries = [];
        foreach ($this->names() as $name) {
            if (count($entries) >= $max) {
                break;
            }
            $entry = $this->read($name);
            if ($entry === null) {
                @unlink("{$this->dir}/entries/{$name}.json");

                continue;
            }
            $entries[] = $entry;
        }

        return $entries;
    }

    public function remove(string $id): void
    {
        @unlink("{$this->dir}/entries/{$id}.json");
    }

    /** Keeps the entry and marks it not to be tried before $at (a 429 for ONE reporter must not hold the others back). */
    public function retryNotBefore(string $id, float $at): void
    {
        $entry = $this->read($id);
        if ($entry === null) {
            return;
        }
        $json = json_encode([...$this->raw($id), 'retry_at' => $at], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->write($id, $json);
    }

    /** @return int how many entries were older than the maximum age and were removed (exactly the maximum is still held) */
    public function expire(): int
    {
        $removed = 0;
        $now = (int) round(($this->clock)() * 1_000_000);
        foreach ($this->names() as $name) {
            if ($now - (int) substr($name, 0, 16) > $this->maxAgeSeconds * 1_000_000 && @unlink("{$this->dir}/entries/{$name}.json")) {
                $removed++;
            }
        }

        return $removed;
    }

    public function count(): int
    {
        return count($this->names());
    }

    /** @return array{attempt: int, next_attempt_at: float, halted_version: ?string, alarms: list<string>} */
    public function state(): array
    {
        $decoded = is_file("{$this->dir}/meta.json") ? json_decode((string) @file_get_contents("{$this->dir}/meta.json"), true) : null;
        $meta = is_array($decoded) ? $decoded : [];

        return [
            'attempt' => (int) ($meta['attempt'] ?? 0),
            'next_attempt_at' => (float) ($meta['next_attempt_at'] ?? 0.0),
            'halted_version' => is_string($meta['halted_version'] ?? null) ? $meta['halted_version'] : null,
            'alarms' => array_values(array_filter((array) ($meta['alarms'] ?? []), 'is_string')),
        ];
    }

    /** @param  Closure(array<string, mixed>&): void  $change */
    public function mutate(Closure $change): bool
    {
        if (! $this->ensureDirectories()) {
            return false;
        }
        $lock = @fopen("{$this->dir}/meta.lock", 'c');
        if ($lock === false) {
            return false;
        }
        try {
            if (! flock($lock, LOCK_EX)) {
                return false;
            }
            $meta = $this->state();
            $change($meta);
            $json = json_encode($meta, JSON_THROW_ON_ERROR);
            $tmp = "{$this->dir}/tmp/meta-".bin2hex(random_bytes(4)).'.tmp';
            if (@file_put_contents($tmp, $json) === strlen($json) && @rename($tmp, "{$this->dir}/meta.json")) {
                return true;
            }
            @unlink($tmp);

            return false;
        } catch (Throwable) {
            return false;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** The reporter address as it appears in a file name: 12 hex of its hash, never the address. */
    public static function addressKey(?string $address): string
    {
        return $address === null || $address === '' ? 'none' : substr(hash('sha256', $address), 0, 12);
    }

    private function write(string $name, string $json): bool
    {
        $tmp = "{$this->dir}/tmp/{$name}.tmp";
        if (($this->writer)($tmp, $json) !== strlen($json) || ! @chmod($tmp, 0600) || ! @rename($tmp, "{$this->dir}/entries/{$name}.json")) {
            @unlink($tmp);

            return false;
        }

        return true;
    }

    /** @return array<string, mixed> */
    private function raw(string $name): array
    {
        $path = "{$this->dir}/entries/{$name}.json";
        $decoded = is_file($path) ? json_decode((string) @file_get_contents($path), true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    /** @return array{id: string, idempotency_key: string, reporter_address: ?string, submitted_at: string, body: array<string, string>, retry_at: ?float}|null */
    private function read(string $name): ?array
    {
        $d = $this->raw($name);
        if (! is_string($d['idempotency_key'] ?? null) || ! is_string($d['submitted_at'] ?? null) || ! is_array($d['body'] ?? null)) {
            return null;
        }

        return [
            'id' => $name,
            'idempotency_key' => $d['idempotency_key'],
            'reporter_address' => is_string($d['reporter_address'] ?? null) ? $d['reporter_address'] : null,
            'submitted_at' => $d['submitted_at'],
            'body' => $d['body'],
            'retry_at' => is_numeric($d['retry_at'] ?? null) ? (float) $d['retry_at'] : null,
        ];
    }

    /** @return list<string> the entry file names (without `.json`), oldest first */
    private function names(): array
    {
        $files = is_dir("{$this->dir}/entries") ? @scandir("{$this->dir}/entries") : false;
        $names = [];
        foreach ($files === false ? [] : $files as $file) {
            if (str_ends_with($file, '.json')) {
                $names[] = substr($file, 0, -5);
            }
        }
        sort($names, SORT_STRING);

        return $names;
    }

    private function ensureDirectories(): bool
    {
        foreach ([$this->dir, "{$this->dir}/entries", "{$this->dir}/tmp"] as $path) {
            if (! is_dir($path) && ! @mkdir($path, 0700, true) && ! is_dir($path)) {
                return false;
            }
        }

        return true;
    }
}
