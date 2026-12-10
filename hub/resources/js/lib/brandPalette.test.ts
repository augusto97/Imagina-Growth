import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';
import { BRAND_TOKENS, CARD, SURFACES, type Lch, brandCss, contrast, derivePalette, formatOklch, hexToOklch, themeVars } from './brandPalette';

/*
 * La marca del panel (Plataforma → Marca): el mismo cálculo que BrandPalette en PHP (el fixture compartido) y AA en
 * claro y en oscuro para cualquier color, como revisa designTokens.test.ts con los de fábrica.
 */

interface FixtureCase {
    primary: string;
    accent: string | null;
    light: Record<string, Lch>;
    dark: Record<string, Lch>;
    adjusted: { primary: boolean; accent: boolean };
    swatches: { primary: string; accent: string | null };
}

const fixture = JSON.parse(readFileSync(resolve(__dirname, '../../../tests/fixtures/branding/palettes.json'), 'utf8')) as { cases: FixtureCase[] };

/** Los tonos que más cuestan: claros, saturados, sin color y casi blancos, más 40 al azar (con semilla fija). */
function colors(): string[] {
    const fixed = ['#FACC15', '#FDE047', '#A3E635', '#22D3EE', '#FFFFFF', '#000000', '#F97316', '#FF0000', '#00FF00', '#0000FF', '#FF00FF', '#7F7F7F', '#FFF7ED', '#14B8A6'];
    let seed = 7;
    const rand = () => ((seed = (seed * 16807) % 2147483647) / 2147483647);
    const random = Array.from({ length: 40 }, () => '#' + Array.from({ length: 3 }, () => Math.floor(rand() * 256).toString(16).padStart(2, '0')).join(''));
    return [...fixed, ...random];
}

describe('brandPalette', () => {
    it('da lo mismo que BrandPalette de PHP (fixture compartido)', () => {
        for (const c of fixture.cases) {
            const p = derivePalette(c.primary, c.accent);
            for (const theme of ['light', 'dark'] as const) {
                for (const name of BRAND_TOKENS) {
                    const [l, ch, h] = p[theme][name];
                    const [fl, fc, fh] = c[theme][name] ?? [NaN, NaN, NaN];
                    const where = `${c.primary} ${theme} ${name}`;
                    expect(Math.abs(l - fl), where).toBeLessThanOrEqual(0.006);
                    expect(Math.abs(ch - fc), where).toBeLessThanOrEqual(0.006);
                    if (fc > 0.001) expect(Math.min(Math.abs(h - fh), 360 - Math.abs(h - fh)), where).toBeLessThanOrEqual(1);
                }
            }
            expect(p.adjusted, c.primary).toEqual(c.adjusted);
            expect(p.swatches.primary, c.primary).toBe(c.swatches.primary);
        }
    });

    it('con el color de fábrica queda como app.css (iris #6051D9)', () => {
        const p = derivePalette('#6051D9');
        expect(formatOklch(p.light.primary)).toBe('oklch(0.53 0.199 282.1)');
        expect(p.adjusted.primary).toBe(false);
        expect(p.swatches.primary).toBe('#6051D9');
    });

    for (const theme of ['light', 'dark'] as const) {
        it(`en ${theme === 'light' ? 'claro' : 'oscuro'}, cualquier color se lee con AA (texto, botones, tinte) y el foco con 3:1`, () => {
            for (const hex of colors()) {
                const t = derivePalette(hex, null)[theme];
                const where = `${hex} ${theme}`;
                // Texto del botón sobre su relleno (y sobre el degradado de marca).
                expect(contrast(t['primary-foreground'], t.primary), `${where} botón`).toBeGreaterThanOrEqual(4.5);
                expect(contrast(t['primary-foreground'], t['brand-2']), `${where} degradado`).toBeGreaterThanOrEqual(4.5);
                // La marca como texto sobre todas las superficies.
                for (const surface of [...SURFACES[theme], t['brand-soft']]) {
                    expect(contrast(t.primary, surface), `${where} texto de marca`).toBeGreaterThanOrEqual(4.5);
                }
                expect(contrast(t['brand-soft-foreground'], t['brand-soft']), `${where} tinte`).toBeGreaterThanOrEqual(4.5);
                expect(contrast(t.ring, CARD[theme]), `${where} foco`).toBeGreaterThanOrEqual(3);
            }
        });
    }

    it('un acento propio también se ajusta y lo avisa', () => {
        const p = derivePalette('#1E3A8A', '#FDE047');
        expect(p.adjusted.accent).toBe(true);
        expect(p.swatches.accent).toMatch(/^#[0-9A-F]{6}$/);
        expect(contrast(p.light['primary-foreground'], p.light['brand-2'])).toBeGreaterThanOrEqual(4.5);
        // El texto del botón se elige solo: casi blanco en claro, casi negro en oscuro.
        expect(p.light['primary-foreground'][0]).toBeGreaterThan(0.9);
        expect(p.dark['primary-foreground'][0]).toBeLessThan(0.3);
    });

    it('un color claro que no se lee se oscurece en el modo claro y lo dice con la muestra', () => {
        const p = derivePalette('#FACC15');
        expect(p.adjusted.primary).toBe(true);
        expect(p.light.primary[0]).toBeLessThan(hexToOklch('#FACC15')[0]);
        expect(p.swatches.primary).not.toBe('#FACC15');
    });

    it('el CSS y las variables en línea llevan los seis tokens y las esquinas', () => {
        const p = derivePalette('#0EA5E9');
        const css = brandCss(p, 'round');
        expect(css.startsWith('html:root{--primary:oklch(')).toBe(true);
        expect(css).toContain('--radius:1rem;');
        expect(css).toContain('}html.dark{--primary:');
        for (const name of BRAND_TOKENS) expect(css.split(`--${name}:`)).toHaveLength(3);
        expect(brandCss(null, 'soft')).toBe('');
        expect(brandCss(null, 'sharp')).toBe('html:root{--radius:0.375rem;}');
        expect(Object.keys(themeVars(p.dark, 'sharp'))).toEqual([...BRAND_TOKENS.map((n) => `--${n}`), '--radius']);
    });
});
