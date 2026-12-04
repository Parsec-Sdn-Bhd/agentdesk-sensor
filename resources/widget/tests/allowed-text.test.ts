import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { COPY, type CopyKey, type Locale } from '../src/copy';
import { LOCALE_KEY } from '../src/storage';
import { fixture, mountWidget, responseOf, stubFetch, t, visibleStrings, type Mounted } from './support';

beforeEach(() => {
    window.localStorage.clear();
    document.body.innerHTML = '';
    vi.spyOn(console, 'warn').mockImplementation(() => undefined);
});
afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

const LOCALES: Locale[] = ['en', 'ms'];
const REFERENCE = 'ACME-0042';

/** Everything the widget may ever show: a CONTENT_COPY value (in the reporter's language, or English where the document has no BM), the two language codes, the reference. */
function allowed(locale: Locale): Set<string> {
    const set = new Set<string>(['EN', 'BM', REFERENCE]);
    for (const key of Object.keys(COPY) as CopyKey[]) {
        const value = t(key, locale);
        if (key === 'widget.w_report.state.submitted') {
            value.split('{ticket_ref}').forEach((part) => part.trim() !== '' && set.add(part.trim()));
        } else {
            set.add(value);
        }
    }

    return set;
}

const header = (locale: Locale): string[] => [t('widget.w_report.region.panel', locale), 'EN', 'BM'];
const form = (locale: Locale, ...between: string[]): string[] => [
    ...header(locale), t('widget.w_report.state.default', locale), ...between.filter((s) => s.startsWith('#')).map((s) => s.slice(1)),
    t('help.widget.no_account', locale), t('widget.w_report.action.add_screenshot', locale), t('help.attachments.widget', locale), ...between.filter((s) => !s.startsWith('#')), t('widget.w_report.action.submit', locale),
];

type Phase = { name: string; drive: (w: Mounted) => Promise<void>; expected: (locale: Locale) => string[]; fetchAnswer: () => Promise<Response> | Response | Error };
const never = (): Promise<Response> => new Promise<Response>(() => undefined);

const PHASES: Phase[] = [
    { name: 'idle', drive: async () => undefined, fetchAnswer: () => new Error('unused'), expected: (l) => form(l) },
    { name: 'typing', drive: async (w) => w.type('Invoice PDF download returns a 500', 'ali@acme.com'), fetchAnswer: () => new Error('unused'), expected: (l) => form(l) },
    { name: 'submitting', drive: async (w) => { w.type('It breaks'); (w.root.querySelector('button.send') as HTMLButtonElement).click(); await Promise.resolve(); }, fetchAnswer: never, expected: (l) => form(l, t('widget.w_report.state.submitting', l)) },
    { name: 'validation error', drive: async (w) => { w.type('   '); await w.submit(); }, fetchAnswer: () => new Error('unused'), expected: (l) => form(l, `#${t('widget.w_report.state.validation', l)}`) },
    { name: 'submitted with the copyable reference', drive: async (w) => { w.type('It breaks'); await w.submit(); }, fetchAnswer: () => responseOf(fixture('created_201')),
        expected: (l) => [...header(l), t('widget.w_report.state.submitted', l).split('{ticket_ref}')[0]!.trim(), REFERENCE, t('widget.w_report.region.confirmation', l), t('help.widget.after_submit', l)] },
    { name: 'rate-limited', drive: async (w) => { w.type('It breaks'); await w.submit(); }, fetchAnswer: () => responseOf(fixture('rate_limited_429')), expected: (l) => form(l, t('error.429.widget.rate_limited', l)) },
    { name: 'server error', drive: async (w) => { w.type('It breaks'); await w.submit(); }, fetchAnswer: () => new Response('{}', { status: 502 }), expected: (l) => form(l, t('error.500.generic.client', l)) },
    { name: 'network error (degraded)', drive: async (w) => { w.type('It breaks'); await w.submit(); }, fetchAnswer: () => new Error('offline'), expected: (l) => form(l, t('widget.w_report.region.degraded_ack', l)) },
    { name: 'timed out (the request never answered)', fetchAnswer: never, expected: (l) => form(l, t('widget.w_report.region.degraded_ack', l)),
        drive: async (w) => {
            vi.useFakeTimers();
            vi.stubGlobal('fetch', vi.fn((_url: string, init: RequestInit) => new Promise<Response>((_resolve, reject) => {
                init.signal?.addEventListener('abort', () => reject(new DOMException('aborted', 'AbortError')));
            })));
            w.type('It breaks');
            (w.root.querySelector('button.send') as HTMLButtonElement).click();
            await vi.advanceTimersByTimeAsync(10_001);
        } },
    { name: 'buffered by the relay', drive: async (w) => { w.type('It breaks'); await w.submit(); }, fetchAnswer: () => responseOf(fixture('relay_buffered_202')), expected: (l) => [...header(l), t('widget.w_report.state.hub_unreachable', l)] },
];

describe('allowedText: every string in every state is a CONTENT_COPY value, in both languages', () => {
    for (const locale of LOCALES) {
        for (const phase of PHASES) {
            it(`${phase.name} (${locale})`, async () => {
                stubFetch(phase.fetchAnswer);
                const w = mountWidget({ locale });

                await phase.drive(w);

                const strings = visibleStrings(w.root);
                expect(strings).toEqual(phase.expected(locale));
                const ok = allowed(locale);
                expect(strings.filter((s) => !ok.has(s))).toEqual([]);
            });
        }
    }

    it('shows no text attribute at all (placeholders, labels, titles): their strings have no key yet', async () => {
        stubFetch(() => responseOf(fixture('created_201')));
        for (const locale of LOCALES) {
            const w = mountWidget({ locale });
            expect(visibleStrings(w.root).filter((s) => s.startsWith('['))).toEqual([]);
            w.handle.destroy();
        }
    });

    it('names the two fields from existing keys (aria-labelledby), and the toggle by its codes', () => {
        const w = mountWidget({ locale: 'ms' });

        expect(w.root.getElementById('guide')?.textContent).toBe(t('widget.w_report.state.default', 'ms'));
        expect(w.area().getAttribute('aria-labelledby')).toBe('guide');
        expect(w.root.getElementById('email-hint')?.textContent).toBe(t('help.widget.no_account', 'ms'));
        expect(w.email().getAttribute('aria-labelledby')).toBe('email-hint');
        expect([...w.root.querySelectorAll('.lang button')].map((b) => [b.textContent, b.getAttribute('aria-pressed')])).toEqual([['EN', 'false'], ['BM', 'true']]);
    });

    it('reports a BM gap (the three help rows) once per key to the console, and renders English', async () => {
        vi.resetModules();
        const { mount } = await import('../src/panel');
        const warn = vi.spyOn(console, 'warn').mockImplementation(() => undefined);
        const gaps = () => warn.mock.calls.filter((c) => c[0] === 'agentdesk.widget.missing_key').map((c) => c[1]);
        window.localStorage.setItem(LOCALE_KEY, 'ms');

        const first = mount({ endpoint: '/x' });

        expect(first.element.shadowRoot?.getElementById('email-hint')?.textContent).toBe(COPY['help.widget.no_account'].en);
        expect(gaps()).toEqual([{ locale: 'ms', string_key: 'help.widget.no_account' }, { locale: 'ms', string_key: 'help.attachments.widget' }]);
        mount({ endpoint: '/x' });
        expect(gaps()).toHaveLength(2);
    });
});
