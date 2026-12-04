import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { LOCALE_KEY } from '../src/storage';
import { fixture, flush, mountWidget, responseOf, stubFetch } from './support';

const DESCRIPTION = 'Invoice PDF download returns a 500';
const EMAIL = 'ali@acme.com';

/** Every client-side store a widget could use, instrumented: touching one that is not the locale key is a failure. */
function instrument(): { touched: string[] } {
    const touched: string[] = [];
    const trap = (name: string) => ({ get: () => { touched.push(name); throw new Error(`${name} used`); }, configurable: true });
    Object.defineProperty(globalThis, 'indexedDB', trap('indexedDB'));
    Object.defineProperty(globalThis, 'caches', trap('caches'));
    Object.defineProperty(window.navigator, 'serviceWorker', trap('serviceWorker'));

    return { touched };
}

beforeEach(() => {
    window.localStorage.clear();
    window.sessionStorage.clear();
    document.cookie.split(';').forEach((c) => { document.cookie = `${c.split('=')[0]}=; expires=Thu, 01 Jan 1970 00:00:00 GMT`; });
    document.body.innerHTML = '';
});
afterEach(() => {
    vi.unstubAllGlobals();
    for (const name of ['indexedDB', 'caches']) {
        Reflect.deleteProperty(globalThis, name);
    }
    Reflect.deleteProperty(window.navigator, 'serviceWorker');
});

describe('AD-INT-01 AC4 / T05: nothing persists beyond the session\'s display but the locale', () => {
    it('after a report with a reference, the stores hold the locale key and nothing else, and nothing contains the report', async () => {
        const probe = instrument();
        stubFetch(() => responseOf(fixture('created_201')));
        const w = mountWidget({ clientSystemId: '0199d0a0-0000-7000-8000-00000000abcd' });
        w.type(DESCRIPTION, EMAIL);
        (w.root.querySelectorAll('.lang button')[1] as HTMLButtonElement).click();
        const again = mountWidget({ locale: 'ms' });
        again.type(DESCRIPTION, EMAIL);
        await again.submit();

        expect(again.root.textContent).toContain('ACME-0042');
        expect(Object.keys(window.localStorage)).toEqual([LOCALE_KEY]);
        expect(window.localStorage.getItem(LOCALE_KEY)).toBe('ms');
        expect(window.sessionStorage.length).toBe(0);
        expect(document.cookie).toBe('');
        const everything = JSON.stringify({ local: { ...window.localStorage }, session: { ...window.sessionStorage }, cookie: document.cookie });
        for (const secret of ['ACME-0042', DESCRIPTION, EMAIL, '0199d0a0', 'Invoice']) {
            expect(everything, secret).not.toContain(secret);
        }
        expect(probe.touched).toEqual([]);
    });

    it('stores nothing at all for a report that was never given a language choice, whatever the answer', async () => {
        for (const answer of [() => responseOf(fixture('created_201')), () => responseOf(fixture('rate_limited_429')), () => new Error('offline'), () => responseOf(fixture('relay_buffered_202'))]) {
            stubFetch(answer);
            const w = mountWidget();
            w.type(DESCRIPTION, EMAIL);
            await w.submit();
            document.body.innerHTML = '';
        }

        expect(window.localStorage.length).toBe(0);
        expect(window.sessionStorage.length).toBe(0);
        expect(document.cookie).toBe('');
    });

    it('a new session with the client application unreachable shows no ticket and no reference (T10): nothing local to render from', async () => {
        stubFetch(() => responseOf(fixture('created_201')));
        const first = mountWidget();
        first.type(DESCRIPTION, EMAIL);
        await first.submit();
        expect(first.root.textContent).toContain('ACME-0042');
        document.body.innerHTML = '';

        stubFetch(() => new Error('offline'));
        const second = mountWidget();

        expect(second.root.textContent).not.toContain('ACME-0042');
        expect(second.root.textContent).not.toContain(DESCRIPTION);
        expect(second.area().value).toBe('');
        expect(second.email().value).toBe('');
        expect(second.root.querySelector('.ref')).toBeNull();
        await flush();
    });

    it('survives storage that throws: the choice lasts for the session\'s display only', async () => {
        vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => { throw new Error('quota'); });
        vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => { throw new Error('blocked'); });
        const w = mountWidget({ locale: 'ms' });

        (w.root.querySelectorAll('.lang button')[0] as HTMLButtonElement).click();

        expect(w.root.querySelectorAll('.lang button')[0]?.getAttribute('aria-pressed')).toBe('true');
        vi.restoreAllMocks();
    });
});
