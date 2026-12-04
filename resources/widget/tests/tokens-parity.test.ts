// @vitest-environment node
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { STYLE } from '../src/style';

/** The widget carries its own copy of the shared tokens (it runs in a client's page, in a Shadow DOM, with no stylesheet to import). This holds the copy to resources/css/tokens.css. */
const TOKENS_CSS = readFileSync(`${process.cwd()}/resources/css/tokens.css`, 'utf8');

/** `--color-name: #value;` of tokens.css, as name => value. */
export function sharedTokens(css: string): Map<string, string> {
    return new Map([...css.matchAll(/--color-([a-z0-9-]+):\s*(#[0-9a-fA-F]{3,8})\s*;/g)].map((m) => [m[1] as string, (m[2] as string).toLowerCase()]));
}

/** `--name:#value` custom properties declared on the widget's :host, as name => value. */
export function widgetTokens(style: string): Map<string, string> {
    const host = /:host\{([^}]*)\}/.exec(style)?.[1] ?? '';

    return new Map([...host.matchAll(/--([a-z0-9-]+):\s*(#[0-9a-fA-F]{3,8})\b/g)].map((m) => [m[1] as string, (m[2] as string).toLowerCase()]));
}

/** @returns one line per widget colour token that tokens.css does not declare, or declares with a different value */
export function drift(shared: Map<string, string>, widget: Map<string, string>): string[] {
    return [...widget].flatMap(([name, value]) => {
        const want = shared.get(name);

        return want === value ? [] : [`--${name}: widget ${value}, tokens.css ${want ?? 'undeclared'}`];
    });
}

describe('widget style.ts colour tokens vs resources/css/tokens.css', () => {
    it('reads a non-trivial set of tokens from both files', () => {
        expect(sharedTokens(TOKENS_CSS).size).toBeGreaterThan(20);
        expect(widgetTokens(STYLE).size).toBeGreaterThan(10);
    });

    it('every colour token the widget declares has the value tokens.css gives it', () => {
        expect(drift(sharedTokens(TOKENS_CSS), widgetTokens(STYLE))).toEqual([]);
    });

    it('names a drifted value and an undeclared token (planted)', () => {
        const shared = sharedTokens(TOKENS_CSS);

        expect(drift(shared, widgetTokens(STYLE.replace('--accent:#2f6bff', '--accent:#4f46e5')))).toEqual([`--accent: widget #4f46e5, tokens.css ${shared.get('accent')}`]);
        expect(drift(shared, widgetTokens(STYLE.replace('--accent-text:', '--accent-txt:')))).toEqual([`--accent-txt: widget ${shared.get('accent-text')}, tokens.css undeclared`]);
    });
});
