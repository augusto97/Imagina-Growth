/*
 * Colores que se arman en el navegador (las casillas de la ruleta, el banner de estilo «marca» con el color del
 * sitio): contraste WCAG para que su texto se lea (4,5:1). Los colores del tema de cada widget ya llegan legibles del
 * hub (`PublicWidgetConfig::design`). Solo con `#rrggbb`; se copia en los paquetes que lo usan.
 */

/** Luminancia relativa WCAG de un `#rrggbb`; NaN si no lo es. */
export function lum(c?: string | null): number {
    if (!/^#[0-9a-f]{6}$/i.test(c ?? '')) return NaN;
    const n = parseInt((c as string).slice(1), 16);
    return [16, 8, 0].reduce((s, k, i) => {
        const v = ((n >> k) & 255) / 255;
        return s + [0.2126, 0.7152, 0.0722][i]! * (v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4);
    }, 0);
}

/** Contraste WCAG entre dos `#rrggbb` (NaN si alguno no lo es). */
export function contrast(a: string, b: string): number {
    const x = lum(a) + 0.05;
    const y = lum(b) + 0.05;
    return Math.max(x, y) / Math.min(x, y);
}

/** El texto que se lee sobre `bg` (4,5:1): `want` si llega; si no, casi negro o blanco; si ninguno, negro (siempre llega). */
export function ink(bg: string, want?: string): string {
    for (const c of [want, '#111827', '#ffffff']) if (c && contrast(c, bg) >= 4.5) return c;
    return '#000000';
}

/** Mezcla dos `#rrggbb` (`t` = la parte de `b`). */
export function mix(a: string, b: string, t: number): string {
    const x = parseInt(a.slice(1), 16);
    const y = parseInt(b.slice(1), 16);
    return '#' + [16, 8, 0].map((k) => (256 + Math.round(((x >> k) & 255) * (1 - t) + ((y >> k) & 255) * t)).toString(16).slice(1)).join('');
}

/** `#rrggbb` de un `#rgb`, `#rrggbb` o `rgb(r, g, b)` opaco; null si no es un color así. */
function hexOf(v: string): string | null {
    if (/^#[0-9a-f]{3}$/i.test(v)) return '#' + v.slice(1).replace(/./g, '$&$&');
    if (/^#[0-9a-f]{6}$/i.test(v)) return v;
    const m = /^rgba?\((\d+)[ ,]+(\d+)[ ,]+(\d+)\)$/.exec(v.replace(/\s*([(),])\s*/g, '$1'));
    return m ? '#' + m.slice(1, 4).map((n) => (256 + Math.min(255, Number(n))).toString(16).slice(1)).join('') : null;
}

/** Variables del tema con el color principal del sitio (Elementor, Astra, Kadence, Blocksy, Woodmart, Flatsome, bloques). */
const SITE_VARS = ['--e-global-color-primary', '--ast-global-color-0', '--global-palette1', '--theme-palette-color-1', '--wd-primary-color', '--primary-color', '--wp--preset--color--primary', '--wp--preset--color--accent', '--accent'];

/** El color de la marca del sitio: el de su tema o el `theme-color` de la página; nunca uno casi blanco. */
export function siteColor(): string | null {
    try {
        const cs = getComputedStyle(document.body);
        const meta = document.querySelector('meta[name="theme-color"]')?.getAttribute('content') ?? '';
        for (const v of SITE_VARS.map((k) => cs.getPropertyValue(k)).concat(meta)) {
            const c = hexOf(v.trim());
            if (c && lum(c) < 0.8) return c.toLowerCase();
        }
    } catch {
        /* sin estilos */
    }
    return null;
}

/**
 * `:host{--a;--at}` con el color de la tienda para los espacios del sitio (W2): el de la marca del negocio que manda el
 * hub (`theme`, con su texto ya legible) o, sin él, el del tema del sitio; vacío si no hay ninguno (queda el de `BASE`).
 */
export function storeCss(t?: { accent?: string; accent_text?: string }): string {
    const a = t && /^#[0-9a-f]{6}$/i.test(t.accent ?? '') ? (t.accent as string) : siteColor();
    return a ? ':host{--a:' + a + ';--at:' + ink(a, t?.accent_text) + '}' : '';
}
