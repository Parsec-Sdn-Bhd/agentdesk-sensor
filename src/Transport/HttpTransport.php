<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Transport;

use AgentDesk\Sensor\Contracts\AttachmentRelayTransport;
use AgentDesk\Sensor\Contracts\FactsTransport;
use AgentDesk\Sensor\Contracts\HandshakeTransport;
use AgentDesk\Sensor\Contracts\MetricsTransport;
use AgentDesk\Sensor\Contracts\RelayTransport;
use AgentDesk\Sensor\Contracts\ReportTransport;
use AgentDesk\Sensor\Contracts\Transport;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * `POST {endpoint}/ingest/v{n}/events` (and the closing `buffer-report`) on the tenant host with the installation's bearer key. The timeouts are short
 * because this runs after the host's response and from its scheduler, never inside a request that is still being
 * answered: 2 seconds to connect (a hub that does not accept a connection is down for our purposes) and 5 seconds in
 * all (a batch of 100 events is small; a slower answer is retried).
 */
final class HttpTransport implements AttachmentRelayTransport, FactsTransport, HandshakeTransport, MetricsTransport, RelayTransport, ReportTransport, Transport
{
    public const CONNECT_TIMEOUT_SECONDS = 2;

    public const TIMEOUT_SECONDS = 5;

    /** A report with a file of up to 10 MB: a slower hub answer than a batch's is still an answer (the reporter is waiting, and the form is kept on a timeout). */
    public const UPLOAD_TIMEOUT_SECONDS = 30;

    public function __construct(
        private readonly string $endpoint,
        private readonly string $apiKey,
        private readonly int $contractMajor,
        private readonly ?ContractMajors $majors = null,
    ) {}

    public function send(array $batch): Result
    {
        return $this->post('events', $batch);
    }

    /** Major 4 only, never a fallback: a hub that refuses it (426) takes no metrics, and the sensor learns that for ten minutes. */
    public function sendMetrics(array $batch): Result
    {
        if ($this->majors !== null && ! $this->majors->metricsAllowed()) {
            return new Result(426);
        }
        $result = $this->requestOn(4, 'POST', 'events', $batch, []);
        if ($result->status === 426) {
            $this->majors?->accepted(ContractMajors::FLOOR);
        } elseif ($result->status !== 0) {
            $this->majors?->accepted(4);
        }

        return $result;
    }

    /** `POST /ingest/v4/facts`: the same key, headers, timeouts and 426 memory as metrics; major 4 only, never a fallback (an older hub answers 404 or 426 and the sensor stops for a day). */
    public function sendFacts(array $document): Result
    {
        if ($this->majors !== null && ! $this->majors->metricsAllowed()) {
            return new Result(426);
        }
        $result = $this->requestOn(4, 'POST', 'facts', $document, []);
        if ($result->status === 426) {
            $this->majors?->accepted(ContractMajors::FLOOR);
        } elseif ($result->status !== 0 && $result->status !== 404) {
            $this->majors?->accepted(4);
        }

        return $result;
    }

    /**
     * `POST /ingest/v{n}/handshake`: the same key, headers, timeouts and 426 step-down as events. The body's `contract_version` is the path's major (the hub refuses a body that disagrees with its path),
     * so each major tried is sent with its own.
     */
    public function handshake(string $sensorVersion): Result
    {
        $result = null;
        foreach ($this->majors?->order() ?? [$this->contractMajor] as $major) {
            $result = $this->requestOn($major, 'POST', 'handshake', ['sensor_version' => $sensorVersion, 'contract_version' => $major], []);
            if ($result->status === 426) {
                continue;
            }
            if ($result->status !== 0) {
                $this->majors?->accepted($major);
            }

            return $result;
        }

        return $result ?? new Result(0);
    }

    public function report(array $report): Result
    {
        return $this->post('buffer-report', $report);
    }

    /** The widget relay's report (`POST /ingest/v{n}/tickets`); the Idempotency-Key makes a retry or a drain return the first reference. */
    public function submitReport(array $report, string $idempotencyKey): Result
    {
        return $this->post('tickets', $report, ['Idempotency-Key' => $idempotencyKey]);
    }

    /** The report with one file as `multipart/form-data`: the JSON in `report`, the bytes in `files`. The Idempotency-Key makes a retry return the first reference and store no second file. */
    public function submitReportWithFile(array $report, string $idempotencyKey, string $filename, string $bytes): Result
    {
        $result = null;
        foreach ($this->majors?->order() ?? [$this->contractMajor] as $major) {
            try {
                $response = Http::withToken($this->apiKey)->withHeaders(['Idempotency-Key' => $idempotencyKey])->acceptJson()
                    ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)->timeout(self::UPLOAD_TIMEOUT_SECONDS)->withoutRedirecting()
                    ->attach('files', $bytes, $filename)
                    ->post(rtrim($this->endpoint, '/').'/ingest/v'.$major.'/tickets', ['report' => json_encode($report, JSON_THROW_ON_ERROR)]);
                $retryAfter = $response->header('Retry-After');
                $body = $response->json();
                $result = new Result($response->status(), is_numeric($retryAfter) ? max(0, (int) $retryAfter) : null, is_array($body) ? $body : null);
            } catch (Throwable) {
                return new Result(0);
            }
            if ($result->status !== 426) {
                $this->majors?->accepted($major);

                return $result;
            }
        }

        return $result ?? new Result(0);
    }

    public function config(): Result
    {
        return $this->request('GET', 'config', null, []);
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    private function post(string $route, array $body, array $headers = []): Result
    {
        return $this->request('POST', $route, $body, $headers);
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @param  array<string, string>  $headers
     */
    private function request(string $method, string $route, ?array $body, array $headers): Result
    {
        $result = null;
        foreach ($this->majors?->order() ?? [$this->contractMajor] as $major) {
            $result = $this->requestOn($major, $method, $route, $body, $headers);
            if ($result->status === 426) {
                continue; // this hub does not take that major: the next one down, with the same body
            }
            if ($result->status !== 0) {
                $this->majors?->accepted($major);
            }

            return $result;
        }

        return $result ?? new Result(0);
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @param  array<string, string>  $headers
     */
    private function requestOn(int $major, string $method, string $route, ?array $body, array $headers): Result
    {
        try {
            $pending = Http::withToken($this->apiKey)->withHeaders($headers)->acceptJson()->asJson()
                ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)->timeout(self::TIMEOUT_SECONDS)
                ->withoutRedirecting(); // the key is sent to the configured host and nowhere else
            $url = rtrim($this->endpoint, '/').'/ingest/v'.$major.'/'.$route;
            $response = $method === 'GET' ? $pending->get($url) : $pending->post($url, $body ?? []);
            $retryAfter = $response->header('Retry-After');
            $body = $response->json();

            return new Result(
                $response->status(),
                is_numeric($retryAfter) ? max(0, (int) $retryAfter) : null,
                is_array($body) ? $body : null,
            );
        } catch (Throwable) {
            return new Result(0);
        }
    }
}
