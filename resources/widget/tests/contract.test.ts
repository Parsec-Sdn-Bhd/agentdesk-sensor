import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { readdirSync } from 'node:fs';
import { configFixtureNames, fixture, fixtureNames, mountWidget, relayFixtureNames, responseOf, stubFetch, t } from './support';

beforeEach(() => {
    window.localStorage.clear();
    document.body.innerHTML = '';
});
afterEach(() => vi.unstubAllGlobals());

/** What the widget makes of each answer. The fixtures are the hub's REAL responses (tests/Feature/Intake/WidgetContractFixturesTest compares them with the route). */
const EXPECTED: Record<string, 'submitted' | 'validation' | 'rate' | 'server' | 'degraded' | 'buffered'> = {
    created_201: 'submitted',
    replay_200: 'submitted',
    validation_description_422: 'validation',
    validation_email_422: 'server',
    rate_limited_429: 'rate',
    widget_disabled_404: 'degraded',
    too_large_413: 'degraded',
    unsupported_426: 'degraded',
    invalid_key_401: 'degraded',
    relay_buffered_202: 'buffered',
    // The relay's own refusals (RelayContractFixturesTest): the buffer refusing is the capture-failed sentence, never a "received"; every other relay answer is read as built.
    relay_capture_failed_503: 'degraded',
    relay_forbidden_origin_403: 'degraded',
    relay_payload_too_large_413: 'degraded',
    relay_unsupported_media_415: 'degraded',
    relay_upstream_error_502: 'server',
    relay_validation_description_422: 'validation',
};

describe('the committed fixtures', () => {
    it('are exactly the answers the widget handles, and the relay\'s proposal is the only one not from the hub', () => {
        expect(Object.keys(EXPECTED).sort()).toEqual([...fixtureNames()].sort());
        const relay = fixtureNames().filter((n) => fixture(n).relay === true);

        expect(relay.sort()).toEqual([...relayFixtureNames()].sort());
    });

    it('are all of the files in the fixtures directory: none unreferenced, none missing', () => {
        const files = readdirSync(`${process.cwd()}/packages/sensor/resources/widget/tests/fixtures`).map((f) => f.replace(/\.json$/, '')).sort();

        expect(files).toEqual([...fixtureNames(), ...configFixtureNames()].sort());
    });

    it('carry the keys and types the widget reads', () => {
        for (const name of ['created_201', 'replay_200']) {
            const f = fixture(name);
            expect(Object.keys(f.body as object)).toEqual(['data']);
            expect(typeof (f.body as { data: { reference: unknown } }).data.reference).toBe('string');
        }
        const validation = fixture('validation_description_422').body as { code: string; errors: Array<{ field: string; rule: string }> };
        expect(validation.code).toBe('malformed_payload');
        expect(validation.errors.every((e) => typeof e.field === 'string' && typeof e.rule === 'string')).toBe(true);
        expect(fixture('rate_limited_429').retryAfter).toBe(true);
    });
});

describe.each(Object.entries(EXPECTED))('%s', (name, outcome) => {
    it.each(['en', 'ms'] as const)(`is shown as ${outcome} (%s)`, async (locale) => {
        stubFetch(() => responseOf(fixture(name)));
        const w = mountWidget({ locale });
        w.type('It breaks', 'ali@acme.com');

        await w.submit();

        const alert = w.root.querySelector('[role=alert]')?.textContent;
        const message = w.root.querySelector('.msg')?.textContent;
        switch (outcome) {
            case 'submitted':
                expect(message).toBe(t('widget.w_report.state.submitted', locale).replace('{ticket_ref}', 'ACME-0042'));
                expect(w.root.querySelector('.ref')?.textContent).toBe('ACME-0042');
                break;
            case 'buffered':
                expect(message).toBe(t('widget.w_report.state.hub_unreachable', locale));
                break;
            case 'validation':
                expect(alert).toBe(t('widget.w_report.state.validation', locale));
                break;
            case 'rate':
                expect(alert).toBe(t('error.429.widget.rate_limited', locale));
                break;
            case 'server':
                expect(alert).toBe(t('error.500.generic.client', locale));
                break;
            case 'degraded':
                expect(alert).toBe(t('widget.w_report.region.degraded_ack', locale));
                break;
        }
    });
});
