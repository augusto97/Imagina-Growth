import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';

/**
 * Sistema de diseño v5 (docs/diseno/rediseno-v5.md): el contraste de los tokens de app.css se mide aquí, en claro y en
 * oscuro, para que un cambio de color que rompa la lectura no llegue a la app. oklch → sRGB lineal → luminancia WCAG.
 */
type Lch = [number, number, number];
type Rgb = [number, number, number];

const css = readFileSync(resolve(__dirname, '../../css/app.css'), 'utf8');

/** El cuerpo de una regla de app.css, desde su encabezado hasta su llave de cierre. */
function body(header: string, close = '\n}'): string {
    const start = css.indexOf(header);
    if (start < 0) throw new Error(`falta ${header} en app.css`);
    return css.slice(start, css.indexOf(close, start));
}

function tokensIn(text: string): Record<string, Lch> {
    const out: Record<string, Lch> = {};
    for (const m of text.matchAll(/--([a-z0-9-]+):\s*oklch\(([\d.]+) ([\d.]+) ([\d.]+)\);/g)) out[m[1] ?? ''] = [Number(m[2]), Number(m[3]), Number(m[4])];
    return out;
}

function rgb([l, c, h]: Lch): Rgb {
    const a = c * Math.cos((h * Math.PI) / 180);
    const b = c * Math.sin((h * Math.PI) / 180);
    const l3 = (l + 0.3963377774 * a + 0.2158037573 * b) ** 3;
    const m3 = (l - 0.1055613458 * a - 0.0638541728 * b) ** 3;
    const s3 = (l - 0.0894841775 * a - 1.291485548 * b) ** 3;
    const clamp = (v: number) => Math.min(1, Math.max(0, v));
    return [
        clamp(4.0767416621 * l3 - 3.3077115913 * m3 + 0.2309699292 * s3),
        clamp(-1.2684380046 * l3 + 2.6097574011 * m3 - 0.3413193965 * s3),
        clamp(-0.0041960863 * l3 - 0.7034186147 * m3 + 1.707614701 * s3),
    ];
}

const decode = (v: number) => (v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4);
const encode = (v: number) => (v <= 0.0031308 ? 12.92 * v : 1.055 * v ** (1 / 2.4) - 0.055);
const hex = (value: string): Rgb => [1, 3, 5].map((i) => decode(parseInt(value.slice(i, i + 2), 16) / 255)) as Rgb;
/** Un color con transparencia encima de otro, como lo pinta el navegador (en sRGB). */
const over = (top: Rgb, alpha: number, under: Rgb): Rgb => top.map((v, i) => decode(encode(v) * alpha + encode(under[i] ?? 0) * (1 - alpha))) as Rgb;
/** `color-mix(in oklch, a p%, b)`: el tono va por el arco corto. */
function mix(a: Lch, b: Lch, p: number): Lch {
    const turn = ((b[2] - a[2] + 540) % 360) - 180;
    return [a[0] * p + b[0] * (1 - p), a[1] * p + b[1] * (1 - p), (a[2] + turn * (1 - p) + 360) % 360];
}

const luminance = ([r, g, b]: Rgb) => 0.2126 * r + 0.7152 * g + 0.0722 * b;
function ratio(x: Rgb, y: Rgb): number {
    const [lx, ly] = [luminance(x), luminance(y)];
    return (Math.max(lx, ly) + 0.05) / (Math.min(lx, ly) + 0.05);
}
const contrast = (x: Lch, y: Lch) => ratio(rgb(x), rgb(y));

const THEMES = { claro: tokensIn(body('\n:root')), oscuro: tokensIn(body('\n.dark')) };

/** El token del tema o la prueba falla con su nombre (no se mide contra un valor que no existe). */
function tok(theme: Record<string, Lch>, name: string): Lch {
    const value = theme[name];
    if (!value) throw new Error(`falta --${name} en app.css`);
    return value;
}

/** Los estados y lo que hace la IA: cada uno con su texto, su fondo (`-soft`), su línea (`-line`) y su ícono (`-icon`). */
const FAMILIES = ['success', 'warning', 'destructive', 'info', 'ai'];

/** Texto sobre su superficie: AA (4,5:1). */
const TEXT: [string, string][] = [
    ['foreground', 'background'],
    ['foreground', 'card'],
    ['foreground', 'sidebar'],
    ['foreground', 'muted'],
    ['foreground', 'brand-soft'],
    ['muted-foreground', 'background'],
    ['muted-foreground', 'card'],
    ['muted-foreground', 'muted'],
    ['muted-foreground', 'sidebar'],
    ['muted-foreground', 'brand-soft'],
    ['popover-foreground', 'popover'],
    ['muted-foreground', 'popover'],
    ['primary-foreground', 'primary'],
    ['primary', 'card'],
    ['primary', 'background'],
    ['brand-soft-foreground', 'brand-soft'],
    ['secondary-foreground', 'secondary'],
    ['attention-foreground', 'attention'],
    // Lo que se busca en el chat (0.88.0): con su propio fondo y su propio texto, sobre cualquier burbuja.
    ['mark-foreground', 'mark'],
    ['mark-foreground', 'mark-strong'],
    ...FAMILIES.flatMap((f): [string, string][] => [
        [f, 'card'],
        [f, 'background'],
        [f, `${f}-soft`],
        ['foreground', `${f}-soft`],
        ['muted-foreground', `${f}-soft`],
        [`${f}-foreground`, f],
    ]),
];

/** Dibujo (íconos, puntos y barras) sobre su superficie: 3:1. */
const DRAWN: [string, string][] = FAMILIES.flatMap((f): [string, string][] => [
    [`${f}-icon`, 'card'],
    [`${f}-icon`, `${f}-soft`],
]);

const PALETTES = (JSON.parse(readFileSync(resolve(__dirname, '../../../tests/fixtures/branding/palettes.json'), 'utf8')) as {
    cases: { primary: string; light: Record<string, Lch>; dark: Record<string, Lch> }[];
}).cases;

describe('tokens v5', () => {
    for (const [name, t] of Object.entries(THEMES)) {
        it(`en ${name}, todo texto se lee con AA sobre su superficie`, () => {
            for (const [fg, bg] of TEXT) expect(contrast(tok(t, fg), tok(t, bg)), `${fg} sobre ${bg}`).toBeGreaterThanOrEqual(4.5);
        });

        it(`en ${name}, los íconos de estado y de la IA se distinguen (3:1)`, () => {
            for (const [fg, bg] of DRAWN) expect(contrast(tok(t, fg), tok(t, bg)), `${fg} sobre ${bg}`).toBeGreaterThanOrEqual(3);
        });

        it(`en ${name}, el borde del campo en hover y el anillo del foco se ven (3:1); en reposo es suave a propósito`, () => {
            const card = tok(t, 'card');
            expect(contrast(tok(t, 'input-strong'), card)).toBeGreaterThanOrEqual(3);
            expect(contrast(tok(t, 'ring'), card)).toBeGreaterThanOrEqual(3);
            // El borde en reposo se distingue de la tarjeta, pero no grita: entre 1,6:1 y 3:1.
            const rest = contrast(tok(t, 'input'), card);
            expect(rest).toBeGreaterThanOrEqual(1.6);
            expect(rest).toBeLessThan(3);
        });

        it(`en ${name}, la hora y el autor de un mensaje se leen en todos los colores de burbuja, con cualquier marca`, () => {
            const muted = tok(t, 'muted-foreground');
            const dark = name === 'oscuro';
            for (const color of ['green', 'blue']) {
                const rule = body(dark ? `\n.dark .igr-bubble-${color} {` : `\n.igr-bubble-${color} {`);
                const own = tokensIn(rule)['bubble-meta'] ?? muted;
                const solid = /background: (#[0-9a-f]{6})/.exec(rule)?.[1];
                const lch = /background: oklch\(([\d.]+) ([\d.]+) ([\d.]+)\)/.exec(rule);
                const bg = solid ? hex(solid) : rgb([Number(lch?.[1]), Number(lch?.[2]), Number(lch?.[3])]);
                expect(ratio(rgb(own), bg), `hora en la burbuja ${color}`).toBeGreaterThanOrEqual(4.5);
                expect(ratio(rgb(tok(t, 'info-icon')), bg), `«leído» en la burbuja ${color}`).toBeGreaterThanOrEqual(3);
            }
            for (const p of PALETTES) {
                const soft = (dark ? p.dark : p.light)['brand-soft'] as Lch;
                expect(contrast(muted, soft), `hora en la burbuja de la marca ${p.primary}`).toBeGreaterThanOrEqual(4.5);
            }
        });

        it(`en ${name}, la tarjeta de tinta se lee con cualquier marca: 7:1 el texto, 4,5:1 el de apoyo y los estados`, () => {
            const utility = body('@utility hero-ink', '\n}');
            const inside = utility.slice(utility.indexOf('& > *'));
            const outside = utility.slice(0, utility.indexOf('& > *'));
            const ink = tok(tokensIn(outside), 'ink');
            const percents = [...outside.matchAll(/--ink-[12]: color-mix\(in oklch, var\(--(primary|brand-2)\) ([\d.]+)%/g)].map((m) => Number(m[2]) / 100);
            expect(percents).toHaveLength(4);
            const [p1 = 1, p2 = 1] = name === 'oscuro' ? percents.slice(2) : percents;
            const alpha = (token: string): [Rgb, number] => {
                const m = new RegExp(`--${token}: oklch\\(([\\d.]+) ([\\d.]+) ([\\d.]+)(?: / ([\\d.]+))?\\);`).exec(inside);
                if (!m) throw new Error(`falta --${token} en hero-ink`);
                return [rgb([Number(m[1]), Number(m[2]), Number(m[3])]), m[4] === undefined ? 1 : Number(m[4])];
            };
            const on = (token: string, under: Rgb) => over(...alpha(token), under);
            for (const p of PALETTES) {
                const brand = name === 'oscuro' ? p.dark : p.light;
                for (const [key, share] of [['primary', p1], ['brand-2', p2]] as const) {
                    const bg = rgb(mix(brand[key] as Lch, ink, share));
                    const where = `${p.primary} (${key})`;
                    expect(ratio(on('foreground', bg), bg), `texto sobre tinta, ${where}`).toBeGreaterThanOrEqual(7);
                    expect(ratio(on('muted-foreground', bg), bg), `apoyo sobre tinta, ${where}`).toBeGreaterThanOrEqual(4.5);
                    const box = on('card', bg);
                    expect(ratio(on('muted-foreground', box), box), `apoyo en una caja sobre tinta, ${where}`).toBeGreaterThanOrEqual(4.5);
                    for (const f of FAMILIES) {
                        const soft = on(`${f}-soft`, bg);
                        expect(ratio(on(f, soft), soft), `${f} sobre tinta, ${where}`).toBeGreaterThanOrEqual(4.5);
                    }
                }
            }
        });
    }

    it('casillas y opciones no van dentro de :where(): el preflight de Tailwind les ganaría (radio cuadrado, sin relleno)', () => {
        expect(css).not.toMatch(/:where\(input\[type='(checkbox|radio)'\]/);
        expect(css).toMatch(/input\[type='radio'\]:checked \{/);
        expect(css).toMatch(/input\[type='checkbox'\]:checked \{/);
    });
});
