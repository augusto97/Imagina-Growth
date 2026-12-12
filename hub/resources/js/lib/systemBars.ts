/*
 * Las barras del sistema van del mismo color que el fondo de la app (`--background` de app.css), no del de la marca,
 * para que la app instalada se vea como una app del sistema. `systemBars.test.ts` revisa que estos valores sigan
 * siendo los de app.css.
 *
 * - La de arriba (hora y batería) y la pestaña de Safari siguen `theme-color`, que cambia con el tema al momento.
 * - La de navegación de la app instalada en Android (la barra de gestos) la pinta Chrome con el `theme_color` del
 *   manifiesto que guardó al instalarla o en su última revisión, sin modo oscuro (0.23.3). Por eso la página enlaza
 *   el manifiesto del modo **que se ve**, claro u oscuro, también en «Sistema» (0.36.2: el de «Sistema» no tenía
 *   color y la barra quedaba clara en un celular oscuro). Lo pone `app.blade.php` desde el primer pintado en todas
 *   las páginas (Chrome revisa el manifiesto al abrir la app, que abre en Inicio) y `syncManifest` lo cambia con el
 *   tema. Los dos tienen el mismo `id`: son la misma app instalada.
 */

export const SYSTEM_BAR_COLORS = { light: '#f9f9fc', dark: '#0e0e12' } as const;

/** El manifiesto de la app instalada para cada modo (rutas del hub: `routes/public/brand.php`). */
export const INBOX_MANIFESTS = { light: '/inbox-light.webmanifest', dark: '/inbox-dark.webmanifest' } as const;

export function manifestFor(dark: boolean): string {
    return dark ? INBOX_MANIFESTS.dark : INBOX_MANIFESTS.light;
}

/** Pone el manifiesto del modo que se ve (lo crea si la página no lo trae). */
export function syncManifest(dark: boolean): void {
    if (typeof document === 'undefined') return;
    const href = manifestFor(dark);
    let link = document.querySelector<HTMLLinkElement>('link[rel="manifest"]');
    if (!link) {
        link = document.createElement('link');
        link.rel = 'manifest';
        document.head.appendChild(link);
    }
    if (link.getAttribute('href') !== href) link.setAttribute('href', href);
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
