<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Widget;

use AgentDesk\Sensor\Buffer\ReportBuffer;
use AgentDesk\Sensor\Buffer\RingBuffer;
use AgentDesk\Sensor\Contracts\AttachmentRelayTransport;
use AgentDesk\Sensor\Contracts\Counter;
use AgentDesk\Sensor\Contracts\RelayTransport;
use AgentDesk\Sensor\Scrub\ImageStripper;
use AgentDesk\Sensor\Scrub\Scrubber;
use AgentDesk\Sensor\Transport\Result;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The widget's same-origin relay (ruled): `POST report` and `GET config` forward to the hub with the sensor key, `GET agentdesk-widget.js` serves the bundle.
 *
 * - The key lives in the transport and nowhere else: not in an answer, a header, a log line or the buffer. No log line or counter holds the description, the contact
 *   email, the address or the body, and no exception message is ever logged or returned.
 * - The body is read RAW and checked here (size, JSON, UTF-8, the hub's own rules): the buffer is a promise, so the hub is never trusted to be the only guard.
 * - The hub's 2xx and 4xx pass through (status, an integer `Retry-After`, the JSON body, no other header). A hub that is UNREACHABLE (no answer, 502, 503, 504) leaves the
 *   report in the buffer FIRST and only then answers `202 {data: {buffered: true}}`; if the buffer refuses, the answer is `503 {error: capture_failed}`, never a 202.
 *   Any other hub answer (500, a redirect) is a fixed `502 {error: upstream_error}`: the hub's body may hold internals and a deterministic fault must not be promised.
 * - A report WITH A FILE (`multipart/form-data`: the JSON in `report`, one `file`) is scrubbed HERE, on the client's server, before it leaves it (BUSINESS_FLOWS A2): the file is read from PHP's
 *   temporary upload, scrubbed in memory ({@see Scrubber::scrubFile()}) and sent; it is never written to the buffer or to disk, and a hub that cannot be reached is `503 capture_failed` (the widget keeps the form),
 *   never a buffered report without its file. Only {@see ReportFile::SCRUBBABLE} types are accepted; any other whitelisted type, a file that is not text and any scrub failure is `attachment_scrub_failed`
 *   and nothing is sent. The caps are the relay's own: one file, 10 MB, a multipart body bound.
 * - The reporter's address is Laravel's own `$request->ip()` (the host's trusted-proxy setting decides what a forwarding header is worth); the package reads no
 *   forwarding header and takes nothing of the sort from the body.
 * - Every answer is `Cache-Control: no-store`, `nosniff`, and carries no cookie and no CORS header.
 */
final class RelayController
{
    public const MAX_BODY_BYTES = 65_536;

    private const LOG_EVERY_S = 60;

    public const CAPTURE_FAILED = 'capture_failed_reports';

    /** The free-text fields scrubbed before a report is buffered. */
    private const SCRUBBED_FIELDS = ['description', 'route', 'browser', 'release_version'];

    private static ?int $loggedAt = null;

    public function __construct(
        private readonly RelayTransport $transport,
        private readonly ReportBuffer $reports,
        private readonly Counter $counter,
        private readonly ConfigCache $cache,
        private readonly AttachmentRelayTransport $files,
    ) {}

    public function report(Request $request): JsonResponse
    {
        try {
            if (($refused = $this->refuse($request)) !== null) {
                return $refused;
            }
            if (str_starts_with(strtolower((string) $request->headers->get('Content-Type')), 'multipart/form-data')) {
                return $this->reportWithFile($request);
            }
            if (! str_starts_with(strtolower((string) $request->headers->get('Content-Type')), 'application/json')) {
                return $this->error(415, 'unsupported_media_type');
            }
            $length = $request->headers->get('Content-Length');
            if (is_numeric($length) && (int) $length > self::MAX_BODY_BYTES) {
                return $this->error(413, 'payload_too_large');
            }
            $raw = $request->getContent();
            if (strlen($raw) > self::MAX_BODY_BYTES) {
                return $this->error(413, 'payload_too_large');
            }
            try {
                $input = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                return $this->problem([['field' => 'body', 'rule' => 'not_json']]);
            }
            if (! is_array($input) || array_is_list($input) && $input !== []) {
                return $this->problem([['field' => 'body', 'rule' => 'not_json']]);
            }
            $key = $request->headers->get('Idempotency-Key');
            if ($key !== null && ! Str::isUuid($key)) {
                return $this->problem([['field' => 'idempotency_key', 'rule' => 'uuid']]);
            }
            $checked = ReportValidator::check($input);
            if ($checked['errors'] !== []) {
                return $this->problem($checked['errors']);
            }
            $address = $request->ip();
            $address = is_string($address) && filter_var($address, FILTER_VALIDATE_IP) !== false ? $address : null;
            $key = $key === null ? Str::uuid()->toString() : strtolower($key);
            $body = $checked['body'] + ($address === null ? [] : ['reporter_address' => $address]);

            $result = $this->transport->submitReport($body, $key);
            if ($result->status === 0 || in_array($result->status, [502, 503, 504], true)) {
                return $this->buffer($checked['body'], $address, $key);
            }

            return $this->passThrough($result);
        } catch (Throwable) {
            return $this->error(500, 'relay_failed');
        }
    }

    /** A multipart report: validated, the file scrubbed, then forwarded. Every refusal is a problem+json of the hub's shape and nothing is sent. */
    private function reportWithFile(Request $request): JsonResponse
    {
        $length = $request->headers->get('Content-Length');
        if (! is_string($length) || preg_match('/\A\d{1,10}\z/', $length) !== 1 || (int) $length > ReportFile::MAX_BODY_BYTES) {
            return $this->error(413, 'payload_too_large');
        }
        $key = $request->headers->get('Idempotency-Key');
        if ($key !== null && ! Str::isUuid($key)) {
            return $this->problem([['field' => 'idempotency_key', 'rule' => 'uuid']]);
        }
        $part = $request->input('report');
        $input = is_string($part) && strlen($part) <= self::MAX_BODY_BYTES ? json_decode($part, true, 4) : null;
        if (! is_array($input) || array_is_list($input)) {
            return $this->problem([['field' => 'body', 'rule' => 'not_json']]);
        }
        $checked = ReportValidator::check($input);
        if ($checked['errors'] !== []) {
            return $this->problem($checked['errors']);
        }
        $file = $request->file('file');
        if (! $file instanceof UploadedFile) {
            return $this->problem([['field' => 'file', 'rule' => 'required']]);
        }
        if (! $file->isValid()) {
            return in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? $this->attachmentProblem('attachment_too_large') : $this->problem([['field' => 'file', 'rule' => 'invalid']]);
        }
        $name = ReportFile::cleanName($file->getClientOriginalName());
        $path = $file->getRealPath();
        $size = $path === false ? false : filesize($path);
        if ($name === null || $path === false || $size === false) {
            return $this->problem([['field' => 'file', 'rule' => 'name']]);
        }
        if ($size === 0) {
            return $this->attachmentProblem('attachment_empty');
        }
        if ($size > ReportFile::MAX_BYTES) {
            return $this->attachmentProblem('attachment_too_large');
        }
        $extension = ReportFile::extension($name);
        if (! in_array($extension, ReportFile::WHITELIST, true)) {
            return $this->attachmentProblem('attachment_type_not_allowed');
        }
        if (! in_array($extension, ReportFile::SCRUBBABLE, true)) {
            return $this->attachmentProblem('attachment_scrub_failed');
        }
        try {
            // The name is the reporter's text too (`ali@acme.com-export.log`): its stem is scrubbed with the file's patterns and the extension is kept.
            $dot = (int) strrpos($name, '.');
            $name = app(Scrubber::class)->scrubFile(substr($name, 0, $dot)).substr($name, $dot);
            $bytes = file_get_contents($path);
            if ($bytes === false) {
                throw new \RuntimeException('unreadable');
            }
            // Text is cleaned of personal-data patterns; an image has its metadata stripped (G1, option A). A file that does neither is not sent.
            $scrubbed = in_array($extension, ReportFile::IMAGE, true) ? ImageStripper::strip($bytes, $extension) : app(Scrubber::class)->scrubFile($bytes);
        } catch (Throwable) {
            return $this->attachmentProblem('attachment_scrub_failed');
        }
        $address = $request->ip();
        $address = is_string($address) && filter_var($address, FILTER_VALIDATE_IP) !== false ? $address : null;
        $key = $key === null ? Str::uuid()->toString() : strtolower($key);
        $result = $this->files->submitReportWithFile($checked['body'] + ($address === null ? [] : ['reporter_address' => $address]), $key, $name, $scrubbed);
        if ($result->status === 0 || in_array($result->status, [502, 503, 504], true)) {
            return $this->captureFailed();
        }

        return $this->passThrough($result);
    }

    /** The answer for a relay refusal of the file, in the hub's problem shape (the widget maps `code` to its sentence). */
    private function attachmentProblem(string $code): JsonResponse
    {
        $details = [
            'attachment_scrub_failed' => 'The attached file could not be scrubbed on this server.',
            'attachment_type_not_allowed' => 'An attached file has a type this hub does not accept.',
            'attachment_too_large' => 'An attached file is larger than the limit.',
            'attachment_empty' => 'An attached file is empty.',
        ];

        return $this->json(['type' => 'urn:agentdesk:ingest:'.$code, 'title' => 'Unprocessable Content', 'status' => 422, 'detail' => $details[$code], 'code' => $code], 422, [], 'application/problem+json');
    }

    /** No file is ever buffered: the report with a file that could not be delivered is a 503 and the widget keeps the form (B-15). */
    private function captureFailed(): JsonResponse
    {
        try {
            $this->counter->increment(self::CAPTURE_FAILED);
        } catch (Throwable) {
            // The counter must not become the outage.
        }
        if (self::$loggedAt === null || time() - self::$loggedAt >= self::LOG_EVERY_S) {
            self::$loggedAt = time();
            Log::warning('agentdesk.relay.capture_failed', ['reason' => 'file_not_buffered', 'buffered' => $this->reports->count()]);
        }

        return $this->error(503, 'capture_failed');
    }

    public function config(Request $request): JsonResponse
    {
        try {
            if (($refused = $this->refuse($request)) !== null) {
                return $refused;
            }
            $cached = $this->cache->get();
            if ($cached !== null) {
                return $this->json(['data' => $cached], 200);
            }
            $result = $this->transport->config();
            if ($result->status === 200) {
                $data = ConfigCache::shape($result->body['data'] ?? null);
                if ($data === null) {
                    return $this->error(502, 'upstream_error');
                }
                $this->cache->put($data);

                return $this->json(['data' => $data], 200);
            }

            return $this->passThrough($result);
        } catch (Throwable) {
            return $this->error(500, 'relay_failed');
        }
    }

    public function asset(Request $request): Response|JsonResponse
    {
        if (! $this->active()) {
            return $this->notFound();
        }
        $path = __DIR__.'/../../resources/dist/agentdesk-widget.js';
        $content = is_file($path) ? @file_get_contents($path) : false;
        if ($content === false) {
            return $this->notFound();
        }
        $sha = hash('sha256', $content);
        $headers = [
            'Content-Type' => 'text/javascript; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'public, max-age=300, must-revalidate',
            'ETag' => "\"sha256-{$sha}\"",
            'Content-Digest' => 'sha-256=:'.base64_encode(hash('sha256', $content, true)).':',
        ];
        $match = (string) $request->headers->get('If-None-Match');
        if ($match !== '' && in_array("\"sha256-{$sha}\"", array_map('trim', explode(',', str_replace('W/', '', $match))), true)) {
            return new Response('', 304, $headers);
        }

        return new Response($content, 200, $headers);
    }

    /** The 404 (not keyed or switched off) or the 403 (a page of another site); null when the request may go on. */
    private function refuse(Request $request): ?JsonResponse
    {
        if (! $this->active()) {
            return $this->notFound();
        }

        return OriginGuard::allows($request) ? null : $this->error(403, 'forbidden_origin');
    }

    private function active(): bool
    {
        return (bool) config('agentdesk-sensor.enabled', true) && (bool) config('agentdesk-sensor.endpoint') && (bool) config('agentdesk-sensor.api_key');
    }

    /** @param  array<string, string>  $body */
    private function buffer(array $body, ?string $address, string $key): JsonResponse
    {
        // The buffer is the client's disk for up to 48 hours: the reporter's free text is scrubbed with the client's rules BEFORE it is written, and the contact email (which the hub needs
        // intact to reply, and would refuse as "[REDACTED]") is encrypted with the application's own key. Any failure is a refusal, never a raw entry.
        try {
            $scrubber = app(Scrubber::class);
            foreach (self::SCRUBBED_FIELDS as $field) {
                if (isset($body[$field])) {
                    $body[$field] = $scrubber->scrubFile($body[$field]);
                }
            }
            if (isset($body['contact_email'])) {
                $body[ReportBuffer::ENCRYPTED_EMAIL] = app(StringEncrypter::class)->encryptString($body['contact_email']);
                unset($body['contact_email']);
            }
        } catch (Throwable) {
            $body = null;
        }
        $reason = $body === null ? 'scrub_failed' : $this->reports->add([
            'idempotency_key' => $key,
            'reporter_address' => $address,
            'submitted_at' => RingBuffer::rfc(microtime(true)),
            'body' => $body,
        ]);
        if ($reason === null) {
            return $this->json(['data' => ['buffered' => true]], 202);
        }
        try {
            $this->counter->increment(self::CAPTURE_FAILED);
        } catch (Throwable) {
            // The counter must not become the outage.
        }
        if (self::$loggedAt === null || time() - self::$loggedAt >= self::LOG_EVERY_S) {
            self::$loggedAt = time();
            Log::warning('agentdesk.relay.capture_failed', ['reason' => $reason, 'buffered' => $this->reports->count()]);
        }

        return $this->error(503, 'capture_failed');
    }

    private function passThrough(Result $result): JsonResponse
    {
        $status = $result->status;
        if (($status < 200 || $status >= 300) && ($status < 400 || $status >= 500)) {
            return $this->error(502, 'upstream_error');
        }
        $headers = $result->retryAfter === null ? [] : ['Retry-After' => (string) $result->retryAfter];
        $body = self::whitelisted($status, $result->body);

        return $this->json($body, $status, $headers, $status >= 400 ? 'application/problem+json' : 'application/json');
    }

    /**
     * What of the hub's answer reaches a browser (AC2 before AC3: no hub internals). A 2xx keeps `data.reference` (a string) and nothing else; a 4xx keeps the problem's `type`, `title`,
     * `status`, `detail` and `code` (scalars) and `errors` as a list of `{field, rule}` strings. A key the hub adds later, a nested extra, or a `data` that is not an object never passes.
     *
     * @param  array<string, mixed>|null  $body
     * @return array<string, mixed>
     */
    public static function whitelisted(int $status, ?array $body): array
    {
        if ($body === null) {
            return [];
        }
        if ($status < 300) {
            $data = $body['data'] ?? null;

            return is_array($data) && is_string($data['reference'] ?? null) ? ['data' => ['reference' => $data['reference']]] : [];
        }
        $out = [];
        // In the hub's own order, so a passed answer is byte for byte the hub's.
        foreach (['type', 'title', 'status', 'detail', 'code'] as $key) {
            if ($key === 'status' ? is_int($body[$key] ?? null) : is_string($body[$key] ?? null)) {
                $out[$key] = $body[$key];
            }
        }
        if (is_array($body['errors'] ?? null)) {
            $errors = [];
            foreach ($body['errors'] as $error) {
                if (is_array($error) && is_string($error['field'] ?? null) && is_string($error['rule'] ?? null)) {
                    $errors[] = ['field' => $error['field'], 'rule' => $error['rule']];
                }
            }
            if ($errors !== []) {
                $out['errors'] = $errors;
            }
        }

        return $out;
    }

    /** @param  list<array{field: string, rule: string}>  $errors */
    private function problem(array $errors): JsonResponse
    {
        return $this->json([
            'type' => 'urn:agentdesk:ingest:malformed_payload', 'title' => 'Unprocessable Content', 'status' => 422,
            'detail' => 'The request body is not a valid ingest request.', 'code' => 'malformed_payload', 'errors' => $errors,
        ], 422, [], 'application/problem+json');
    }

    private function notFound(): JsonResponse
    {
        return $this->error(404, 'not_found');
    }

    private function error(int $status, string $code): JsonResponse
    {
        return $this->json(['error' => $code], $status);
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    private function json(array $body, int $status, array $headers = [], string $type = 'application/json'): JsonResponse
    {
        return new JsonResponse($body === [] ? new \stdClass : $body, $status, $headers + ['Content-Type' => $type, 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
