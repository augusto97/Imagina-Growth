import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, describe, expect, it } from 'vitest';
import { INBOX_MANIFESTS, SYSTEM_BAR_COLORS, syncManifest, syncSystemBars } from './systemBars';

/** oklch → sRGB en hexadecimal (CSS Color 4). */
function oklchToHex(l: number, c: number, h: number): string {
    const rad = (h * Math.PI) / 180;
    const a = c * Math.cos(rad);
    const b = c * Math.sin(rad);
    const l_ = (l + 0.3963377774 * a + 0.2158037573 * b) ** 3;
    const m_ = (l - 0.1055613458 * a - 0.0638541728 * b) ** 3;
    const s_ = (l - 0.0894841775 * a - 1.291485548 * b) ** 3;
    const rgb = [
        4.0767416621 * l_ - 3.3077115913 * m_ + 0.2309699292 * s_,
        -1.2684380046 * l_ + 2.6097574011 * m_ - 0.3413193965 * s_,
        -0.0041960863 * l_ - 0.7034186147 * m_ + 1.707614701 * s_,
    ];
    return (
        '#' +
        rgb
            .map((x) => {
                const v = x <= 0.0031308 ? 12.92 * x : 1.055 * Math.pow(x, 1 / 2.4) - 0.055;
                return Math.round(Math.min(1, Math.max(0, v)) * 255)
                    .toString(16)
                    .padStart(2, '0');
            })
            .join('')
    );
}

function backgrounds(): string[] {
    const css = readFileSync(resolve(__dirname, '../../css/app.css'), 'utf8');
    return [...css.matchAll(/--background:\s*oklch\(([\d.]+) ([\d.]+) ([\d.]+)\)/g)].map((m) => oklchToHex(Number(m[1]), Number(m[2]), Number(m[3])));
}

function manifest(href: string): Record<string, unknown> {
    return JSON.parse(readFileSync(resolve(__dirname, '../../../public', `.${href}`), 'utf8')) as Record<string, unknown>;
}

function bladeMetas(): string {
    return readFileSync(resolve(__dirname, '../../views/app.blade.php'), 'utf8');
}

afterEach(() => {
    document.head.querySelectorAll('meta[name="theme-color"], link[rel="manifest"]').forEach((m) => m.remove());
    document.documentElement.style.colorScheme = '';
});

describe('Barras del sistema', () => {
    it('usan el fondo de la app (claro y oscuro de app.css), no el color de la marca', () => {
        expect(backgrounds()).toEqual([SYSTEM_BAR_COLORS.light, SYSTEM_BAR_COLORS.dark]);
    });

    it('el HTML trae los mismos colores para el primer pintado', () => {
        const html = bladeMetas();
        expect(html).toContain(`content="${SYSTEM_BAR_COLORS.light}" media="(prefers-color-scheme: light)"`);
        expect(html).toContain(`content="${SYSTEM_BAR_COLORS.dark}" media="(prefers-color-scheme: dark)"`);
    });

    it('la barra de gestos de la app instalada: un manifiesto por tema, la misma app (0.23.3)', () => {
        const light = manifest(INBOX_MANIFESTS.light);
        const dark = manifest(INBOX_MANIFESTS.dark);
        const system = manifest(INBOX_MANIFESTS.system);
        expect([light.theme_color, light.background_color]).toEqual([SYSTEM_BAR_COLORS.light, SYSTEM_BAR_COLORS.light]);
        expect([dark.theme_color, dark.background_color]).toEqual([SYSTEM_BAR_COLORS.dark, SYSTEM_BAR_COLORS.dark]);
        // En «Sistema», sin color: Chrome deja la barra del color del celular (clara u oscura).
        expect(system).not.toHaveProperty('theme_color');
        expect(system).not.toHaveProperty('background_color');
        // Lo demás es igual en los tres, con el mismo id: cambiar de tema no instala otra app.
        const rest = (m: Record<string, unknown>) => ({ ...m, theme_color: undefined, background_color: undefined });
        expect(rest(light)).toEqual(rest(system));
        expect(rest(dark)).toEqual(rest(system));
        expect(system.id).toBe('/');
        expect(system.start_url).toBe('/');
    });

    it('el manifiesto de la página cambia con el tema elegido', () => {
        syncManifest('dark'); // sin la bandeja abierta no hay manifiesto: no lo agrega
        expect(document.querySelector('link[rel="manifest"]')).toBeNull();
        const link = document.createElement('link');
        link.rel = 'manifest';
        link.href = INBOX_MANIFESTS.system;
        document.head.appendChild(link);
        syncManifest('dark');
        expect(link.getAttribute('href')).toBe(INBOX_MANIFESTS.dark);
        syncManifest('light');
        expect(link.getAttribute('href')).toBe(INBOX_MANIFESTS.light);
        syncManifest('system');
        expect(link.getAttribute('href')).toBe(INBOX_MANIFESTS.system);
    });

    it('la página llega detrás de la barra de gestos (su fondo, no un color aparte) y lo que se toca queda fuera', () => {
        expect(bladeMetas()).toContain('content="width=device-width, initial-scale=1, viewport-fit=cover"');
        const shell = readFileSync(resolve(__dirname, '../components/layout/guards.tsx'), 'utf8');
        for (const side of ['top', 'right', 'bottom', 'left']) expect(shell).toContain(`env(safe-area-inset-${side})`);
        expect(readFileSync(resolve(__dirname, '../components/ui/sheet.tsx'), 'utf8')).toContain('env(safe-area-inset-bottom)');
        expect(readFileSync(resolve(__dirname, '../components/ui/toaster.tsx'), 'utf8')).toContain('env(safe-area-inset-bottom)');
    });

    it('siguen el tema elegido en la app, aunque el sistema diga otro', () => {
        for (const media of ['(prefers-color-scheme: light)', '(prefers-color-scheme: dark)']) {
            const meta = document.createElement('meta');
            meta.name = 'theme-color';
            meta.media = media;
            document.head.appendChild(meta);
        }
        syncSystemBars(true);
        const contents = Array.from(document.querySelectorAll<HTMLMetaElement>('meta[name="theme-color"]')).map((m) => m.content);
        expect(contents).toEqual([SYSTEM_BAR_COLORS.dark, SYSTEM_BAR_COLORS.dark]);
        expect(document.documentElement.style.colorScheme).toBe('dark');
        syncSystemBars(false);
        expect(document.querySelector<HTMLMetaElement>('meta[name="theme-color"]')?.content).toBe(SYSTEM_BAR_COLORS.light);
    });

    it('crea la etiqueta si el HTML no la trae', () => {
        syncSystemBars(false);
        expect(document.querySelectorAll('meta[name="theme-color"]')).toHaveLength(1);
    });
});
