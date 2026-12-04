<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Scrub;

use AgentDesk\Sensor\Contracts\RelayTransport;
use Throwable;

/**
 * The client's own PII rules as the sensor holds them: one small file, written only by {@see self::refreshIfStale()} (called from the flush, the sensor's one existing step that talks to the hub) and read
 * by the capture path with no network call at all. A missing, unreadable or malformed file is "no rules": the built-in scrub only. A stale file is used: over-redaction is recoverable, a blocked request is not.
 */
final class PiiRulesStore
{
    /** The file is asked for again after this long. */
    public const REFRESH_SECONDS = 300;

    public function __construct(private readonly string $path, private readonly \Closure $clock) {}

    /** @return list<PiiRule> */
    public function rules(): array
    {
        try {
            $stored = is_file($this->path) ? json_decode((string) @file_get_contents($this->path), true) : null;

            return is_array($stored) ? PiiRule::listFrom($stored['rules'] ?? null) : [];
        } catch (Throwable) {
            return [];
        }
    }

    public function refreshIfStale(RelayTransport $transport): void
    {
        try {
            $stored = is_file($this->path) ? json_decode((string) @file_get_contents($this->path), true) : null;
            $at = is_array($stored) && is_numeric($stored['at'] ?? null) ? (float) $stored['at'] : null;
            $now = ($this->clock)();
            if ($at !== null && $at <= $now && $now - $at < self::REFRESH_SECONDS) {
                return;
            }
            $result = $transport->config();
            if ($result->status !== 200 || ! is_array($result->body['data'] ?? null)) {
                return;
            }
            // Fail closed: only an explicit `true` turns breadcrumbs on, and a 200 without the key turns them off. Unlike the rules below, which an older hub's silence leaves as held.
            $this->setBreadcrumbs(($result->body['data']['breadcrumbs_enabled'] ?? null) === true);
            if (! array_key_exists('pii_rules', $result->body['data'])) {
                return; // an answer without the field keeps what is held (an older hub): never turns rules off
            }
            $this->put(PiiRule::listFrom($result->body['data']['pii_rules']), $now);
        } catch (Throwable) {
            // A refresh that fails is tried again at the next flush.
        }
    }

    /** The operator's breadcrumb setting as the sensor holds it: one flag file beside the rules, one `is_file` on the capture path. Absent means off. */
    public function breadcrumbsEnabled(): bool
    {
        return is_file($this->breadcrumbFlag());
    }

    private function setBreadcrumbs(bool $on): void
    {
        $flag = $this->breadcrumbFlag();
        if (! $on) {
            @unlink($flag);

            return;
        }
        $dir = dirname($flag);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return;
        }
        @file_put_contents($flag, '1');
    }

    private function breadcrumbFlag(): string
    {
        return dirname($this->path).'/breadcrumbs.on';
    }

    /** @param  list<PiiRule>  $rules */
    private function put(array $rules, float $at): void
    {
        $dir = dirname($this->path);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return;
        }
        $json = json_encode(['at' => $at, 'rules' => array_map(fn (PiiRule $r): array => ['kind' => $r->kind, 'pattern' => $r->pattern], $rules)], JSON_THROW_ON_ERROR);
        $tmp = $this->path.'.'.bin2hex(random_bytes(4)).'.tmp';
        if (@file_put_contents($tmp, $json) !== strlen($json) || ! @rename($tmp, $this->path)) {
            @unlink($tmp);
        }
    }
}
