import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fetchConfig } from '../src/api';
import { COPY, type Locale } from '../src/copy';
import { LOCALE_KEY } from '../src/storage';
import { configFixtureNames, fixture, flush, mountWidget, responseOf, stubFetch, t, visibleStrings } from './support';

beforeEach(() => {
    window.localStorage.clear();
    document.body.innerHTML = '';
});
afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

const CONFIG = '/agentdesk/config';
const configAnswer = (locale: Locale | null, enabled = true) => (): Response | Error =>
    locale === null ? new Error('config unreachable') : new Response(JSON.stringify({ data: { locale, widget_enabled: enabled } }), { status: 200 });

/** The language shown on screen, read from the submit button's text (a key that differs in EN and BM). */
const shown = (root: ShadowRoot): Locale | null => {
    const label = root.querySelector('button.send')?.textContent;

    return label === t('widget.w_report.action.submit', 'ms') ? 'ms' : label === t('widget.w_report.action.submit', 'en') ? 'en' : null;
};

describe('AD-INT-02 AC1: the initial language (the reporter\'s choice > the host\'s locale > the configuration\'s > English)', () => {
    const choices: Array<Locale | null> = [null, 'en', 'ms'];
    const hosts: Array<Locale | undefined> = [undefined, 'en', 'ms'];
    const configs: Array<Locale | null> = [null, 'en', 'ms'];
    const cases = choices.flatMap((choice) => hosts.flatMap((host) => configs.map((config) => ({ choice, host, config }))));

    it.each(cases)('choice=$choice host=$host config=$config', async ({ choice, host, config }) => {
        if (choice !== null) {
            window.localStorage.setItem(LOCALE_KEY, choice);
        }
        stubFetch(configAnswer(config));
        const w = mountWidget({ configEndpoint: CONFIG, ...(host === undefined ? {} : { locale: host }) });

        await w.handle.ready;

        expect(shown(w.root)).toBe(choice ?? host ?? config ?? 'en');
    });

    it('T01: a ms client whose reporter has chosen nothing opens in Bahasa Melayu, from the real configuration answer', async () => {
        stubFetch(() => responseOf(fixture('config_200')));
        const w = mountWidget({ configEndpoint: CONFIG });

        await w.handle.ready;

        expect(shown(w.root)).toBe('ms');
        expect(window.localStorage.length).toBe(0);
        expect(w.root.querySelector('.panel')?.getAttribute('lang')).toBe('ms');
    });

    it('T02 (widget half): a reporter who switched to English opens in English a week later; another reporter on the same ms application still sees BM', async () => {
        stubFetch(() => responseOf(fixture('config_200')));
        const ali = mountWidget({ configEndpoint: CONFIG });
        await ali.handle.ready;
        (ali.root.querySelectorAll('.lang button')[0] as HTMLButtonElement).click();
        document.body.innerHTML = '';

        const aliLater = mountWidget({ configEndpoint: CONFIG });
        await aliLater.handle.ready;
        expect(shown(aliLater.root)).toBe('en');

        document.body.innerHTML = '';
        window.localStorage.clear(); // a different browser: siti has chosen nothing
        const siti = mountWidget({ configEndpoint: CONFIG });
        await siti.handle.ready;
        expect(shown(siti.root)).toBe('ms');
    });
});

describe('the configuration request', () => {
    it('is a GET, same-origin, with no body, no key and no idempotency key, to the host-named URL only', async () => {
        const { calls } = stubFetch(() => responseOf(fixture('config_200')));
        const w = mountWidget({ configEndpoint: 'https://shop.example/agentdesk/config' });

        await w.handle.ready;

        expect(calls.map((c) => c.url)).toEqual(['https://shop.example/agentdesk/config']);
        const init = calls[0]?.init as RequestInit;
        expect([init.method, init.credentials, init.body]).toEqual(['GET', 'same-origin', undefined]);
        expect(Object.keys(init.headers as Record<string, string>)).toEqual(['Accept']);
        expect(init.signal).toBeInstanceOf(AbortSignal);
    });

    it('withholds the panel while it waits, and renders nothing when the widget is disabled for this client', async () => {
        let release: (r: Response) => void = () => undefined;
        const { calls } = stubFetch(() => new Promise<Response>((resolve) => { release = resolve; }));
        const w = mountWidget({ configEndpoint: CONFIG });
        expect(w.root.childNodes.length).toBe(0);

        release(responseOf(fixture('config_widget_disabled_200')));
        await w.handle.ready;

        expect(w.handle.disabled).toBe(true);
        expect(w.root.childNodes.length).toBe(0);
        expect(visibleStrings(w.root)).toEqual([]);
        expect(calls).toHaveLength(1); // nothing was asked of the report route
    });

    it('does not read widget_enabled as true from anything but the boolean', async () => {
        for (const bad of [{ locale: 'ms', widget_enabled: 'false' }, { locale: 'ms', widget_enabled: 0 }, { locale: 'ms' }, { locale: 'fr', widget_enabled: true }, { widget_enabled: false }, null, []]) {
            stubFetch(() => new Response(JSON.stringify({ data: bad }), { status: 200 }));
            expect(await fetchConfig(CONFIG), JSON.stringify(bad)).toBeNull();
        }
    });
});

describe('a configuration outage still renders the form (the hub enforces widget_enabled on submit)', () => {
    const failures: Array<[string, () => Response | Error]> = [
        ['a network failure', () => new Error('offline')],
        ['the real 401', () => responseOf(fixture('config_invalid_key_401'))],
        ['the real 426', () => responseOf(fixture('config_unsupported_426'))],
        ['the real 429', () => responseOf(fixture('config_rate_limited_429'))],
        ['a 5xx', () => new Response('{}', { status: 503 })],
        ['a body that is not JSON', () => new Response('<html>', { status: 200 })],
        ['a body of another shape', () => new Response('{"data":{"locale":"fr","widget_enabled":true}}', { status: 200 })],
    ];

    it.each(failures)('%s: the form, in the host\'s language', async (_name, answer) => {
        stubFetch(answer);
        const w = mountWidget({ configEndpoint: CONFIG, locale: 'ms' });

        await w.handle.ready;

        expect(w.handle.disabled).toBe(false);
        expect(shown(w.root)).toBe('ms');
        expect(w.area()).not.toBeNull();
    });

    it('a configuration that never answers is given up on after the timeout, and the form renders', async () => {
        vi.useFakeTimers();
        stubFetch(() => new Promise<Response>(() => undefined));
        const w = mountWidget({ configEndpoint: CONFIG, timeoutMs: 2000 });
        expect(w.root.childNodes.length).toBe(0);

        // The fake never rejects on abort, so the timeout is observed through the signal the widget passed.
        const calls = (globalThis.fetch as unknown as { mock: { calls: Array<[string, RequestInit]> } }).mock.calls;
        await vi.advanceTimersByTimeAsync(1999);
        expect(calls[0]?.[1].signal?.aborted).toBe(false);
        await vi.advanceTimersByTimeAsync(2);
        expect(calls[0]?.[1].signal?.aborted).toBe(true);
    });

    it('the config fixtures are the route\'s real answers (the hub also sends pii_rules and breadcrumbs_enabled, which only the sensor uses), and the widget reads exactly the two keys', async () => {
        expect(configFixtureNames().filter((n) => fixture(n).status === 200)).toEqual(['config_200', 'config_widget_disabled_200']);
        for (const name of ['config_200', 'config_widget_disabled_200']) {
            expect(Object.keys((fixture(name).body as { data: object }).data)).toEqual(['locale', 'widget_enabled', 'pii_rules', 'breadcrumbs_enabled']);
        }

        // The real answer, rules and all, yields exactly the two values; a widget that read the rules would carry them out.
        stubFetch(() => new Response(JSON.stringify(fixture('config_200').body), { status: 200 }));
        const read = await fetchConfig(CONFIG);
        expect(Object.keys(read ?? {}).sort()).toEqual(['locale', 'widgetEnabled']);
    });
});

describe('the report request has a timeout too', () => {
    it('is abandoned after the timeout and shown as the honest "could not capture" line, text kept', async () => {
        const { calls } = stubFetch(() => new Promise<Response>((_resolve, reject) => {
            setTimeout(() => reject(new Error('aborted')), 30);
        }));
        const w = mountWidget({ timeoutMs: 5 });
        w.type('It breaks');

        await w.submit();
        await new Promise((resolve) => setTimeout(resolve, 50));
        await flush();

        expect((calls[0]?.init as RequestInit).signal).toBeInstanceOf(AbortSignal);
        expect(w.root.querySelector('[role=alert]')?.textContent).toBe(t('widget.w_report.region.degraded_ack', 'en'));
        expect(w.area().value).toBe('It breaks');
    });
});

describe('the language switch', () => {
    it('keeps what was typed and the email, moves focus to the toggle, updates the lang attribute, and nothing is stored but the choice', async () => {
        stubFetch(() => new Error('unused'));
        const w = mountWidget({ locale: 'ms' });
        w.type('Pecah di halaman invois', 'ali@acme.com');
        expect(w.root.querySelector('.panel')?.getAttribute('lang')).toBe('ms');

        (w.root.querySelectorAll('.lang button')[0] as HTMLButtonElement).click();

        expect(w.root.querySelector('.panel')?.getAttribute('lang')).toBe('en');
        expect(w.area().value).toBe('Pecah di halaman invois');
        expect(w.email().value).toBe('ali@acme.com');
        expect(w.root.activeElement?.textContent).toBe('EN');
        expect(w.root.activeElement?.getAttribute('aria-pressed')).toBe('true');
        expect(Object.keys(window.localStorage)).toEqual([LOCALE_KEY]);
    });

    it('hi-fi 07 state 2: Bahasa Melayu with an empty description shows the BM form (with the approved file label and hint) and the BM validation line, and nothing else', async () => {
        stubFetch(() => new Error('unused'));
        const w = mountWidget({ locale: 'ms' });
        w.type('   ');

        await w.submit();

        expect(visibleStrings(w.root)).toEqual([
            t('widget.w_report.region.panel', 'ms'), 'EN', 'BM', t('widget.w_report.state.default', 'ms'), t('widget.w_report.state.validation', 'ms'),
            t('help.widget.no_account', 'ms'), t('widget.w_report.action.add_screenshot', 'ms'), t('help.attachments.widget', 'ms'), t('widget.w_report.action.submit', 'ms'),
        ]);
        expect(t('widget.w_report.state.validation', 'ms')).toBe(COPY['widget.w_report.state.validation'].ms);
        expect(w.area().getAttribute('aria-invalid')).toBe('true');
    });
});
