// @vitest-environment node
import { readFileSync } from 'node:fs';
import { gzipSync } from 'node:zlib';
import { build } from 'vite';
import { describe, expect, it } from 'vitest';

const DIST = `${process.cwd()}/packages/sensor/resources/dist/agentdesk-widget.js`;
const committed = (): string => readFileSync(DIST, 'utf8');

async function rebuilt(): Promise<string> {
    const out = await build({ configFile: `${process.cwd()}/vite.widget.config.ts`, logLevel: 'silent', build: { write: false } });
    const outputs = Array.isArray(out) ? out : [out];
    const chunks = outputs.flatMap((o) => ('output' in o ? o.output : [])).filter((c) => c.type === 'chunk');
    expect(chunks).toHaveLength(1);

    return (chunks[0] as unknown as { code: string }).code;
}

describe('the committed bundle (packages/sensor/resources/dist/agentdesk-widget.js)', () => {
    it('is under 40 KB gzipped (DEC-P5-47)', () => {
        const gz = gzipSync(committed()).length;

        expect(gz).toBeLessThan(40 * 1024);
        expect(gz).toBeGreaterThan(1024); // not an empty file
    });

    it('is what the sources build to, byte for byte, and the build is deterministic (a stale dist is red)', async () => {
        const first = await rebuilt();
        const second = await rebuilt();

        expect(second).toBe(first);
        expect(committed()).toBe(first);
    }, 60_000);

    it('makes no third-party request and holds no hub URL, key or credential', () => {
        const code = committed();

        expect(code).not.toMatch(/https?:\/\//);
        expect(code).not.toMatch(/fonts\.googleapis|fonts\.gstatic|cdn\./);
        expect(code).not.toMatch(/\/ingest\/|adk_|Authorization|Bearer|api_key/i);
        expect(code).not.toMatch(/\beval\s*\(|new Function|importScripts|XMLHttpRequest|sendBeacon|WebSocket|EventSource/);
        expect(code.match(/fetch\(/g)).toHaveLength(1);
    });

    it('uses no client store but the locale key: no IndexedDB, Cache API, service worker, session storage or cookie', () => {
        const code = committed();

        expect(code).not.toMatch(/indexedDB|caches\b|serviceWorker|sessionStorage|document\.cookie/);
        expect(code.match(/localStorage/g)?.length).toBeLessThanOrEqual(3);
        expect(code).toContain('agentdesk.widget.locale');
    });

    it('registers one global and is an IIFE', () => {
        const code = committed();

        expect(code).toMatch(/AgentDeskWidget/);
        expect(code.trimStart().startsWith('(function')).toBe(true);
    });
});
