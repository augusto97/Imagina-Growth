/*
 * Los tokens de la marca del panel a partir de un color, en claro y en oscuro, con AA garantizado
 * (docs/diseno/rediseno-v4.md §10). Es el mismo cálculo que `App\Domain\Platform\Branding\BrandPalette` (PHP): el hub
 * lo usa para el HTML (sin parpadeo) y la SPA para la vista previa de Plataforma → Marca y para pintar el panel con el
 * color de una agencia con marca blanca al cambiar de espacio de trabajo. Los dos leen
 * `tests/fixtures/branding/palettes.json`: un cambio en uno sin el otro rompe las pruebas.
 *
 * Cada color es [L, C, H] en OKLCH, redondeado como va al CSS (L y C con tres decimales, H con uno) y medido ya
 * redondeado: lo que se prueba es lo que se pinta.
 */

export type Lch = [number, number, number];

export const BRAND_TOKENS = ['primary', 'primary-foreground', 'brand-2', 'brand-soft', 'brand-soft-foreground', 'ring'] as const;
export type BrandToken = (typeof BRAND_TOKENS)[number];
export type ThemeTokens = Record<BrandToken, Lch>;

export interface BrandPalette {
    light: ThemeTokens;
    dark: ThemeTokens;
    /** Si hubo que mover la luminosidad del color (o del acento) para que se lea. */
    adjusted: { primary: boolean; accent: boolean };
    /** El color como queda en el modo claro (lo que se muestra al avisar del ajuste). */
    swatches: { primary: string; accent: string | null };
}

export type BrandRadius = 'sharp' | 'soft' | 'round';

/** El color de fábrica (iris): con él no se inyectan colores y manda app.css. */
export const FACTORY_PRIMARY = '#6051D9';
export const RADII: Record<BrandRadius, string> = { sharp: '0.375rem', soft: '0.75rem', round: '1rem' };

/** AA (4,5:1) con margen para el redondeo, y 3:1 para el anillo del foco. */
export const TEXT_MIN = 4.6;
export const RING_MIN = 3.2;

/** Las superficies de app.css sobre las que la marca va como texto (las mismas de la clase PHP). */
export const SURFACES: { light: Lch[]; dark: Lch[] } = {
    light: [
        [1, 0, 0],
        [0.984, 0.003, 285],
        [0.957, 0.008, 285],
        [0.966, 0.005, 285],
        [0.955, 0.007, 285],
        [0.951, 0.007, 285],
    ],
    dark: [
        [0.205, 0.01, 285],
        [0.165, 0.008, 285],
        [0.232, 0.012, 285],
        [0.128, 0.008, 285],
        [0.24, 0.009, 285],
        [0.25, 0.01, 285],
        [0.26, 0.01, 285],
    ],
};
export const CARD: { light: Lch; dark: Lch } = { light: [1, 0, 0], dark: [0.205, 0.01, 285] };

export const HEX_COLOR = /^#[0-9a-f]{6}$/i;

export function derivePalette(primary: string, accent: string | null = null): BrandPalette {
    const [l, c, h] = hexToOklch(primary);
    const accentLch = accent !== null ? hexToOklch(accent) : null;
    const fgLight = point(0.99, Math.min(0.004, c), h);
    const fgDark = point(0.17, Math.min(0.03, c * 0.15), h);

    const softL = point(0.962, Math.min(0.024, c * 0.12), h);
    const [primaryL, movedPrimary] = readable([l, c, h], [...SURFACES.light, softL, fgLight], -1);
    const base2: Lch = accentLch ?? [primaryL[0] + 0.02, Math.min(primaryL[1] * 1.1, 0.3), h + 18];
    const [brand2L, movedAccent] = readable(base2, [...SURFACES.light, fgLight], -1);
    const [ringL] = readable([primaryL[0] + 0.03, primaryL[1] * 0.95, h], [CARD.light], -1, RING_MIN);
    const [softFgL] = readable([Math.min(0.45, primaryL[0] - 0.08), Math.min(primaryL[1] * 0.95, 0.19), h], [softL, CARD.light], -1);

    const softD = point(0.28, Math.min(0.055, c * 0.4), h);
    const [primaryD] = readable([Math.max(0.72, l), c * 0.68, h], [...SURFACES.dark, softD, fgDark], 1);
    const base2d: Lch =
        accentLch !== null ? [Math.max(0.72, accentLch[0]), accentLch[1] * 0.68, accentLch[2]] : [primaryD[0] - 0.01, Math.min(primaryD[1] * 1.1, 0.3), h + 23];
    const [brand2D] = readable(base2d, [...SURFACES.dark, fgDark], 1);
    const [ringD] = readable([primaryD[0] - 0.05, primaryD[1], h], [CARD.dark], 1, RING_MIN);
    const [softFgD] = readable([0.86, Math.min(0.08, c * 0.6), h], [softD, CARD.dark], 1);

    return {
        light: {
            primary: primaryL,
            'primary-foreground': foreground(primaryL, fgLight, fgDark),
            'brand-2': brand2L,
            'brand-soft': softL,
            'brand-soft-foreground': softFgL,
            ring: ringL,
        },
        dark: {
            primary: primaryD,
            'primary-foreground': foreground(primaryD, fgLight, fgDark),
            'brand-2': brand2D,
            'brand-soft': softD,
            'brand-soft-foreground': softFgD,
            ring: ringD,
        },
        adjusted: { primary: movedPrimary, accent: accentLch !== null && movedAccent },
        swatches: { primary: oklchToHex(...primaryL), accent: accentLch !== null ? oklchToHex(...brand2L) : null },
    };
}

/** Las variables de un tema como objeto de estilos (la vista previa las pone en línea). */
export function themeVars(tokens: ThemeTokens, radius?: BrandRadius): Record<string, string> {
    const out: Record<string, string> = {};
    for (const name of BRAND_TOKENS) out[`--${name}`] = formatOklch(tokens[name]);
    if (radius) out['--radius'] = RADII[radius];
    return out;
}

/** El bloque `<style id="igr-brand">` (igual al que arma el hub): `html:root` y `html.dark` ganan a app.css. */
export function brandCss(palette: Pick<BrandPalette, 'light' | 'dark'> | null, radius: BrandRadius = 'soft'): string {
    const radiusDecl = radius !== 'soft' ? `--radius:${RADII[radius]};` : '';
    if (palette === null) return radiusDecl === '' ? '' : `html:root{${radiusDecl}}`;
    const block = (tokens: ThemeTokens) => BRAND_TOKENS.map((name) => `--${name}:${formatOklch(tokens[name])};`).join('');
    return `html:root{${block(palette.light)}${radiusDecl}}html.dark{${block(palette.dark)}}`;
}

export function formatOklch([l, c, h]: Lch): string {
    return `oklch(${num(l, 3)} ${num(c, 3)} ${num(h, 1)})`;
}

function num(v: number, decimals: number): string {
    const s = v.toFixed(decimals).replace(/\.?0+$/, '');
    return s === '' || s === '-0' ? '0' : s;
}

function readable(color: Lch, against: Lch[], direction: 1 | -1, min = TEXT_MIN): [Lch, boolean] {
    let p = point(color[0], color[1], color[2]);
    let moved = false;
    for (let i = 0; i < 200 && minContrast(p, against) < min; i++) {
        const next = round(p[0] + 0.005 * direction, 3);
        if (next < 0 || next > 1) break;
        p = point(next, color[1], color[2]);
        moved = true;
    }
    return [p, moved];
}

function minContrast(p: Lch, against: Lch[]): number {
    let min = Infinity;
    for (const surface of against) min = Math.min(min, contrast(p, surface));
    return min;
}

function foreground(fill: Lch, light: Lch, dark: Lch): Lch {
    return contrast(light, fill) >= contrast(dark, fill) ? light : dark;
}

/** Redondeo por la representación decimal (como `round()` de PHP), no por el binario. */
function round(v: number, decimals: number): number {
    return Number(`${Math.round(Number(`${v}e${decimals}`))}e-${decimals}`);
}

/** Un punto redondeado como va al CSS, con el croma recortado a lo que cabe en sRGB. */
export function point(l: number, c: number, h: number): Lch {
    const L = round(Math.min(1, Math.max(0, l)), 3);
    const H = round((((h % 360) + 360) % 360), 1);
    let C = Math.max(0, c);
    if (!inGamut(L, C, H)) {
        let lo = 0;
        let hi = C;
        for (let i = 0; i < 24; i++) {
            const mid = (lo + hi) / 2;
            if (inGamut(L, mid, H)) lo = mid;
            else hi = mid;
        }
        C = lo;
    }
    return [L, Math.floor(C * 1000) / 1000, H];
}

export function hexToOklch(hex: string): Lch {
    const clean = hex.replace('#', '');
    const rgb = [0, 2, 4].map((i) => {
        const v = parseInt(clean.slice(i, i + 2), 16) / 255;
        return v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4;
    }) as [number, number, number];
    const [r, g, b] = rgb;
    const l = cbrt(0.4122214708 * r + 0.5363325363 * g + 0.0514459929 * b);
    const m = cbrt(0.2119034982 * r + 0.6806995451 * g + 0.1073969566 * b);
    const s = cbrt(0.0883024619 * r + 0.2817188376 * g + 0.6299787005 * b);
    const okL = 0.2104542553 * l + 0.793617785 * m - 0.0040720468 * s;
    const okA = 1.9779984951 * l - 2.428592205 * m + 0.4505937099 * s;
    const okB = 0.0259040371 * l + 0.7827717662 * m - 0.808675766 * s;
    const chroma = Math.sqrt(okA * okA + okB * okB);
    const hue = chroma < 0.0001 ? 0 : ((Math.atan2(okB, okA) / Math.PI) * 180 + 360) % 360;
    return [okL, chroma < 0.0001 ? 0 : chroma, hue];
}

export function oklchToHex(l: number, c: number, h: number): string {
    return (
        '#' +
        linear(l, c, h)
            .map((x) => {
                const lin = Math.min(1, Math.max(0, x));
                const v = lin <= 0.0031308 ? 12.92 * lin : 1.055 * lin ** (1 / 2.4) - 0.055;
                return Math.round(Math.min(1, Math.max(0, v)) * 255)
                    .toString(16)
                    .padStart(2, '0');
            })
            .join('')
    ).toUpperCase();
}

export function luminance(p: Lch): number {
    const [r, g, b] = linear(p[0], p[1], p[2]).map((x) => Math.min(1, Math.max(0, x))) as [number, number, number];
    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

export function contrast(x: Lch, y: Lch): number {
    const a = luminance(x);
    const b = luminance(y);
    return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
}

function linear(l: number, c: number, h: number): [number, number, number] {
    const rad = (h / 180) * Math.PI;
    const a = c * Math.cos(rad);
    const b = c * Math.sin(rad);
    const l3 = (l + 0.3963377774 * a + 0.2158037573 * b) ** 3;
    const m3 = (l - 0.1055613458 * a - 0.0638541728 * b) ** 3;
    const s3 = (l - 0.0894841775 * a - 1.291485548 * b) ** 3;
    return [
        4.0767416621 * l3 - 3.3077115913 * m3 + 0.2309699292 * s3,
        -1.2684380046 * l3 + 2.6097574011 * m3 - 0.3413193965 * s3,
        -0.0041960863 * l3 - 0.7034186147 * m3 + 1.707614701 * s3,
    ];
}

function inGamut(l: number, c: number, h: number): boolean {
    return linear(l, c, h).every((x) => x >= -0.0001 && x <= 1.0001);
}

function cbrt(x: number): number {
    return x < 0 ? -((-x) ** (1 / 3)) : x ** (1 / 3);
}
