/*
 * Las barras del sistema van del mismo color que el fondo de la app (`--background` de app.css), no del de la marca,
 * para que la app instalada se vea como una app del sistema. `systemBars.test.ts` revisa que estos valores sigan
 * siendo los de app.css.
 *
 * - La de arriba (hora y batería) y la pestaña de Safari siguen `theme-color`, que cambia con el tema al momento.
 * - La de navegación de la app instalada en Android (la barra de gestos) la pinta Chrome con el `theme_color` del
 *   manifiesto que guardó al instalarla, y no la cambia con el tema de la página: un manifiesto por modo (0.23.3 y
 *   0.36.2) la dejaba del color del modo en que se instaló. Desde la 0.39.0 el manifiesto es uno solo y **sin color**
 *   (`BrandManifest`), y así la barra sigue el modo claro u oscuro del celular. Lo trae `app.blade.php` en todas las
 *   páginas; `syncManifest` solo lo pone si faltara.
 */

export const SYSTEM_BAR_COLORS = { light: '#f9f9fc', dark: '#0e0e12' } as const;

/** El manifiesto de la app instalada (rutas del hub: `routes/public/brand.php`; las de antes dan el mismo). */
export const INBOX_MANIFEST = '/inbox.webmanifest';

/** Pone el manifiesto si la página no lo trae (uno solo, igual para los dos modos). */
export function syncManifest(): void {
    if (typeof document === 'undefined') return;
    let link = document.querySelector<HTMLLinkElement>('link[rel="manifest"]');
    if (!link) {
        link = document.createElement('link');
        link.rel = 'manifest';
        document.head.appendChild(link);
    }
    if (link.getAttribute('href') !== INBOX_MANIFEST) link.setAttribute('href', INBOX_MANIFEST);
}

/** Pone `theme-color` (y el `color-scheme` del documento) del modo que se ve: claro u oscuro. */
export function syncSystemBars(dark: boolean): void {
    if (typeof document === 'undefined') return;
    const color = dark ? SYSTEM_BAR_COLORS.dark : SYSTEM_BAR_COLORS.light;
    const metas = Array.from(document.querySelectorAll<HTMLMetaElement>('meta[name="theme-color"]'));
    if (metas.length === 0) {
        const meta = document.createElement('meta');
        meta.name = 'theme-color';
        document.head.appendChild(meta);
        metas.push(meta);
    }
    // Las del HTML traen `media` para el primer pintado (antes del JS); desde aquí manda el tema elegido en la app.
    for (const meta of metas) meta.content = color;
    document.documentElement.style.colorScheme = dark ? 'dark' : 'light';
}

/** La página corre como la app instalada (no en una pestaña del navegador). */
export function runningInstalled(): boolean {
    return typeof window !== 'undefined' && typeof window.matchMedia === 'function' && window.matchMedia('(display-mode: standalone)').matches;
}
