import { readFileSync } from 'node:fs';
import { vi } from 'vitest';
import { COPY, type CopyKey, type Locale } from '../src/copy';
import { mount, type WidgetHandle, type WidgetOptions } from '../src/panel';

// vitest runs from the repository root (CI and `npx vitest run`).
const root = `${process.cwd()}/`;

export interface Fixture {
    status: number;
    retryAfter: boolean;
    relay?: boolean;
    body: unknown;
}

/** One of the committed fixtures: the hub's REAL answers (WidgetContractFixturesTest compares them with the route), plus the relay's own answers (`relay_*`, compared with the real relay by RelayContractFixturesTest). */
export function fixture(name: string): Fixture {
    return JSON.parse(readFileSync(`${root}packages/sensor/resources/widget/tests/fixtures/${name}.json`, 'utf8')) as Fixture;
}

export function configFixtureNames(): string[] {
    return ['config_200', 'config_widget_disabled_200', 'config_unsupported_426', 'config_invalid_key_401', 'config_rate_limited_429'];
}

export function fixtureNames(): string[] {
    return ['created_201', 'replay_200', 'validation_description_422', 'validation_email_422', 'rate_limited_429', 'widget_disabled_404', 'too_large_413', 'unsupported_426', 'invalid_key_401', ...relayFixtureNames()];
}

/** The answers the RELAY makes itself (RelayContractFixturesTest compares them with the real relay; each is marked `relay`). */
export function relayFixtureNames(): string[] {
    return ['relay_buffered_202', 'relay_capture_failed_503', 'relay_forbidden_origin_403', 'relay_payload_too_large_413', 'relay_unsupported_media_415', 'relay_upstream_error_502', 'relay_validation_description_422'];
}

export function responseOf(f: Fixture): Response {
    return new Response(JSON.stringify(f.body), { status: f.status, headers: { 'Content-Type': 'application/json', ...(f.retryAfter ? { 'Retry-After': '120' } : {}) } });
}

export const contentCopy = (): string => readFileSync(`${root}docs/planning/CONTENT_COPY.md`, 'utf8');

export interface Call {
    url: string;
    init: RequestInit;
    body: Record<string, unknown>;
    /** The multipart body of a report with a file (`report` and `file` parts), else null. */
    form: FormData | null;
}

/** Stubs `fetch`: every call is recorded, and answered by `answer` (a fixture, or a rejection for "the client application is unreachable"). */
export function stubFetch(answer: () => Promise<Response> | Response | Error): { calls: Call[]; results: () => Array<{ type: string; value: unknown }> } {
    const calls: Call[] = [];
    const mock = vi.fn(async (url: string, init: RequestInit) => {
            const form = init?.body instanceof FormData ? init.body : null;
            calls.push({ url: String(url), init: init ?? {}, body: form !== null ? (JSON.parse(String(form.get('report'))) as Record<string, unknown>) : init?.body ? (JSON.parse(String(init.body)) as Record<string, unknown>) : {}, form });
            const out = await answer();
            if (out instanceof Error) {
                throw out;
            }

            return out;
    });
    vi.stubGlobal('fetch', mock);

    return { calls, results: () => mock.mock.results as Array<{ type: string; value: unknown }> };
}

export const flush = async (): Promise<void> => {
    for (let i = 0; i < 4; i++) {
        await new Promise((resolve) => setTimeout(resolve, 0));
    }
};

export interface Mounted {
    handle: WidgetHandle;
    root: ShadowRoot;
    area: () => HTMLTextAreaElement;
    email: () => HTMLInputElement;
    send: () => HTMLButtonElement;
    type: (description: string, email?: string) => void;
    submit: () => Promise<void>;
}

export function mountWidget(options: Partial<WidgetOptions> = {}): Mounted {
    const handle = mount({ endpoint: '/agentdesk/report', clientSystemId: '0199d0a0-0000-7000-8000-00000000abcd', release: 'v2.14.3', ...options });
    const shadow = handle.element.shadowRoot as ShadowRoot;
    const m: Mounted = {
        handle,
        root: shadow,
        area: () => shadow.querySelector('textarea') as HTMLTextAreaElement,
        email: () => shadow.querySelector('input') as HTMLInputElement,
        send: () => shadow.querySelector('button.send') as HTMLButtonElement,
        type(description, email = '') {
            const area = m.area();
            area.value = description;
            area.dispatchEvent(new Event('input'));
            const input = m.email();
            input.value = email;
            input.dispatchEvent(new Event('input'));
        },
        async submit() {
            (shadow.querySelector('button.send') as HTMLButtonElement).click();
            await flush();
        },
    };

    return m;
}

/** Every string the reader can see or hear: text nodes (not the stylesheet) and the text attributes, trimmed and non-empty. */
export function visibleStrings(shadow: ShadowRoot): string[] {
    const out: string[] = [];
    const walk = (node: Node): void => {
        if (node.nodeType === Node.TEXT_NODE) {
            const value = (node.textContent ?? '').trim();
            if (value !== '') {
                out.push(value);
            }

            return;
        }
        if (node instanceof Element) {
            if (node.tagName === 'STYLE') {
                return;
            }
            for (const attribute of ['aria-label', 'placeholder', 'title', 'alt', 'aria-description', 'value']) {
                const value = node.getAttribute(attribute);
                if (value !== null && value.trim() !== '') {
                    out.push(`[${attribute}] ${value.trim()}`);
                }
            }
        }
        node.childNodes.forEach(walk);
    };
    shadow.childNodes.forEach(walk);

    return out;
}

export const t = (key: CopyKey, locale: Locale): string => (locale === 'ms' ? (COPY[key] as { ms?: string }).ms : undefined) ?? COPY[key].en;
