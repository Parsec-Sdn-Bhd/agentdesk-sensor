import type { Locale } from './copy';

/**
 * The widget's ONLY storage write (AD-INT-01-T05: the only persisted client-side values are `client_system_id` and `locale`): the reporter's chosen
 * language, `en` or `ms`, under one key. `client_system_id` comes from the host's init and is never stored. Storage may be absent or blocked: every call is guarded.
 */
export const LOCALE_KEY = 'agentdesk.widget.locale';

/** The one test of a language, for every source (the persisted choice, the host's option, the configuration): only `en` and `ms` count, anything else is no value. */
export function asLocale(value: unknown): Locale | null {
    return value === 'en' || value === 'ms' ? value : null;
}

export function readLocale(): Locale | null {
    try {
        return asLocale(window.localStorage.getItem(LOCALE_KEY));
    } catch {
        return null;
    }
}

export function writeLocale(locale: Locale): void {
    try {
        window.localStorage.setItem(LOCALE_KEY, locale);
    } catch {
        // blocked storage: the choice lasts for this session's display only
    }
}
