import { browserName } from './browser';
import type { Locale } from './copy';
import { asLocale } from './storage';

export interface ReportInput {
    description: string;
    contactEmail: string;
    /** Present only when the reporter chose a language (the hub reads an absent `locale` as "keep what you have"). */
    locale: Locale | null;
    clientSystemId: string | null;
    release: string | null;
    /** The one file of the report (G1, option A), held in memory only: an image, or a text, log or csv. */
    file?: File | null;
}

/** The extensions the control accepts (the relay's ReportFile::SCRUBBABLE), and the cap (the relay's ReportFile::MAX_BYTES): checked here only to spare a request, the relay and the hub decide. */
export const FILE_EXTENSIONS = ['jpg', 'png', 'gif', 'webp', 'txt', 'log', 'csv'] as const;
export const FILE_MAX_BYTES = 10_485_760;

/** The extension of a file name, lower case, or null; `jpeg` is read as `jpg` (DEC-P3-26, #704): the one place the alias lives in the panel. */
export function extensionOf(name: string): string | null {
    const dot = name.lastIndexOf('.');
    const extension = dot < 0 ? null : name.slice(dot + 1).toLowerCase();

    return extension === 'jpeg' ? 'jpg' : extension;
}

/** What the file input offers: the seven types and the `.jpeg` spelling of `jpg`. */
export const FILE_ACCEPT = [...FILE_EXTENSIONS, 'jpeg'] as const;

/** The relay's and the hub's refusals of the file (problem+json `code`), each with its approved sentence in the panel. */
export type FileRefusal = 'attachment_scrub_failed' | 'attachment_type_not_allowed' | 'attachment_too_large' | 'attachment_limit_exceeded' | 'attachment_empty';
const FILE_REFUSALS: readonly string[] = ['attachment_scrub_failed', 'attachment_type_not_allowed', 'attachment_too_large', 'attachment_limit_exceeded', 'attachment_empty'];

/** What the widget makes of the relay's answer. The relay passes the hub's status, `Retry-After` and body through (S9-008), plus its own 202 "buffered". */
export type Outcome =
    | { kind: 'submitted'; reference: string }
    | { kind: 'buffered' }
    | { kind: 'validation' }
    | { kind: 'file_refused'; code: FileRefusal }
    | { kind: 'rate_limited' }
    | { kind: 'server_error' }
    | { kind: 'degraded' };

/** A random v4 uuid, or null when the browser offers no usable crypto: the widget then sends the report without an Idempotency-Key (the hub's header is optional) instead of failing. */
export function uuid(): string | null {
    try {
        const c = globalThis.crypto;
        if (typeof c?.randomUUID === 'function') {
            return c.randomUUID();
        }
        const bytes = c.getRandomValues(new Uint8Array(16));
        bytes[6] = (bytes[6]! & 0x0f) | 0x40;
        bytes[8] = (bytes[8]! & 0x3f) | 0x80;
        const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');

        return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
    } catch {
        return null;
    }
}

/** A description is a description only with a visible character (spaces of any kind, zero-width characters and controls are none): AD-INT-01 AC3, as the hub's rule. */
export function hasVisibleCharacter(text: string): boolean {
    return /[^\s\p{Z}\p{Cc}\p{Cf}]/u.test(text);
}

/** The closed set of body keys the widget sends (no priority, status, mode, client or tenant: AD-INT-01-T12). */
export function body(input: ReportInput): Record<string, string> {
    const out: Record<string, string> = { description: input.description };
    const email = input.contactEmail.trim();
    if (email !== '') {
        out.contact_email = email;
    }
    // Pathname only: a query string can carry anything.
    out.route = window.location.pathname.slice(0, 255);
    const browser = browserName(window.navigator.userAgent);
    if (browser !== null) {
        out.browser = browser;
    }
    if (input.release !== null && input.release !== '') {
        out.release_version = input.release.slice(0, 120);
    }
    if (input.clientSystemId !== null && input.clientSystemId !== '') {
        out.client_system_id = input.clientSystemId;
    }
    if (input.locale !== null) {
        out.locale = input.locale;
    }

    return out;
}

/** How long the report may take before the widget gives up on it. NO document gives a figure (DEVIATION_LOG names it as chosen); a hung relay must not leave "Sending" on screen for ever. */
export const DEFAULT_TIMEOUT_MS = 10_000;

/**
 * A `fetch` AND the read of its JSON body, abandoned together after `timeoutMs`: the timer runs until the body is read, so a relay that sends its headers and then stalls
 * is given up on too (an abort rejects the body read, which the callers read as "the client application is unreachable"). A body that is not JSON is `null`, not a failure.
 */
async function timed(url: string, init: RequestInit, timeoutMs: number): Promise<{ response: Response; json: unknown }> {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), timeoutMs);
    try {
        const response = await fetch(url, { ...init, signal: controller.signal });
        let json: unknown = null;
        try {
            json = await response.json();
        } catch (error) {
            if (controller.signal.aborted) {
                throw error;
            }
        }

        return { response, json };
    } finally {
        clearTimeout(timer);
    }
}

/** The report with its file: the same JSON in the `report` part, the file in `file` (the relay's contract). */
function multipart(input: ReportInput, file: File): FormData {
    const form = new FormData();
    form.append('report', JSON.stringify(body(input)));
    form.append('file', file, file.name);

    return form;
}

export async function send(endpoint: string, input: ReportInput, idempotencyKey: string | null, timeoutMs: number = DEFAULT_TIMEOUT_MS): Promise<Outcome> {
    let response: Response;
    let json: unknown;
    try {
        ({ response, json } = await timed(
            endpoint,
            {
                method: 'POST',
                // With a file the browser sets the multipart Content-Type (and its boundary) itself.
                headers: { ...(input.file ? {} : { 'Content-Type': 'application/json' }), Accept: 'application/json', ...(idempotencyKey === null ? {} : { 'Idempotency-Key': idempotencyKey }) },
                body: input.file ? multipart(input, input.file) : JSON.stringify(body(input)),
                credentials: 'same-origin',
            },
            timeoutMs,
        ));
    } catch {
        return { kind: 'degraded' };
    }
    const data = (json as { data?: { reference?: unknown; buffered?: unknown } } | null)?.data;
    if ((response.status === 200 || response.status === 201) && typeof data?.reference === 'string' && data.reference !== '') {
        return { kind: 'submitted', reference: data.reference };
    }
    if (response.status === 202 && data?.buffered === true) {
        return { kind: 'buffered' };
    }
    if (response.status === 422) {
        const code = (json as { code?: unknown } | null)?.code;
        if (typeof code === 'string' && FILE_REFUSALS.includes(code)) {
            return { kind: 'file_refused', code: code as FileRefusal };
        }
        const errors = (json as { errors?: unknown } | null)?.errors;
        const fields = Array.isArray(errors) ? errors.map((e) => (e as { field?: unknown } | null)?.field) : [];

        return fields.includes('description') ? { kind: 'validation' } : { kind: 'server_error' };
    }
    if (response.status === 429) {
        return { kind: 'rate_limited' };
    }
    // The relay's own "the buffer refused it" (AD-INT-03-T04/T08): the report was NOT captured, and that is the one 5xx answered with the capture-failed sentence.
    if (response.status === 503 && (json as { error?: unknown } | null)?.error === 'capture_failed') {
        return { kind: 'degraded' };
    }
    if (response.status >= 500) {
        return { kind: 'server_error' };
    }

    return { kind: 'degraded' };
}

export interface WidgetConfig {
    locale: Locale;
    widgetEnabled: boolean;
}

/**
 * The client's starting point, relayed from the hub's `GET /ingest/v{n}/config` (S9-011): `{data: {locale, widget_enabled}}`. A GET with same-origin credentials, no body, no
 * key. Anything else (a network failure, a timeout, a refusal, a body of another shape) is null: the caller renders the form in its fallback language, because the hub enforces
 * `widget_enabled` on submit and a configuration outage must not remove a working report form.
 */
export async function fetchConfig(url: string, timeoutMs: number = DEFAULT_TIMEOUT_MS): Promise<WidgetConfig | null> {
    try {
        const { response, json } = await timed(url, { method: 'GET', headers: { Accept: 'application/json' }, credentials: 'same-origin' }, timeoutMs);
        if (response.status !== 200) {
            return null;
        }
        const data = (json as { data?: { locale?: unknown; widget_enabled?: unknown } } | null)?.data;
        const locale = asLocale(data?.locale);
        if (locale !== null && typeof data?.widget_enabled === 'boolean') {
            return { locale, widgetEnabled: data.widget_enabled };
        }
    } catch {
        // unreachable, timed out, or not JSON
    }

    return null;
}
