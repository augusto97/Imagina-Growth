/*
 * Las barras del sistema van del mismo color que el fondo de la app (`--background` de app.css), no del de la marca,
 * para que la app instalada se vea como una app del sistema. `systemBars.test.ts` revisa que estos valores sigan
 * siendo los de app.css.
 *
 * - La de arriba (hora y batería) y la pestaña de Safari siguen `theme-color`, que cambia con el tema al momento.
 * - La de navegación de la app instalada en Android (la barra de gestos) la pinta Chrome con el `theme_color` del
 *   manifiesto que guardó al instalarla, sin modo oscuro (0.23.3). Por eso el manifiesto va con el tema elegido: en
 *   «Claro» u «Oscuro», el de ese color; en «Sistema», uno sin color, y Chrome la deja del color del sistema (clara u
 *   oscura según el celular). Los tres tienen el mismo `id`: son la misma app instalada.
 */

export const SYSTEM_BAR_COLORS = { light: '#f8f9fc', dark: '#080c14' } as const;

/** El manifiesto de la app instalada para cada tema elegido (los archivos de `public/`). */
export const INBOX_MANIFESTS = { system: '/inbox.webmanifest', light: '/inbox-light.webmanifest', dark: '/inbox-dark.webmanifest' } as const;

export type ThemeChoice = keyof typeof INBOX_MANIFESTS;

/** Cambia el manifiesto de la página (si la bandeja ya lo puso) al del tema elegido. */
export function syncManifest(theme: ThemeChoice): void {
    if (typeof document === 'undefined') return;
    const link = document.querySelector<HTMLLinkElement>('link[rel="manifest"]');
    if (link && link.getAttribute('href') !== INBOX_MANIFESTS[theme]) link.setAttribute('href', INBOX_MANIFESTS[theme]);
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
