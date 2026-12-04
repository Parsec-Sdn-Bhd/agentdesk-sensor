import { DEFAULT_TIMEOUT_MS, FILE_ACCEPT, FILE_EXTENSIONS, FILE_MAX_BYTES, extensionOf, fetchConfig, hasVisibleCharacter, send, uuid, type FileRefusal, type Outcome, type ReportInput } from './api';
import { COPY, type CopyKey, type Locale } from './copy';
import { asLocale, readLocale, writeLocale } from './storage';
import { STYLE } from './style';

export interface WidgetOptions {
    /** The client application's own same-origin route that relays the report to the hub (the sensor package owns it). Required: there is no default. */
    endpoint: string;
    /** This system's id, from the host's configuration (never stored by the widget). */
    clientSystemId?: string;
    /** The host application's configured language: the initial one when the reporter has chosen none. */
    locale?: Locale;
    /** The host application's release, attached silently. */
    release?: string;
    /**
     * A same-origin URL that relays the hub's `GET /ingest/v{n}/config` (the sensor package owns it). Optional: with it, the client's configured language and its `widget_enabled`
     * flag are read before the panel renders. Precedence of the language: the reporter's persisted choice, the host's `locale`, this configuration's, then English.
     */
    configEndpoint?: string;
    /** Milliseconds before the report or the configuration request is given up on (the reporter sees the honest "could not capture" line); defaults to 10 000. */
    timeoutMs?: number;
    /** Where the panel is rendered; the host's own report affordance decides when. Defaults to the end of <body>. */
    target?: HTMLElement;
}

export interface WidgetHandle {
    readonly element: HTMLElement;
    /** Resolves once the panel has rendered (at once without a `configEndpoint`) or has been withheld because the widget is disabled. */
    readonly ready: Promise<void>;
    /** True when the configuration said `widget_enabled: false`: nothing is rendered. */
    readonly disabled: boolean;
    destroy(): void;
}

type Phase = 'idle' | 'validation' | 'submitting' | 'file_refused' | 'rate_limited' | 'server_error' | 'degraded' | 'buffered' | 'submitted';

interface State {
    locale: Locale;
    chosen: boolean;
    description: string;
    email: string;
    phase: Phase;
    reference: string | null;
    /** The one file the reporter chose (G1, option A): held in memory only, never stored. */
    file: File | null;
    /** The sentence for a file that was refused here or by the relay; the file is kept for the reporter to remove (B-15 retains everything else). */
    fileProblem: CopyKey | null;
}

/** The approved sentence of each refusal of the file (CONTENT_COPY 9.4.2; an empty file has its own sentence since CR-S14-COPY). */
const FILE_SENTENCE: Record<FileRefusal, CopyKey> = {
    attachment_scrub_failed: 'error.state.attachment.scrub_failed',
    attachment_type_not_allowed: 'error.state.attachment.type',
    attachment_too_large: 'error.state.attachment.size',
    // One file per report, so a count refusal cannot happen here, and "Maximum 20 files per ticket" would be false if it did: it shows the scrub failure's sentence.
    attachment_limit_exceeded: 'error.state.attachment.scrub_failed',
    attachment_empty: 'error.state.attachment.empty',
};

const REF = '{ticket_ref}';
const reportedMissing = new Set<string>();

type Child = Node | string | null;

function h<K extends keyof HTMLElementTagNameMap>(tag: K, props: Record<string, string | boolean | number | undefined> = {}, ...children: Child[]): HTMLElementTagNameMap[K] {
    const el = document.createElement(tag);
    for (const [name, value] of Object.entries(props)) {
        if (value === undefined || value === false) {
            continue;
        }
        el.setAttribute(name, value === true ? '' : String(value));
    }
    for (const child of children) {
        if (child !== null) {
            el.append(child);
        }
    }

    return el;
}

/** A string by key in the reporter's language; a BM gap renders English (per key, 9.2.5) and is reported once to the console, never silently. */
export function text(key: CopyKey, locale: Locale): string {
    const entry: { en: string; ms?: string } = COPY[key];
    const value = locale === 'ms' ? entry.ms : entry.en;
    if (value !== undefined) {
        return value;
    }
    const id = `${locale}|${key}`;
    if (!reportedMissing.has(id)) {
        reportedMissing.add(id);
        console.warn('agentdesk.widget.missing_key', { locale, string_key: key });
    }

    return entry.en;
}

export function mount(options: WidgetOptions): WidgetHandle {
    const host = h('div', { 'data-agentdesk-widget': true });
    const root = host.attachShadow({ mode: 'open' });
    (options.target ?? document.body).append(host);

    const stored = readLocale();
    const hostLocale = asLocale(options.locale);
    const state: State = { locale: stored ?? hostLocale ?? 'en', chosen: stored !== null, description: '', email: '', phase: 'idle', reference: null, file: null, fileProblem: null };
    /** The key of the last attempt that did not end in a stored report, and the report the reporter WROTE (description and contact email): a retry of that report reuses the key, an edited one does not. The language and the route are not the report. */
    let attempt: { key: string | null; signature: string } | null = null;
    let focus: 'description' | 'reference' | 'message' | 'toggle' | 'file' | 'remove' | null = null;
    let disabled = false;
    const timeoutMs = options.timeoutMs ?? DEFAULT_TIMEOUT_MS;

    const input = (): ReportInput => ({
        description: state.description,
        contactEmail: state.email,
        locale: state.chosen ? state.locale : null,
        clientSystemId: options.clientSystemId ?? null,
        release: options.release ?? null,
        file: state.file,
    });

    function t(key: CopyKey): string {
        return text(key, state.locale);
    }

    function header(): HTMLElement {
        const pick = (locale: Locale, label: string): HTMLButtonElement => {
            const button = h('button', { type: 'button', 'aria-pressed': String(state.locale === locale) }, label);
            button.addEventListener('click', () => {
                state.locale = locale;
                state.chosen = true;
                writeLocale(locale);
                focus = 'toggle';
                render();
            });

            return button;
        };

        return h('div', { class: 'top' }, h('div', { class: 'mark', 'aria-hidden': 'true' }), h('div', { class: 'title' }, t('widget.w_report.region.panel')), h('div', { class: 'lang' }, pick('en', 'EN'), pick('ms', 'BM')));
    }

    /** The one file control: choose, see the name, remove. Nothing is read from the file here; the relay strips or scrubs it before it leaves the client's system. */
    function fileControl(): HTMLElement {
        const chooser = h('input', { type: 'file', id: 'file', accept: FILE_ACCEPT.map((e) => `.${e}`).join(','), 'aria-describedby': 'file-hint' });
        chooser.addEventListener('change', () => {
            const chosen = chooser.files?.item(0) ?? null;
            if (chosen === null) {
                return;
            }
            state.file = null;
            const extension = extensionOf(chosen.name);
            if (extension === null || !(FILE_EXTENSIONS as readonly string[]).includes(extension)) {
                state.fileProblem = FILE_SENTENCE.attachment_type_not_allowed;
            } else if (chosen.size > FILE_MAX_BYTES) {
                state.fileProblem = FILE_SENTENCE.attachment_too_large;
            } else if (chosen.size === 0) {
                state.fileProblem = FILE_SENTENCE.attachment_empty;
            } else {
                state.file = chosen;
                state.fileProblem = null;
            }
            if (state.phase === 'file_refused') {
                state.phase = 'idle';
            }
            focus = state.file === null ? 'file' : 'remove';
            render();
        });
        const children: Child[] = [h('label', { class: 'filelabel', for: 'file' }, t('widget.w_report.action.add_screenshot')), chooser, h('div', { class: 'hint', id: 'file-hint' }, t('help.attachments.widget'))];
        const file = state.file;
        if (file !== null) {
            const remove = h('button', { class: 'remove', type: 'button', id: 'remove' }, t('widget.w_report.action.remove_screenshot'));
            remove.addEventListener('click', () => {
                state.file = null;
                state.fileProblem = null;
                if (state.phase === 'file_refused') {
                    state.phase = 'idle';
                }
                focus = 'file';
                render();
            });
            children.push(h('div', { class: 'chosen' }, h('span', { class: 'filename' }, file.name), remove), h('div', { class: 'sr', role: 'status', 'aria-live': 'polite' }, t('widget.w_report.state.screenshot_added')));
        }
        if (state.fileProblem !== null) {
            children.push(h('div', { class: 'err block', role: 'alert' }, t(state.fileProblem)));
        }

        return h('div', { class: 'file' }, ...children);
    }

    function form(): HTMLElement {
        const guide = h('div', { class: 'guide', id: 'guide' }, t('widget.w_report.state.default'));
        const area = h('textarea', { 'aria-labelledby': 'guide', maxlength: 5000, 'aria-invalid': state.phase === 'validation' ? 'true' : undefined, 'aria-describedby': state.phase === 'validation' ? 'problem' : undefined });
        area.value = state.description;
        area.addEventListener('input', () => {
            state.description = area.value;
        });
        const hint = h('div', { class: 'hint', id: 'email-hint' }, t('help.widget.no_account'));
        const email = h('input', { type: 'email', maxlength: 255, autocomplete: 'email', 'aria-labelledby': 'email-hint' });
        email.value = state.email;
        email.addEventListener('input', () => {
            state.email = email.value;
        });
        const busy = state.phase === 'submitting';
        const sendButton = h('button', { class: 'send', type: 'submit', disabled: busy }, t('widget.w_report.action.submit'));
        const problem = problemKey();
        const children: Child[] = [guide, area];
        if (state.phase === 'validation') {
            children.push(h('div', { class: 'err', id: 'problem', role: 'alert' }, t('widget.w_report.state.validation')));
        }
        children.push(email, hint, fileControl());
        if (busy) {
            children.push(h('div', { class: 'busy', role: 'status', 'aria-live': 'polite' }, t('widget.w_report.state.submitting')));
        } else if (problem !== null) {
            children.push(h('div', { class: 'err block', role: 'alert' }, t(problem)));
        }
        children.push(sendButton);
        const el = h('form', { class: 'body', novalidate: true }, ...children);
        el.addEventListener('submit', (event) => {
            event.preventDefault();
            void submit();
        });

        return el;
    }

    function problemKey(): CopyKey | null {
        switch (state.phase) {
            case 'rate_limited':
                return 'error.429.widget.rate_limited';
            case 'server_error':
                return 'error.500.generic.client';
            case 'degraded':
                return 'widget.w_report.region.degraded_ack';
            default:
                return null;
        }
    }

    function done(): HTMLElement {
        const buffered = state.phase === 'buffered';
        const tail = h('div', { class: 'hint' }, t('help.widget.after_submit'));
        if (buffered) {
            return h('div', { class: 'ok warn', role: 'status', 'aria-live': 'polite' }, h('div', { class: 'okmark', 'aria-hidden': 'true' }), h('div', { class: 'msg', id: 'message', tabindex: -1 }, t('widget.w_report.state.hub_unreachable')));
        }
        const reference = state.reference ?? '';
        const [before = '', after = ''] = t('widget.w_report.state.submitted').split(REF);
        const ref = h('span', { class: 'ref', id: 'reference', tabindex: -1 }, reference);
        const copy = h('button', { class: 'copy', type: 'button' }, t('widget.w_report.region.confirmation'));
        copy.addEventListener('click', () => void copyReference(ref, reference));

        return h('div', { class: 'ok', role: 'status', 'aria-live': 'polite' }, h('div', { class: 'okmark', 'aria-hidden': 'true' }), h('div', { class: 'msg' }, before, ref, after), h('div', { class: 'refbox' }, copy), tail);
    }

    function render(): void {
        const finished = state.phase === 'submitted' || state.phase === 'buffered';
        const panel = h('div', { class: 'panel', lang: state.locale }, header(), finished ? done() : form());
        root.replaceChildren(h('style', {}, STYLE), panel);
        if (focus === 'description') {
            root.querySelector('textarea')?.focus();
        } else if (focus === 'reference') {
            root.getElementById('reference')?.focus();
        } else if (focus === 'message') {
            root.getElementById('message')?.focus();
        } else if (focus === 'file') {
            root.getElementById('file')?.focus();
        } else if (focus === 'remove') {
            root.getElementById('remove')?.focus();
        } else if (focus === 'toggle') {
            root.querySelector<HTMLElement>('.lang button[aria-pressed=true]')?.focus();
        }
        focus = null;
    }

    async function copyReference(ref: HTMLElement, reference: string): Promise<void> {
        try {
            await navigator.clipboard.writeText(reference);

            return;
        } catch {
            // no clipboard permission or API: select the reference so the reporter can copy it by hand
        }
        const selection = window.getSelection();
        const range = document.createRange();
        range.selectNodeContents(ref);
        selection?.removeAllRanges();
        selection?.addRange(range);
    }

    async function submit(): Promise<void> {
        if (state.phase === 'submitting') {
            return;
        }
        if (!hasVisibleCharacter(state.description)) {
            state.phase = 'validation';
            focus = 'description';
            render();

            return;
        }
        try {
            const signature = JSON.stringify([state.description, state.email.trim(), state.file === null ? null : [state.file.name, state.file.size, state.file.lastModified]]);
            if (attempt === null || attempt.signature !== signature) {
                attempt = { key: uuid(), signature };
            }
            state.phase = 'submitting';
            state.fileProblem = null;
            render();
            const outcome: Outcome = await send(options.endpoint, input(), attempt.key, timeoutMs);
            switch (outcome.kind) {
                case 'submitted':
                    state.phase = 'submitted';
                    state.reference = outcome.reference;
                    attempt = null;
                    focus = 'reference';
                    break;
                case 'buffered':
                    state.phase = 'buffered';
                    attempt = null;
                    focus = 'message';
                    break;
                case 'validation':
                    state.phase = 'validation';
                    focus = 'description';
                    break;
                case 'file_refused':
                    state.phase = 'file_refused';
                    state.fileProblem = FILE_SENTENCE[outcome.code];
                    focus = 'file';
                    break;
                default:
                    state.phase = outcome.kind;
            }
        } catch {
            // Nothing the widget does may throw into the host page: an unexpected failure ends in the honest "could not capture" line.
            state.phase = 'degraded';
        }
        render();
    }

    // Without a `configEndpoint` nothing is awaited, so the panel is on screen when mount() returns.
    const ready = (async (): Promise<void> => {
        try {
            if (options.configEndpoint !== undefined) {
                const config = await fetchConfig(options.configEndpoint, timeoutMs);
                if (config !== null && !config.widgetEnabled) {
                    disabled = true;

                    return;
                }
                if (stored === null && hostLocale === null && config !== null) {
                    state.locale = config.locale;
                }
            }
            render();
        } catch {
            // Nothing in the startup path may throw into the host page or reject `ready`: an unexpected failure ends in the form in the fallback language. (A disabled widget returns before anything can fail.)
            try {
                render();
            } catch {
                // the form could not be drawn at all: the host page is unaffected
            }
        }
    })();

    return { element: host, ready, get disabled() { return disabled; }, destroy: () => host.remove() };
}
