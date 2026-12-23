import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { INBOX_MANIFEST, SYSTEM_BAR_COLORS, runningInstalled, syncManifest, syncSystemBars } from './systemBars';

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

/** La base de los manifiestos que sirve el hub (`BrandManifest`, con el nombre y el ícono de Plataforma → Marca). */
function manifestBase(): Record<string, unknown> {
    return JSON.parse(readFileSync(resolve(__dirname, '../../brand/manifest.json'), 'utf8')) as Record<string, unknown>;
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

    it('la barra de gestos de la app instalada sigue el modo del celular: un solo manifiesto, sin color (0.39.0)', () => {
        // Chrome pinta la barra de gestos con el theme_color guardado al instalar y no lo cambia con el tema de la
        // página: con un manifiesto por modo quedaba del color del modo en que se instaló. Sin color sigue al celular.
        const base = manifestBase();
        expect(base).not.toHaveProperty('themes');
        const manifest = base.manifest as Record<string, unknown>;
        expect(manifest).not.toHaveProperty('theme_color');
        expect(manifest).not.toHaveProperty('background_color');
        expect(manifest.id).toBe('/');
        expect(manifest.start_url).toBe('/');
        // Las direcciones de antes siguen respondiendo (las guardaron las apps ya instaladas) y dan el mismo.
        const routes = readFileSync(resolve(__dirname, '../../../routes/public/brand.php'), 'utf8');
        for (const path of [INBOX_MANIFEST, '/inbox-light.webmanifest', '/inbox-dark.webmanifest']) expect(routes).toContain(`'${path.slice(1)}'`);
    });

    it('la página trae el manifiesto en todas las pantallas, sin cambiarlo según el tema', () => {
        const html = bladeMetas();
        expect(html).toContain(`<link rel="manifest" href="${INBOX_MANIFEST}">`);
        expect(html).not.toContain('inbox-dark.webmanifest');
        expect(html).not.toContain('inbox-light.webmanifest');
        // El script del primer pintado solo pone el tema.
        expect(html).not.toContain("m.rel='manifest'");
    });

    it('syncManifest pone el único si falta y no lo duplica', () => {
        syncManifest();
        syncManifest();
        expect(document.querySelectorAll('link[rel="manifest"]')).toHaveLength(1);
        expect(document.querySelector('link[rel="manifest"]')?.getAttribute('href')).toBe(INBOX_MANIFEST);
    });

    it('la página llega detrás de la barra de gestos (su fondo, no un color aparte) y lo que se toca queda fuera', () => {
        expect(bladeMetas()).toContain('content="width=device-width, initial-scale=1, viewport-fit=cover"');
        const shell = readFileSync(resolve(__dirname, '../components/layout/guards.tsx'), 'utf8');
        for (const side of ['top', 'right', 'bottom', 'left']) expect(shell).toContain(`env(safe-area-inset-${side})`);
        expect(readFileSync(resolve(__dirname, '../components/ui/sheet.tsx'), 'utf8')).toContain('env(safe-area-inset-bottom)');
        // Los avisos: arriba en el celular y la tableta, abajo desde 1024 px (0.84.0).
        const toaster = readFileSync(resolve(__dirname, '../components/ui/toaster.tsx'), 'utf8');
        for (const side of ['top', 'bottom']) expect(toaster).toContain(`env(safe-area-inset-${side})`);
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

    it('sabe si corre como la app instalada (para el aviso del menú de tema)', () => {
        expect(runningInstalled()).toBe(false); // jsdom no trae matchMedia
        let standalone = true;
        vi.stubGlobal('matchMedia', (q: string) => ({ matches: standalone && q === '(display-mode: standalone)' }) as MediaQueryList);
        expect(runningInstalled()).toBe(true);
        standalone = false;
        expect(runningInstalled()).toBe(false);
        vi.unstubAllGlobals();
    });
});
