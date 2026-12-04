import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { mountWidget, t } from './support';

beforeEach(() => {
    window.localStorage.clear();
    document.body.innerHTML = '';
    vi.useFakeTimers();
});
afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

/** A relay that sends its HEADERS at once and then stalls: the body never arrives, but reading it honours the abort signal, as a real response's does. */
function stallingBody(status: number): { signals: AbortSignal[]; keys: Array<string | undefined> } {
    const signals: AbortSignal[] = [];
    const keys: Array<string | undefined> = [];
    vi.stubGlobal('fetch', vi.fn(async (_url: string, init: RequestInit) => {
        signals.push(init.signal as AbortSignal);
        keys.push((init.headers as Record<string, string>)['Idempotency-Key']);

        return {
            status,
            json: () => new Promise<unknown>((_resolve, reject) => {
                init.signal?.addEventListener('abort', () => reject(new DOMException('aborted', 'AbortError')));
            }),
        };
    }));

    return { signals, keys };
}

describe('the bound covers the body read, not only the headers', () => {
    it('a report whose headers arrive and whose body never does is given up on at the timeout: the honest line, the text kept, the retry on the same key', async () => {
        const { signals, keys } = stallingBody(201);
        const w = mountWidget({ timeoutMs: 3000 });
        w.type('It breaks', 'ali@acme.com');

        (w.root.querySelector('button.send') as HTMLButtonElement).click();
        await vi.advanceTimersByTimeAsync(2999);
        expect(w.root.textContent).toContain(t('widget.w_report.state.submitting', 'en'));
        expect((w.root.querySelector('button.send') as HTMLButtonElement).disabled).toBe(true);
        expect(signals[0]?.aborted).toBe(false);

        await vi.advanceTimersByTimeAsync(2);

        expect(signals[0]?.aborted).toBe(true);
        expect(w.root.querySelector('[role=alert]')?.textContent).toBe(t('widget.w_report.region.degraded_ack', 'en'));
        expect((w.root.querySelector('button.send') as HTMLButtonElement).disabled).toBe(false);
        expect(w.area().value).toBe('It breaks');
        expect(w.root.textContent).not.toContain('ACME-');
        (w.root.querySelector('button.send') as HTMLButtonElement).click();
        await vi.advanceTimersByTimeAsync(1);
        expect(keys).toHaveLength(2);
        expect(keys[1]).toBe(keys[0]);
    });

    it('the default bound is 10 seconds for a stalled body too', async () => {
        const { signals } = stallingBody(200);
        const w = mountWidget();
        w.type('It breaks');
        (w.root.querySelector('button.send') as HTMLButtonElement).click();

        await vi.advanceTimersByTimeAsync(9_999);
        expect(signals[0]?.aborted).toBe(false);
        await vi.advanceTimersByTimeAsync(2);

        expect(signals[0]?.aborted).toBe(true);
        expect(w.root.querySelector('[role=alert]')?.textContent).toBe(t('widget.w_report.region.degraded_ack', 'en'));
    });

    it('a configuration whose body never arrives is given up on at the timeout and the form renders in the fallback language', async () => {
        const { signals } = stallingBody(200);
        const w = mountWidget({ configEndpoint: '/agentdesk/config', timeoutMs: 2000, locale: 'ms' });
        expect(w.root.childNodes.length).toBe(0);

        await vi.advanceTimersByTimeAsync(1999);
        expect(w.root.childNodes.length).toBe(0);
        await vi.advanceTimersByTimeAsync(2);
        await w.handle.ready;

        expect(signals[0]?.aborted).toBe(true);
        expect(w.handle.disabled).toBe(false);
        expect(w.root.querySelector('button.send')?.textContent).toBe(t('widget.w_report.action.submit', 'ms'));
    });

    it('a body that arrives in time clears the timer: nothing is aborted afterwards', async () => {
        const signals: AbortSignal[] = [];
        vi.stubGlobal('fetch', vi.fn(async (_url: string, init: RequestInit) => {
            signals.push(init.signal as AbortSignal);

            return { status: 201, json: async () => ({ data: { reference: 'ACME-0042' } }) };
        }));
        const w = mountWidget({ timeoutMs: 1000 });
        w.type('x');
        (w.root.querySelector('button.send') as HTMLButtonElement).click();
        await vi.advanceTimersByTimeAsync(10);

        expect(w.root.querySelector('.ref')?.textContent).toBe('ACME-0042');
        await vi.advanceTimersByTimeAsync(5_000);
        expect(signals[0]?.aborted).toBe(false);
    });
});
