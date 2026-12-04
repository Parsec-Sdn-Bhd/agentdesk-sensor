const BROWSERS: ReadonlyArray<readonly [string, RegExp]> = [
    ['Edge', /\bEdg(?:e|A|iOS)?\/(\d+)/],
    ['Opera', /\bOPR\/(\d+)/],
    ['Chrome', /\b(?:Chrome|CriOS)\/(\d+)/],
    ['Firefox', /\b(?:Firefox|FxiOS)\/(\d+)/],
    ['Safari', /\bVersion\/(\d+)[^]*\bSafari\//],
];

/** "Chrome 126": the browser's name and major version, from the user agent; null when it is none we recognise (the hub field is optional). */
export function browserName(userAgent: string): string | null {
    for (const [name, pattern] of BROWSERS) {
        const major = pattern.exec(userAgent)?.[1];
        if (major !== undefined) {
            return `${name} ${major}`;
        }
    }

    return null;
}
