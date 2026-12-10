import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';

/**
 * Sistema de diseño v4 (docs/diseno/rediseno-v4.md): el contraste de los tokens de app.css se mide aquí, en claro y en
 * oscuro, para que un cambio de color que rompa la lectura no llegue a la app. oklch → sRGB lineal → luminancia WCAG.
 */
const css = readFileSync(resolve(__dirname, '../../css/app.css'), 'utf8');

function block(selector: ':root' | '.dark'): Record<string, [number, number, number]> {
    const start = css.indexOf(`\n${selector} {`);
    const body = css.slice(start, css.indexOf('\n}', start));
    const out: Record<string, [number, number, number]> = {};
    for (const m of body.matchAll(/--([a-z0-9-]+):\s*oklch\(([\d.]+) ([\d.]+) ([\d.]+)\);/g)) {
        out[m[1] ?? ''] = [Number(m[2]), Number(m[3]), Number(m[4])];
    }
    return out;
}

function luminance([l, c, h]: [number, number, number]): number {
    const a = c * Math.cos((h * Math.PI) / 180);
    const b = c * Math.sin((h * Math.PI) / 180);
    const l3 = (l + 0.3963377774 * a + 0.2158037573 * b) ** 3;
    const m3 = (l - 0.1055613458 * a - 0.0638541728 * b) ** 3;
    const s3 = (l - 0.0894841775 * a - 1.291485548 * b) ** 3;
    const clamp = (v: number) => Math.min(1, Math.max(0, v));
    const r = clamp(4.0767416621 * l3 - 3.3077115913 * m3 + 0.2309699292 * s3);
    const g = clamp(-1.2684380046 * l3 + 2.6097574011 * m3 - 0.3413193965 * s3);
    const bl = clamp(-0.0041960863 * l3 - 0.7034186147 * m3 + 1.707614701 * s3);
    return 0.2126 * r + 0.7152 * g + 0.0722 * bl;
}

function contrast(x: [number, number, number], y: [number, number, number]): number {
    const [lx, ly] = [luminance(x), luminance(y)];
    return (Math.max(lx, ly) + 0.05) / (Math.min(lx, ly) + 0.05);
}

const THEMES = { claro: block(':root'), oscuro: block('.dark') };

/** El token del tema o la prueba falla con su nombre (no se mide contra un valor que no existe). */
function tok(theme: Record<string, [number, number, number]>, name: string): [number, number, number] {
    const value = theme[name];
    if (!value) throw new Error(`falta --${name} en app.css`);
    return value;
}

/** Texto sobre su superficie: AA (4,5:1). */
const TEXT: [string, string][] = [
    ['foreground', 'background'],
    ['foreground', 'card'],
    ['foreground', 'sidebar'],
    ['muted-foreground', 'background'],
    ['muted-foreground', 'card'],
    ['muted-foreground', 'muted'],
    ['primary-foreground', 'primary'],
    ['brand-soft-foreground', 'brand-soft'],
    ['secondary-foreground', 'secondary'],
    ['destructive', 'card'],
    ['success', 'card'],
    ['warning', 'card'],
    ['info', 'card'],
];

describe('tokens v4', () => {
    for (const [name, t] of Object.entries(THEMES)) {
        it(`en ${name}, todo texto se lee con AA sobre su superficie`, () => {
            for (const [fg, bg] of TEXT) {
                expect(contrast(tok(t, fg), tok(t, bg)), `${fg} sobre ${bg}`).toBeGreaterThanOrEqual(4.5);
            }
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
    }

    it('casillas y opciones no van dentro de :where(): el preflight de Tailwind les ganaría (radio cuadrado, sin relleno)', () => {
        expect(css).not.toMatch(/:where\(input\[type='(checkbox|radio)'\]/);
        expect(css).toMatch(/input\[type='radio'\]:checked \{/);
        expect(css).toMatch(/input\[type='checkbox'\]:checked \{/);
    });
});
