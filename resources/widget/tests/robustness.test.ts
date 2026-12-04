import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fixture, flush, mountWidget, responseOf, stubFetch, t } from './support';

const unhandled: unknown[] = [];
const onUnhandled = (reason: unknown): void => {
    unhandled.push(reason);
};

beforeEach(() => {
    window.localStorage.clear();
    window.history.replaceState({}, '', '/invoices');
    document.body.innerHTML = '';
    unhandled.length = 0;
    process.on('unhandledRejection', onUnhandled);
});
afterEach(() => {
    process.off('unhandledRejection', onUnhandled);
    vi.useRealTimers();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

const created = () => responseOf(fixture('created_201'));
const keyOf = (call: { init: RequestInit } | undefined): string | undefined => (call?.init.headers as Record<string, string> | undefined)?.['Idempotency-Key'];
const alertText = (root: ShadowRoot): string | undefined => root.querySelector('[role=alert]')?.textContent ?? undefined;

/** A fetch that never answers on its own but honours the abort signal, as a real one does. */
function hangingFetch(): { calls: Array<{ init: RequestInit }> } {
    const calls: Array<{ init: RequestInit }> = [];
    vi.stubGlobal('fetch', vi.fn((_url: string, init: RequestInit) => {
        calls.push({ init });

        return new Promise<Response>((_resolve, reject) => {
            init.signal?.addEventListener('abort', () => reject(new DOMException('aborted', 'AbortError')));
        });
    }));

    return { calls };
}

describe('a request that never answers (defect 1)', () => {
    it('is given up on after the bound, shown as the honest "could not capture" line, with the text kept and the retry on the SAME key', async () => {
        vi.useFakeTimers();
        const { calls } = hangingFetch();
        const w = mountWidget();
        w.type('It breaks', 'ali@acme.com');

        (w.root.querySelector('button.send') as HTMLButtonElement).click();
        await vi.advanceTimersByTimeAsync(9_999);
        expect((w.root.querySelector('button.send') as HTMLButtonElement).disabled).toBe(true);
        expect(w.root.textContent).toContain(t('widget.w_report.state.submitting', 'en'));
        expect(calls[0]?.init.signal?.aborted).toBe(false);

        await vi.advanceTimersByTimeAsync(2);

        expect(calls[0]?.init.signal?.aborted).toBe(true);
        expect(alertText(w.root)).toBe(t('widget.w_report.region.degraded_ack', 'en'));
        expect((w.root.querySelector('button.send') as HTMLButtonElement).disabled).toBe(false);
        expect(w.area().value).toBe('It breaks');
        expect(w.email().value).toBe('ali@acme.com');
        (w.root.querySelector('button.send') as HTMLButtonElement).click();
        await vi.advanceTimersByTimeAsync(1);
        expect(calls).toHaveLength(2);
        expect(keyOf(calls[1])).toBe(keyOf(calls[0]));
        expect(keyOf(calls[0])).toMatch(/^[0-9a-f-]{36}$/);
    });

    it('honours a bound the host sets, and a fast answer clears the timer', async () => {
        vi.useFakeTimers();
        const { calls } = hangingFetch();
        const w = mountWidget({ timeoutMs: 500 });
        w.type('It breaks');
        (w.root.querySelector('button.send') as HTMLButtonElement).click();

        await vi.advanceTimersByTimeAsync(501);

        expect(calls[0]?.init.signal?.aborted).toBe(true);
        expect(alertText(w.root)).toBe(t('widget.w_report.region.degraded_ack', 'en'));
        vi.useRealTimers();
        stubFetch(created);
        const fast = mountWidget({ timeoutMs: 50 });
        fast.type('x');
        await fast.submit();
        await new Promise((resolve) => setTimeout(resolve, 80));
        expect(fast.root.querySelector('.ref')?.textContent).toBe('ACME-0042');
    });
});

describe('nothing the widget does throws into the host (defect 2)', () => {
    it.each([
        ['crypto missing', () => vi.stubGlobal('crypto', undefined)],
        ['randomUUID and getRandomValues throw', () => vi.stubGlobal('crypto', { randomUUID: () => { throw new Error('no'); }, getRandomValues: () => { throw new Error('no'); } })],
        ['crypto an empty object', () => vi.stubGlobal('crypto', {})],
    ])('%s: the report is sent WITHOUT an Idempotency-Key and the reference is shown', async (_name, clobber) => {
        const { calls } = stubFetch(created);
        clobber();
        const w = mountWidget();
        w.type('It breaks');

        await w.submit();

        expect(calls).toHaveLength(1);
        expect(Object.keys(calls[0]?.init.headers as Record<string, string>).sort()).toEqual(['Accept', 'Content-Type']);
        expect(w.root.querySelector('.ref')?.textContent).toBe('ACME-0042');
        expect(unhandled).toEqual([]);
    });

    it.each([
        ['fetch missing', () => vi.stubGlobal('fetch', undefined)],
        ['fetch throws at once', () => vi.stubGlobal('fetch', () => { throw new TypeError('blocked'); })],
        ['fetch returns a non-promise', () => vi.stubGlobal('fetch', () => 42)],
        ['an answer whose status getter throws (outside send\'s own catch)', () => vi.stubGlobal('fetch', async () => ({ get status(): number { throw new Error('status'); }, json: async () => ({}) }))],
        ['the user agent getter throws', () => Object.defineProperty(window.navigator, 'userAgent', { get() { throw new Error('ua'); }, configurable: true })],
    ])('%s: a visible, honest state and no unhandled rejection', async (_name, clobber) => {
        const w = mountWidget();
        w.type('It breaks');
        clobber();

        await w.submit();
        await flush();

        expect(alertText(w.root)).toBe(t('widget.w_report.region.degraded_ack', 'en'));
        expect(w.area().value).toBe('It breaks');
        expect((w.root.querySelector('button.send') as HTMLButtonElement).disabled).toBe(false);
        expect(unhandled).toEqual([]);
        Reflect.deleteProperty(window.navigator, 'userAgent');
    });

    it('storage that throws on every access: the panel mounts, the language switches for the session and a report is sent', async () => {
        const { calls } = stubFetch(created);
        vi.spyOn(window, 'localStorage', 'get').mockImplementation(() => { throw new Error('storage blocked'); });
        const w = mountWidget({ locale: 'ms' });
        (w.root.querySelectorAll('.lang button')[0] as HTMLButtonElement).click();
        w.type('It breaks');

        await w.submit();

        expect(calls[0]?.body).toHaveProperty('locale', 'en');
        expect(w.root.querySelector('.ref')?.textContent).toBe('ACME-0042');
        expect(unhandled).toEqual([]);
    });

    it('a network failure is a REAL rejection that send() catches (the stub must reject, not return an error)', async () => {
        const stub = stubFetch(() => new Error('offline'));
        const w = mountWidget();
        w.type('It breaks');

        await w.submit();

        await expect(stub.results()[0]?.value).rejects.toThrow('offline');
        expect(alertText(w.root)).toBe(t('widget.w_report.region.degraded_ack', 'en'));
    });
});

describe('focus and announcement (accessibility)', () => {
    it('a language switch keeps focus on the pressed toggle', () => {
        const w = mountWidget({ locale: 'ms' });

        (w.root.querySelectorAll('.lang button')[0] as HTMLButtonElement).click();

        expect(w.root.activeElement?.textContent).toBe('EN');
        expect(w.root.activeElement?.getAttribute('aria-pressed')).toBe('true');
    });

    it('the buffered state moves focus to its message (the reference state does the same), so it is announced', async () => {
        stubFetch(() => responseOf(fixture('relay_buffered_202')));
        const w = mountWidget();
        w.type('It breaks');

        await w.submit();

        const message = w.root.querySelector('.msg');
        expect(message?.textContent).toBe(t('widget.w_report.state.hub_unreachable', 'en'));
        expect(w.root.activeElement).toBe(message);
        expect(w.root.activeElement?.getAttribute('tabindex')).toBe('-1');
    });
});

describe('the retry key belongs to the report the reporter wrote (defect 4)', () => {
    it('survives a language switch and an SPA navigation between a lost response and the retry; a different description or email takes a new key', async () => {
        let n = 0;
        const { calls } = stubFetch(() => (++n <= 4 ? new Error('offline') : created()));
        const w = mountWidget();
        w.type('It breaks', 'ali@acme.com');
        await w.submit();

        (w.root.querySelectorAll('.lang button')[1] as HTMLButtonElement).click(); // BM
        window.history.pushState({}, '', '/receipts'); // an SPA navigation: a new route
        await w.submit();
        expect(keyOf(calls[1])).toBe(keyOf(calls[0]));
        expect(calls[1]?.body).toMatchObject({ route: '/receipts', locale: 'ms' });

        w.type('It breaks, edited', 'ali@acme.com');
        await w.submit();
        expect(keyOf(calls[2])).not.toBe(keyOf(calls[0]));

        w.type('It breaks, edited', 'siti@acme.com');
        await w.submit();
        expect(keyOf(calls[3])).not.toBe(keyOf(calls[2]));

        await w.submit(); // unchanged since the last failure: the key is reused
        expect(keyOf(calls[4])).toBe(keyOf(calls[3]));
    });
});
