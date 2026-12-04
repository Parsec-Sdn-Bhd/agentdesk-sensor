import { readFileSync } from 'node:fs';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { FILE_EXTENSIONS, FILE_MAX_BYTES } from '../src/api';
import { COPY } from '../src/copy';
import { LOCALE_KEY } from '../src/storage';
import { fixture, mountWidget, responseOf, stubFetch, t, visibleStrings, type Mounted } from './support';

/*
 * The file control of the report form (S12-003 PR 2; AD-INT-11, the user's ruling G1, option A): ONE file per report, an image or a text, log or csv. It is chosen, shown by name, removable, held in
 * memory only, sent as multipart `report` + `file` to the relay (which strips or scrubs it before it leaves the client's system), and a refusal is the approved sentence with everything the
 * reporter wrote kept (B-15). The widget decides nothing about the bytes.
 */
beforeEach(() => {
    window.localStorage.clear();
    window.sessionStorage.clear();
    document.body.innerHTML = '';
    vi.spyOn(console, 'warn').mockImplementation(() => undefined);
});
afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

const refusal = (code: string): Response => new Response(JSON.stringify({ type: `urn:agentdesk:ingest:${code}`, status: 422, code }), { status: 422, headers: { 'Content-Type': 'application/problem+json' } });

function choose(w: Mounted, name: string, bytes: BlobPart[] = ['x'], type = ''): File {
    const input = w.root.getElementById('file') as HTMLInputElement;
    const file = new File(bytes, name, { type });
    Object.defineProperty(input, 'files', { value: { 0: file, length: 1, item: (i: number) => (i === 0 ? file : null) }, configurable: true });
    input.dispatchEvent(new Event('change'));

    return file;
}

const alertText = (w: Mounted): string[] => [...w.root.querySelectorAll('[role=alert]')].map((e) => e.textContent ?? '');

describe('the limits are the relay limits, read from it, not typed twice', () => {
    const relay = readFileSync(`${process.cwd()}/packages/sensor/src/Widget/ReportFile.php`, 'utf8');

    it('FILE_EXTENSIONS is ReportFile::SCRUBBABLE and FILE_MAX_BYTES is ReportFile::MAX_BYTES', () => {
        const scrubbable = /const SCRUBBABLE = \[([^\]]*)\]/.exec(relay)?.[1] ?? '';
        const maxBytes = /const MAX_BYTES = ([0-9_]+);/.exec(relay)?.[1] ?? '';

        expect([...FILE_EXTENSIONS].sort()).toEqual([...scrubbable.matchAll(/'([a-z]+)'/g)].map((m) => m[1]).sort());
        expect(FILE_MAX_BYTES).toBe(Number(maxBytes.replaceAll('_', '')));
        expect(FILE_EXTENSIONS.length).toBe(7);
    });

    it('the widget never shows the count sentence: it is not in the catalogue, and a count refusal shows the scrub failure sentence', async () => {
        expect(Object.keys(COPY)).not.toContain('error.state.attachment.count');
        stubFetch(() => refusal('attachment_limit_exceeded'));
        const w = mountWidget({ locale: 'en' });
        w.type('It breaks');
        choose(w, 'screen.png');

        await w.submit();

        expect(alertText(w)).toEqual([t('error.state.attachment.scrub_failed', 'en')]);
        expect(visibleStrings(w.root).join(' ')).not.toContain('20 files');
    });
});

describe('the control', () => {
    it('is one native file input with the approved label and hint, an accept list of the seven types and `.jpeg`, and no `multiple`', () => {
        const w = mountWidget({ locale: 'en' });
        const input = w.root.getElementById('file') as HTMLInputElement;

        expect(input.type).toBe('file');
        expect(input.hasAttribute('multiple')).toBe(false);
        expect(input.accept.split(',').sort()).toEqual(['.csv', '.gif', '.jpeg', '.jpg', '.log', '.png', '.txt', '.webp']);
        expect(w.root.querySelector('label[for=file]')?.textContent).toBe(t('widget.w_report.action.add_screenshot', 'en'));
        expect(w.root.getElementById('file-hint')?.textContent).toBe(t('help.attachments.widget', 'en'));
        expect(input.getAttribute('aria-describedby')).toBe('file-hint');
    });

    it('in Bahasa Melayu the label is BM and the hint, which the document gives in English only, is English', () => {
        const w = mountWidget({ locale: 'ms' });

        expect(w.root.querySelector('label[for=file]')?.textContent).toBe(t('widget.w_report.action.add_screenshot', 'ms'));
        expect(w.root.getElementById('file-hint')?.textContent).toBe(t('help.attachments.widget', 'en'));
    });

    it('shows a chosen file by name with Remove and announces it; Remove clears it and puts focus back on the control', () => {
        const w = mountWidget({ locale: 'en' });

        choose(w, 'screen.png');

        expect(w.root.querySelector('.filename')?.textContent).toBe('screen.png');
        expect(w.root.querySelector('[role=status]')?.textContent).toBe(t('widget.w_report.state.screenshot_added', 'en'));
        const remove = w.root.getElementById('remove') as HTMLButtonElement;
        expect(remove.textContent).toBe(t('widget.w_report.action.remove_screenshot', 'en'));
        expect(w.root.activeElement).toBe(remove);
        remove.click();
        expect(w.root.querySelector('.filename')).toBeNull();
        expect(w.root.querySelector('[role=status]')).toBeNull();
        expect(w.root.activeElement).toBe(w.root.getElementById('file'));
    });

    it('accepts `.jpeg` in any case as a jpg (#704) and still refuses the neighbours of it', () => {
        const w = mountWidget({ locale: 'en' });

        for (const name of ['photo.jpeg', 'PHOTO.JPEG', 'a.b.Jpeg']) {
            choose(w, name);
            expect(alertText(w)).toEqual([]);
            expect(w.root.querySelector('.filename')?.textContent).toBe(name);
        }
        for (const name of ['photo.jpe', 'photo.jpegx', 'photo.jpeg.exe', 'photo.jfif']) {
            choose(w, name);
            expect(alertText(w)).toEqual([t('error.state.attachment.type', 'en')]);
        }
    });

    it('refuses on the spot a type off the list, a file over 10 MB (both sides of the line) and an empty file, with the approved sentence and no request', () => {
        const calls = stubFetch(() => new Error('unused')).calls;
        const w = mountWidget({ locale: 'en' });

        choose(w, 'doc.pdf');
        expect(alertText(w)).toEqual([t('error.state.attachment.type', 'en')]);
        expect(w.root.querySelector('.filename')).toBeNull();
        choose(w, 'big.png', [new Uint8Array(10_485_761)]);
        expect(alertText(w)).toEqual([t('error.state.attachment.size', 'en')]);
        choose(w, 'edge.png', [new Uint8Array(10_485_760)]);
        expect(alertText(w)).toEqual([]);
        expect(w.root.querySelector('.filename')?.textContent).toBe('edge.png');
        choose(w, 'empty.txt', []);
        expect(alertText(w)).toEqual([t('error.state.attachment.empty', 'en')]);
        choose(w, 'noextension');
        expect(alertText(w)).toEqual([t('error.state.attachment.type', 'en')]);
        expect(calls).toHaveLength(0);
    });
});

describe('sending', () => {
    it('without a file the request is the JSON it always was', async () => {
        const { calls } = stubFetch(() => responseOf(fixture('created_201')));
        const w = mountWidget({ locale: 'en' });
        w.type('It breaks');

        await w.submit();

        expect((calls[0]?.init.headers as Record<string, string>)['Content-Type']).toBe('application/json');
        expect(calls[0]?.form).toBeNull();
    });

    it('with a file it is multipart: the same report JSON in `report` and the file in `file`, no Content-Type set by hand', async () => {
        const { calls } = stubFetch(() => responseOf(fixture('created_201')));
        const w = mountWidget({ locale: 'en' });
        w.type('It breaks', 'ali@acme.com');
        const file = choose(w, 'screen.png', ['png bytes']);

        await w.submit();

        const form = calls[0]?.form as FormData;
        expect(Object.keys(calls[0]?.init.headers as object).map((k) => k.toLowerCase())).not.toContain('content-type');
        expect([...form.keys()].sort()).toEqual(['file', 'report']);
        expect(calls[0]?.body).toMatchObject({ description: 'It breaks', contact_email: 'ali@acme.com' });
        expect((form.get('file') as File).name).toBe(file.name);
        expect((form.get('file') as File).size).toBe(file.size);
    });

    it('a repeat of the same report with the same file reuses the Idempotency-Key; another file does not', async () => {
        const { calls } = stubFetch(() => new Error('offline'));
        const w = mountWidget({ locale: 'en' });
        w.type('It breaks');
        choose(w, 'a.png', ['1']);

        await w.submit();
        await w.submit();
        choose(w, 'b.png', ['22']);
        await w.submit();

        const keys = calls.map((c) => (c.init.headers as Record<string, string>)['Idempotency-Key']);
        expect(keys[0]).toBe(keys[1]);
        expect(keys[2]).not.toBe(keys[0]);
    });

    it('keeps the file in memory only: nothing about it reaches any store, cookie or the locale key', async () => {
        stubFetch(() => responseOf(fixture('created_201')));
        const w = mountWidget({ locale: 'en' });
        w.type('It breaks');
        choose(w, 'secret-screen.png', ['bytes']);
        const cookie = vi.spyOn(document, 'cookie', 'set');

        await w.submit();

        expect(cookie).not.toHaveBeenCalled();
        expect(JSON.stringify({ ...window.localStorage })).not.toContain('secret-screen');
        expect(JSON.stringify({ ...window.sessionStorage })).not.toContain('secret-screen');
        expect(Object.keys(window.localStorage).filter((k) => k !== LOCALE_KEY)).toEqual([]);
    });
});

describe('a refusal of the file by the relay or the hub', () => {
    const CASES: [string, string][] = [
        ['attachment_scrub_failed', 'error.state.attachment.scrub_failed'],
        ['attachment_type_not_allowed', 'error.state.attachment.type'],
        ['attachment_too_large', 'error.state.attachment.size'],
        ['attachment_limit_exceeded', 'error.state.attachment.scrub_failed'],
        ['attachment_empty', 'error.state.attachment.empty'],
    ];

    for (const locale of ['en', 'ms'] as const) {
        for (const [code, key] of CASES) {
            it(`${code} shows its approved sentence in ${locale}, keeps what the reporter wrote and the file, and sends again on request`, async () => {
                let answers = 0;
                const { calls } = stubFetch(() => (answers++ === 0 ? refusal(code) : responseOf(fixture('created_201'))));
                const w = mountWidget({ locale });
                w.type('It breaks badly', 'ali@acme.com');
                choose(w, 'screen.png');

                await w.submit();

                expect(alertText(w)).toEqual([t(key as never, locale)]);
                expect(w.area().value).toBe('It breaks badly');
                expect(w.email().value).toBe('ali@acme.com');
                expect(w.root.querySelector('.filename')?.textContent).toBe('screen.png');
                expect(visibleStrings(w.root)).not.toContain(code);
                (w.root.getElementById('remove') as HTMLButtonElement).click();
                await w.submit();
                expect(calls).toHaveLength(2);
                expect(calls[1]?.form).toBeNull();
            });
        }
    }

    it('a 503 storage_unavailable is the generic failure sentence, never the code', async () => {
        stubFetch(() => new Response(JSON.stringify({ type: 'urn:agentdesk:ingest:attachment_storage_unavailable', status: 503, code: 'attachment_storage_unavailable' }), { status: 503 }));
        const w = mountWidget({ locale: 'en' });
        w.type('It breaks');
        choose(w, 'screen.png');

        await w.submit();

        expect(alertText(w)).toEqual([t('error.500.generic.client', 'en')]);
    });

    it('an unknown 422 code is not shown as a file sentence', async () => {
        stubFetch(() => refusal('something_else'));
        const w = mountWidget({ locale: 'en' });
        w.type('It breaks');
        choose(w, 'screen.png');

        await w.submit();

        expect(alertText(w)).toEqual([t('error.500.generic.client', 'en')]);
    });
});
