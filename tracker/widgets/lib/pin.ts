/*
 * Una barra fija arriba no tapa el encabezado del sitio (0.26.1; la comparten la barra de captación y, desde la 0.55.0,
 * la barra de la tienda): empuja la página con un margen en `<html>` del alto de la barra (debajo de la barra de
 * administración de WordPress, si está) y corre lo que esté fijo o pegado arriba (el menú del tema), con su alto al día
 * (el formulario abierto en el celular, el mensaje final, un texto que cambia). Devuelve cómo dejarlo todo como estaba.
 */
export function pin(bar: HTMLElement): () => void {
    const de = document.documentElement;
    const st = de.style;
    const old = st.getPropertyValue('margin-top');
    const base = parseFloat(getComputedStyle(de).marginTop) || 0;
    bar.style.top = base + 'px';
    const moved: [HTMLElement, number, string][] = [];
    const seen: Element[] = [];
    for (const px of [8, innerWidth / 2, innerWidth - 8]) {
        for (const hit of document.elementsFromPoint?.(px, base + 2) || []) {
            for (let e: Element | null = hit; e && e !== document.body && e !== de && seen.indexOf(e) < 0; e = e.parentElement) {
                seen.push(e);
                const cs = getComputedStyle(e);
                const el = e as HTMLElement;
                // Un menú fijo o pegado arriba; nunca un widget ni algo que ocupa media pantalla (un fondo, un menú abierto).
                if ((cs.position === 'fixed' || cs.position === 'sticky') && cs.top !== 'auto' && e.tagName !== 'IGR-W' && el.offsetHeight < innerHeight / 2) {
                    moved.push([el, parseFloat(cs.top) || 0, el.style.getPropertyValue('top')]);
                    break;
                }
            }
        }
    }
    const apply = (): void => {
        const hgt = bar.offsetHeight;
        st.setProperty('margin-top', base + hgt + 'px', 'important');
        for (const [el, t] of moved) el.style.setProperty('top', t + hgt + 'px', 'important');
    };
    apply();
    const ro = typeof ResizeObserver === 'function' ? new ResizeObserver(apply) : null;
    ro?.observe(bar);
    return (): void => {
        ro?.disconnect();
        if (old) st.setProperty('margin-top', old);
        else st.removeProperty('margin-top');
        for (const [el, , o] of moved) {
            if (o) el.style.setProperty('top', o);
            else el.style.removeProperty('top');
        }
    };
}

/**
 * Una barra de abajo no tapa los botones flotantes (0.78.0): el chat, WhatsApp y los demás suben lo que mide la más alta que
 * se ve (`--igb` en `<html>`: sus estilos la heredan, sin importar qué paquete cargó primero). Se mira la página cada vez
 * porque la barra de la tienda, la de captación y el aviso de cookies propio (0.84.0, con su margen) van en paquetes distintos.
 */
export function lift(): void {
    let px = 0;
    document.querySelectorAll('igr-w,[data-igr-banner]').forEach((w) => {
        const b = w.shadowRoot?.querySelector<HTMLElement>('.bottom,.sb.on');
        if (b) px = Math.max(px, b.offsetHeight + (parseFloat(getComputedStyle(b).bottom) || 0));
    });
    document.documentElement.style.setProperty('--igb', px + 'px');
}

/** Sube los botones mientras la barra está: `ResizeObserver` avisa al pintarla, al cambiar de alto y al quitarla. */
export function low(bar: HTMLElement): void {
    if (typeof ResizeObserver === 'function') new ResizeObserver(lift).observe(bar);
}
