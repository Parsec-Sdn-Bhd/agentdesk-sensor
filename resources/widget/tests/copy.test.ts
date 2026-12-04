import { describe, expect, it } from 'vitest';
import { COPY } from '../src/copy';
import { contentCopy } from './support';

/** An independent parse of the document (the generator's is not trusted by its own test): the widget's strings ARE CONTENT_COPY's, EN and BM, byte for byte. */
function rows(): Map<string, { en: string; ms?: string }> {
    const out = new Map<string, { en: string; ms?: string }>();
    const cells = (line: string): string[] => line.slice(2, -2).split(/(?<!\\) \| /).map((c) => c.split('\\|').join('|'));
    for (const line of contentCopy().split('\n')) {
        const keyed = /^\| `((?:widget\.w_report|error\.429\.widget|error\.500\.generic|error\.state\.attachment)[a-z_.0-9]*)` \| /.exec(line);
        if (keyed) {
            const c = cells(line);
            if (c.length === 4 && /^(draft|\*\*needs native review\*\*)$/.test(c[3] ?? '')) {
                out.set(keyed[1] as string, { en: c[1] as string, ms: c[2] as string });
            }
        }
        const help = /^\| (help\.(?:widget\.[a-z_]+|attachments\.widget)) \| /.exec(line);
        if (help) {
            out.set(help[1] as string, { en: cells(line)[3] as string });
        }
    }

    return out;
}

describe('the widget copy is CONTENT_COPY.md, byte for byte', () => {
    it('holds exactly the keys the widget renders, each equal to the document in both languages', () => {
        const document = rows();
        // CR-S9-COPY authored eight more `widget.w_report.*` form strings (labels, placeholders, the optional marker, the screenshot and language controls, "Reference copied").
        // The widget does not render them yet, so they are in the document and NOT in the catalogue: named here, each one required to be in the document, so a renamed or
        // removed one still fails and a rendered one must leave this list when it enters COPY.
        const authoredNotRendered = [
            'widget.w_report.field.description.label', 'widget.w_report.field.description.placeholder', 
            'widget.w_report.field.email.label', 'widget.w_report.field.email.placeholder', 'widget.w_report.field.optional',
            'widget.w_report.action.language', 'widget.w_report.state.copied', 'widget.w_report.note.auto_context',
            // The count refusal ("Maximum 20 files per ticket") cannot happen from the widget (one file per report) and would be false there: it is never rendered.
            'error.state.attachment.count',
        ];

        expect(authoredNotRendered.filter((key) => !document.has(key))).toEqual([]);
        expect(authoredNotRendered.filter((key) => key in COPY)).toEqual([]);
        expect(Object.keys(COPY).sort()).toEqual([...document.keys()].filter((key) => !authoredNotRendered.includes(key)).sort());
        expect(Object.keys(COPY)).toHaveLength(21);
        expect(Object.keys(COPY)).not.toContain('error.state.attachment.count');
        for (const [key, value] of Object.entries(COPY)) {
            expect(value, key).toEqual(document.get(key));
        }
    });

    it('has a BM string for every key but the three help rows, which the document gives in English only', () => {
        const withoutBm = Object.entries(COPY).filter(([, v]) => !('ms' in v)).map(([k]) => k);

        expect(withoutBm.sort()).toEqual(['help.attachments.widget', 'help.widget.after_submit', 'help.widget.no_account']);
    });

    it('parity gate: every BM string differs from its English; the only keys without one are the rows the document gives no BM column', () => {
        const document = rows();
        const english = Object.entries(COPY).filter(([, v]) => 'ms' in v && (v.ms as string) === (v.en as string)).map(([k]) => k);
        const noBmInDocument = [...document.entries()].filter(([, v]) => v.ms === undefined).map(([k]) => k).sort();

        expect(english).toEqual([]);
        expect(Object.entries(COPY).filter(([, v]) => !('ms' in v)).map(([k]) => k).sort()).toEqual(noBmInDocument);
        expect(noBmInDocument).toEqual(['help.attachments.widget', 'help.widget.after_submit', 'help.widget.no_account']);
    });

    it('never carries an internal.* key (DO-54) and renders the reference through one placeholder, untranslated', () => {
        expect(Object.keys(COPY).filter((k) => k.startsWith('internal.'))).toEqual([]);
        expect(COPY['widget.w_report.state.submitted'].en).toContain('{ticket_ref}');
        expect(COPY['widget.w_report.state.submitted'].ms).toContain('{ticket_ref}');
    });

    it('keeps the BM exactly as written: the BM validation line is the key\'s, not hi-fi 07\'s', () => {
        expect(COPY['widget.w_report.state.validation'].ms).toBe('Sila terangkan masalah yang berlaku');
        expect(COPY['widget.w_report.state.validation'].ms).not.toBe('Sila terangkan apa yang tidak berfungsi.');
    });
});
