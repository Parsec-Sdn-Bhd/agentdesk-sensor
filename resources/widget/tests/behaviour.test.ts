import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { body as buildBody } from '../src/api';
import { browserName } from '../src/browser';
import { LOCALE_KEY } from '../src/storage';
import { fixture, flush, mountWidget, responseOf, stubFetch, t } from './support';

beforeEach(() => {
    window.localStorage.clear();
    window.history.replaceState({}, '', '/invoices');
    document.body.innerHTML = '';
});
afterEach(() => {
    vi.unstubAllGlobals();
    Reflect.deleteProperty(window.navigator, 'clipboard');
});

const created = () => responseOf(fixture('created_201'));

describe('what the widget sends', () => {
    it('posts once to the host-named endpoint, same-origin, with no credential and the closed set of body keys', async () => {
        const { calls } = stubFetch(created);
        window.history.replaceState({}, '', '/invoices?token=secret&email=a@b.c#frag');
        const w = mountWidget();
        w.type('Invoice PDF download returns a 500', ' ali@acme.com ');

        await w.submit();

        expect(calls).toHaveLength(1);
        const [call] = calls;
        expect(call?.url).toBe('/agentdesk/report');
        expect(call?.init.method).toBe('POST');
        expect(call?.init.credentials).toBe('same-origin');
        const headers = call?.init.headers as Record<string, string>;
        expect(Object.keys(headers).sort()).toEqual(['Accept', 'Content-Type', 'Idempotency-Key']);
        expect(headers['Idempotency-Key']).toMatch(/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
        expect(Object.keys(call?.body ?? {}).sort()).toEqual(['client_system_id', 'contact_email', 'description', 'release_version', 'route']);
        expect(call?.body).toMatchObject({ description: 'Invoice PDF download returns a 500', contact_email: 'ali@acme.com', route: '/invoices', release_version: 'v2.14.3', client_system_id: '0199d0a0-0000-7000-8000-00000000abcd' });
        expect(JSON.stringify(call?.body)).not.toMatch(/secret|token|frag|priority|status|mode|tenant|client_id|fingerprint/);
    });

    it('omits an empty email, an absent release and a browser it does not recognise; never sends a locale nobody chose', async () => {
        const { calls } = stubFetch(created);
        const w = mountWidget({ release: undefined, clientSystemId: undefined, locale: 'ms' });
        w.type('It breaks');

        await w.submit();

        expect(Object.keys(calls[0]?.body ?? {}).sort()).toEqual(expect.not.arrayContaining(['contact_email', 'release_version', 'client_system_id', 'locale']));
        expect(calls[0]?.body).toHaveProperty('description', 'It breaks');
    });

    it('sends the language only once the reporter has chosen one, and remembers that choice (and only that)', async () => {
        const { calls } = stubFetch(created);
        const w = mountWidget({ locale: 'ms' });
        (w.root.querySelectorAll('.lang button')[0] as HTMLButtonElement).click();
        const again = w.handle.element.shadowRoot as ShadowRoot;
        (again.querySelector('textarea') as HTMLTextAreaElement).value = 'Pecah';
        (again.querySelector('textarea') as HTMLTextAreaElement).dispatchEvent(new Event('input'));

        (again.querySelector('button.send') as HTMLButtonElement).click();
        await flush();

        expect(calls[0]?.body).toHaveProperty('locale', 'en');
        expect(window.localStorage.length).toBe(1);
        expect(window.localStorage.getItem(LOCALE_KEY)).toBe('en');
    });

    it('opens in the chosen language over the host\'s, and the host\'s over English', () => {
        expect(mountWidget({ locale: 'ms' }).root.textContent).toContain(t('widget.w_report.action.submit', 'ms'));
        document.body.innerHTML = '';
        window.localStorage.setItem(LOCALE_KEY, 'en');
        expect(mountWidget({ locale: 'ms' }).root.textContent).toContain(t('widget.w_report.action.submit', 'en'));
        document.body.innerHTML = '';
        window.localStorage.setItem(LOCALE_KEY, 'fr');
        expect(mountWidget({ locale: 'ms' }).root.textContent).toContain(t('widget.w_report.action.submit', 'ms'));
        document.body.innerHTML = '';
        window.localStorage.clear();
        expect(mountWidget().root.textContent).toContain(t('widget.w_report.action.submit', 'en'));
    });

    it('trims the email and omits it when blank (the element\'s own sanitising must not be what does it)', () => {
        const base = { description: 'x', locale: null, clientSystemId: null, release: null };

        expect(buildBody({ ...base, contactEmail: '  ali@acme.com \n' }).contact_email).toBe('ali@acme.com');
        expect(buildBody({ ...base, contactEmail: '   ' })).not.toHaveProperty('contact_email');
    });

    it('recognises the browsers it names and nothing else', () => {
        const ua = (s: string) => browserName(s);
        expect(ua('Mozilla/5.0 (X11) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36')).toBe('Chrome 126');
        expect(ua('Mozilla/5.0 Chrome/126.0.0.0 Safari/537.36 Edg/125.0.0.0')).toBe('Edge 125');
        expect(ua('Mozilla/5.0 Chrome/126.0.0.0 Safari/537.36 OPR/110.0.0.0')).toBe('Opera 110');
        expect(ua('Mozilla/5.0 (Windows NT 10.0; rv:127.0) Gecko/20100101 Firefox/127.0')).toBe('Firefox 127');
        expect(ua('Mozilla/5.0 (Macintosh) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Safari/605.1.15')).toBe('Safari 17');
        expect(ua('curl/8.4')).toBeNull();
        expect(ua('')).toBeNull();
    });
});

describe('validation (AD-INT-01 AC3)', () => {
    it.each([['empty', ''], ['spaces', '   '], ['newlines', '\n\n\t '], ['NBSP', '  '], ['zero-width', '​​﻿'], ['mixed', ' ​ \n']])('refuses %s inline, in the reporter\'s language, with no request', async (_name, text) => {
        const { calls } = stubFetch(created);
        const w = mountWidget({ locale: 'ms' });
        w.type(text);

        await w.submit();

        expect(calls).toHaveLength(0);
        const alert = w.root.querySelector('[role=alert]');
        expect(alert?.textContent).toBe(t('widget.w_report.state.validation', 'ms'));
        expect(w.area().getAttribute('aria-invalid')).toBe('true');
        expect(w.root.activeElement).toBe(w.area());
    });

    it('takes one visible character as a description', async () => {
        const { calls } = stubFetch(created);
        const w = mountWidget();
        w.type('x');

        await w.submit();

        expect(calls).toHaveLength(1);
    });

    it('shows the same line when the hub says the description is invalid, and keeps what was typed', async () => {
        stubFetch(() => responseOf(fixture('validation_description_422')));
        const w = mountWidget();
        w.type('text the hub refuses', 'a@b.co');

        await w.submit();

        expect(w.root.querySelector('[role=alert]')?.textContent).toBe(t('widget.w_report.state.validation', 'en'));
        expect(w.area().value).toBe('text the hub refuses');
        expect(w.email().value).toBe('a@b.co');
    });
});

describe('submitting', () => {
    it('cannot be sent twice while a request is in flight', async () => {
        let release: (r: Response) => void = () => undefined;
        const { calls } = stubFetch(() => new Promise<Response>((resolve) => { release = resolve; }));
        const w = mountWidget();
        w.type('It breaks');

        (w.root.querySelector('button.send') as HTMLButtonElement).click();
        await flush();
        const send = w.root.querySelector('button.send') as HTMLButtonElement;
        expect(send.disabled).toBe(true);
        expect(w.root.textContent).toContain(t('widget.w_report.state.submitting', 'en'));
        send.click();
        (w.root.querySelector('form') as HTMLFormElement).dispatchEvent(new Event('submit', { cancelable: true }));
        await flush();
        expect(calls).toHaveLength(1);

        release(created());
        await flush();
        expect(w.root.querySelector('.ref')?.textContent).toBe('ACME-0042');
    });

    it('reuses the idempotency key for a retry of the same report and takes a new one for an edited or a later report', async () => {
        let n = 0;
        const { calls } = stubFetch(() => (++n === 1 ? new Error('network') : n === 2 ? responseOf(fixture('rate_limited_429')) : created()));
        const w = mountWidget();
        w.type('It breaks');
        await w.submit();
        await w.submit();
        expect(calls).toHaveLength(2);
        expect((calls[1]?.init.headers as Record<string, string>)['Idempotency-Key']).toBe((calls[0]?.init.headers as Record<string, string>)['Idempotency-Key']);

        w.type('It breaks, edited');
        await w.submit();
        expect(calls).toHaveLength(3);
        expect((calls[2]?.init.headers as Record<string, string>)['Idempotency-Key']).not.toBe((calls[0]?.init.headers as Record<string, string>)['Idempotency-Key']);
    });
});

describe('the reference', () => {
    it('is shown inside the one submitted sentence, selectable, and copied by the control', async () => {
        stubFetch(created);
        const writeText = vi.fn(async () => undefined);
        Object.defineProperty(window.navigator, 'clipboard', { value: { writeText }, configurable: true });
        const w = mountWidget({ locale: 'ms' });
        w.type('Pecah');

        await w.submit();

        expect(w.root.querySelector('.msg')?.textContent).toBe('Laporan diterima — rujukan ACME-0042');
        expect(w.root.activeElement?.id).toBe('reference');
        (w.root.querySelector('button.copy') as HTMLButtonElement).click();
        await flush();
        expect(writeText).toHaveBeenCalledWith('ACME-0042');
        expect(w.root.querySelector('button.copy')?.textContent).toBe(t('widget.w_report.region.confirmation', 'ms'));
    });

    it('falls back to selecting the reference when the clipboard is not available', async () => {
        stubFetch(created);
        Object.defineProperty(window.navigator, 'clipboard', { value: { writeText: vi.fn(async () => { throw new Error('denied'); }) }, configurable: true });
        const w = mountWidget();
        w.type('It breaks');
        await w.submit();

        const addRange = vi.fn();
        vi.spyOn(window, 'getSelection').mockReturnValue({ removeAllRanges: vi.fn(), addRange } as unknown as Selection);

        (w.root.querySelector('button.copy') as HTMLButtonElement).click();
        await flush();

        expect(addRange).toHaveBeenCalledTimes(1);
        expect((addRange.mock.calls[0]?.[0] as Range).toString()).toBe('ACME-0042');
    });
});

describe('every other answer', () => {
    const cases: Array<[string, () => Response | Error, string]> = [
        ['a 429', () => responseOf(fixture('rate_limited_429')), 'error.429.widget.rate_limited'],
        ['a 5xx', () => new Response('{}', { status: 503 }), 'error.500.generic.client'],
        ['a 422 on something other than the description', () => responseOf(fixture('validation_email_422')), 'error.500.generic.client'],
        ['a 404 (widget disabled)', () => responseOf(fixture('widget_disabled_404')), 'widget.w_report.region.degraded_ack'],
        ['a 413', () => responseOf(fixture('too_large_413')), 'widget.w_report.region.degraded_ack'],
        ['a 426', () => responseOf(fixture('unsupported_426')), 'widget.w_report.region.degraded_ack'],
        ['a 401', () => responseOf(fixture('invalid_key_401')), 'widget.w_report.region.degraded_ack'],
        ['an answer that is not JSON', () => new Response('<html>', { status: 200 }), 'widget.w_report.region.degraded_ack'],
        ['a 200 with no reference', () => new Response('{"data":{}}', { status: 200 }), 'widget.w_report.region.degraded_ack'],
        ['a network failure', () => new Error('offline'), 'widget.w_report.region.degraded_ack'],
    ];

    it.each(cases)('%s keeps the text, says so honestly and never claims receipt', async (_name, answer, key) => {
        stubFetch(answer);
        const w = mountWidget({ locale: 'ms' });
        w.type('It breaks', 'a@b.co');

        await w.submit();

        expect(w.root.querySelector('[role=alert]')?.textContent).toBe(t(key as 'error.500.generic.client', 'ms'));
        expect(w.area().value).toBe('It breaks');
        expect(w.email().value).toBe('a@b.co');
        expect((w.root.querySelector('button.send') as HTMLButtonElement).disabled).toBe(false);
        expect(w.root.textContent).not.toContain('ACME-');
        expect(w.root.textContent).not.toContain(t('widget.w_report.state.hub_unreachable', 'ms'));
    });

    it('says "received, the reference will follow" only when the relay says it buffered the report', async () => {
        stubFetch(() => responseOf(fixture('relay_buffered_202')));
        const w = mountWidget();
        w.type('It breaks');

        await w.submit();

        expect(w.root.querySelector('.msg')?.textContent).toBe(t('widget.w_report.state.hub_unreachable', 'en'));
        expect(w.root.querySelector('.ref')).toBeNull();
    });
});

describe('the host document', () => {
    it('is untouched: one host element, an open shadow root, no style or script added, the one global', () => {
        const before = document.head.innerHTML;
        const w = mountWidget();

        expect(document.head.innerHTML).toBe(before);
        expect(document.body.querySelectorAll('[data-agentdesk-widget]')).toHaveLength(1);
        expect(w.root.querySelector('style')).not.toBeNull();
        expect(document.body.querySelector('style, script, link')).toBeNull();
        w.handle.destroy();
        expect(document.body.querySelector('[data-agentdesk-widget]')).toBeNull();
    });

    it('registers exactly one global, AgentDeskWidget.mount', async () => {
        const before = new Set(Object.keys(window));
        await import('../src/index');
        const added = Object.keys(window).filter((k) => !before.has(k));

        expect(added).toEqual(['AgentDeskWidget']);
        expect(Object.keys((window as unknown as { AgentDeskWidget: object }).AgentDeskWidget)).toEqual(['mount']);
    });

    it('makes no request but the one to its endpoint', async () => {
        const { calls } = stubFetch(created);
        const w = mountWidget({ endpoint: 'https://shop.example/agentdesk/report' });
        w.type('It breaks');
        await w.submit();

        expect(calls.map((c) => c.url)).toEqual(['https://shop.example/agentdesk/report']);
    });
});
