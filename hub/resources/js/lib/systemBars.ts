/*
 * Las barras del sistema (la de arriba con la hora y la batería y la de navegación del celular, o la barra de la
 * pestaña en Safari) toman el color de `theme-color`. Van del mismo color que el fondo de la app (`--background` de
 * app.css), no del de la marca, para que la app instalada se vea como una app del sistema. `systemBars.test.ts`
 * revisa que estos valores sigan siendo los de app.css.
 */

export const SYSTEM_BAR_COLORS = { light: '#f8f9fc', dark: '#080c14' } as const;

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
