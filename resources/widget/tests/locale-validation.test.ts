import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { LOCALE_KEY } from '../src/storage';
import { mountWidget, stubFetch, t } from './support';

beforeEach(() => {
    window.localStorage.clear();
    document.body.innerHTML = '';
});
afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

const CONFIG = '/agentdesk/config';
const answer = (locale: unknown) => (): Response => new Response(JSON.stringify({ data: { locale, widget_enabled: true } }), { status: 200 });
const INVALID: unknown[] = ['fr', 'EN', '', 7, 'ms '];
const valid = (v: unknown): v is 'en' | 'ms' => v === 'en' || v === 'ms';

describe('one test of a language for all three sources: only en and ms count, anything else is no value and falls through', () => {
    const sources: unknown[] = [undefined, 'en', 'ms', ...INVALID];
    const cases = sources.flatMap((stored) => sources.flatMap((host) => sources.map((config) => ({ stored, host, config }))));

    it.each(cases)('stored=$stored host=$host config=$config', async ({ stored, host, config }) => {
        if (stored !== undefined) {
            window.localStorage.setItem(LOCALE_KEY, String(stored));
        }
        stubFetch(answer(config));
        const w = mountWidget({ configEndpoint: CONFIG, ...(host === undefined ? {} : { locale: host as 'en' }) });
        await w.handle.ready;

        const expected = [stored, host, config].find(valid) ?? 'en';
        expect(w.root.querySelector('.panel')?.getAttribute('lang')).toBe(expected);
        expect(w.root.querySelector('button.send')?.textContent).toBe(t('widget.w_report.action.submit', expected));
        expect([...w.root.querySelectorAll('button[aria-pressed=true]')]).toHaveLength(1);
    });
});

describe('nothing in the startup path throws into the host page, and ready never rejects', () => {
    it('a render that throws once: ready resolves, the form is drawn, and no error or rejection reaches the page', async () => {
        const seen: unknown[] = [];
        const onError = (e: Event): void => void seen.push(e);
        window.addEventListener('error', onError);
        window.addEventListener('unhandledrejection', onError);
        stubFetch(answer('ms'));
        const real = document.createElement.bind(document);
        let thrown = false;
        const w = mountWidget({ configEndpoint: CONFIG });
        vi.spyOn(document, 'createElement').mockImplementation(((tag: string) => {
            if (!thrown) {
                thrown = true;
                throw new Error('render exploded');
            }

            return real(tag);
        }) as typeof document.createElement);

        await expect(w.handle.ready).resolves.toBeUndefined();
        await new Promise((r) => setTimeout(r, 0));
        window.removeEventListener('error', onError);
        window.removeEventListener('unhandledrejection', onError);

        expect(thrown).toBe(true);
        expect(seen).toEqual([]);
        expect(w.root.querySelector('button.send')).not.toBeNull();
    });

    it('a render that always throws: ready still resolves', async () => {
        stubFetch(answer('en'));
        const w = mountWidget({ configEndpoint: CONFIG });
        vi.spyOn(document, 'createElement').mockImplementation((() => {
            throw new Error('render exploded');
        }) as typeof document.createElement);

        await expect(w.handle.ready).resolves.toBeUndefined();
    });

    it('a disabled widget stays empty, ready resolved', async () => {
        stubFetch(() => new Response(JSON.stringify({ data: { locale: 'en', widget_enabled: false } }), { status: 200 }));
        const w = mountWidget({ configEndpoint: CONFIG });

        await expect(w.handle.ready).resolves.toBeUndefined();
        expect(w.handle.disabled).toBe(true);
        expect(w.root.childNodes.length).toBe(0);
    });
});
