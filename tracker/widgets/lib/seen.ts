/* Lo que se ve y se toca (eventos v9, docs/eventos.md §4.1): lo comparten las recomendaciones y el aviso por segmento. */
const WI = window as unknown as { igr?: { push: (c: unknown[]) => unknown } };

/** Un evento del navegador; `now` lo envía ya (el clic va antes de navegar). */
export function send(name: string, props: Record<string, unknown>, now?: boolean): void {
    try {
        WI.igr?.push(['track', name, props]);
        if (now) WI.igr?.push(['flush']);
    } catch {
        /* sin tracker */
    }
}

/**
 * Llama `fn` una sola vez, cuando la mitad del elemento (o media pantalla, si es más alto) está a la vista. Un bloque
 * que nadie bajó a ver no cuenta como visto. Sin `IntersectionObserver` no se cuenta.
 */
export function seen(el: Element, fn: () => void): void {
    if (typeof IntersectionObserver != 'function') return;
    const io = new IntersectionObserver(
        (es) => {
            for (const e of es)
                if (e.intersectionRatio >= 0.5 || e.intersectionRect.height >= innerHeight / 2) {
                    io.disconnect();
                    fn();
                    return;
                }
        },
        { threshold: [0.25, 0.5] },
    );
    io.observe(el);
}
