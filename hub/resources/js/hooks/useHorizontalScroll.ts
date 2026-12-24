import { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';

/** Con el dedo no hay flechas: el borde que sigue se desvanece, y con eso se nota que hay más (0.84.0). */
const FADE_START = 'igr:pointer-coarse:[mask-image:linear-gradient(to_right,transparent,black_2rem)]';
const FADE_END = 'igr:pointer-coarse:[mask-image:linear-gradient(to_left,transparent,black_2rem)]';
const FADE_BOTH = 'igr:pointer-coarse:[mask-image:linear-gradient(to_right,transparent,black_2rem,black_calc(100%-2rem),transparent)]';

/** El aire que se deja al lado de las vecinas: lo que mide el borde que se desvanece (y la flecha, con mouse). */
const AIR = 32;

type Spot = { left: number; right: number };

/**
 * Hasta dónde se desplaza una fila para que se vea la elegida con sus dos vecinas enteras, o en el centro si las tres no caben.
 * Con eso se nota de dónde vienes y qué sigue. Lo que ya se ve bien no se mueve. Todo en píxeles desde el principio de la fila.
 */
export function revealAt({ at, view, width, active, before, after }: { at: number; view: number; width: number; active: Spot; before: Spot | null; after: Spot | null }): number {
    const within = (left: number) => Math.min(Math.max(0, width - view), Math.max(0, left));
    const from = before?.left ?? 0;
    const to = after?.right ?? width;
    const air = Math.min(AIR, (view - (to - from)) / 2);
    if (air < 0) return within((active.left + active.right - view) / 2);
    if (at > from - air) return within(from - air);
    if (at < to + air - view) return within(to + air - view);
    return at;
}

const calm = () => typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

/**
 * Una fila que se desplaza de lado (pestañas, chips, subnavegación) también se mueve con el mouse (0.11.0): en el
 * celular basta el dedo, pero en el escritorio no había cómo llegar a lo que no cabía. Con este gancho:
 * - la rueda del mouse (o el trackpad vertical) la desplaza de lado mientras haya hacia dónde; en un borde, la página
 *   sigue con su desplazamiento normal;
 * - se puede arrastrar con el mouse (un arrastre de más de 5 px no cuenta como clic);
 * - `start` y `end` dicen si quedó algo escondido a la izquierda o a la derecha, para pintar las flechas
 *   (`ScrollArrows`), y `scrollByPage` avanza casi un ancho; `fade` es la clase que desvanece ese borde en una pantalla táctil
 *   (va en la fila que se desplaza);
 * - con `active` (cómo encontrar a la elegida dentro de la fila: `[aria-current="page"]`), la elegida se ve con sus vecinas al
 *   llegar, al elegir otra y al girar el celular. Después la fila se queda donde la deja la persona (0.84.0): antes volvía sola a
 *   la elegida en cuanto se movía, y no se llegaba a lo de la derecha.
 * El teclado no cambia: al enfocar un elemento, el navegador lo trae a la vista.
 */
export function useHorizontalScroll<T extends HTMLElement>(active?: string) {
    const ref = useRef<T | null>(null);
    const [edges, setEdges] = useState({ start: false, end: false });
    /** La última elegida que se trajo a la vista y cómo estaba; null solo antes de la primera vez. */
    const shown = useRef<{ item: Element | null; left: number; right: number; view: number } | null>(null);

    /** Trae a la vista a la elegida, solo si cambió ella, su lugar en la fila, lo que mide (le llegó su número) o el ancho de la fila. */
    const reveal = useCallback(() => {
        const el = ref.current;
        if (!el || active === undefined) return;
        const chosen = el.querySelectorAll<HTMLElement>(active);
        const item = chosen[0];
        if (!item || chosen.length > 1) {
            shown.current = { item: null, left: 0, right: 0, view: 0 };
            return;
        }
        const origin = el.getBoundingClientRect().left - el.scrollLeft;
        const spot = (node: HTMLElement | undefined): Spot | null => {
            if (!node) return null;
            const left = node.getBoundingClientRect().left - origin;
            return { left, right: left + node.offsetWidth };
        };
        const here = spot(item);
        if (!here) return;
        const last = shown.current;
        const view = el.clientWidth;
        if (last?.item === item && last.view === view && Math.abs(last.left - here.left) < 2 && Math.abs(last.right - here.right) < 2) return;
        shown.current = { item, ...here, view };
        const all = [...el.querySelectorAll<HTMLElement>('a[href], button')];
        const index = all.indexOf(item);
        const left = revealAt({ at: el.scrollLeft, view, width: el.scrollWidth, active: here, before: index > 0 ? spot(all[index - 1]) : null, after: spot(all[index + 1]) });
        if (Math.abs(left - el.scrollLeft) < 1) return;
        // Al llegar aparece en su lugar; al elegir otra, se desliza hasta ella.
        if (last !== null && last.item !== item && typeof el.scrollTo === 'function' && !calm()) el.scrollTo({ left, behavior: 'smooth' });
        else el.scrollLeft = left;
    }, [active]);

    const measure = useCallback(() => {
        const el = ref.current;
        if (!el) return;
        const max = el.scrollWidth - el.clientWidth;
        const next = { start: max > 1 && el.scrollLeft > 1, end: max > 1 && el.scrollLeft < max - 1 };
        setEdges((prev) => (prev.start === next.start && prev.end === next.end ? prev : next));
    }, []);

    // El contenido cambia sin que cambie el tamaño de la fila (conteos, pestañas que aparecen): se mide en cada pintada.
    useLayoutEffect(() => {
        reveal();
        measure();
    });

    useEffect(() => {
        const el = ref.current;
        if (!el) return;
        const onWheel = (e: WheelEvent) => {
            const max = el.scrollWidth - el.clientWidth;
            if (max <= 1 || e.ctrlKey || Math.abs(e.deltaY) <= Math.abs(e.deltaX)) return;
            const next = Math.min(max, Math.max(0, el.scrollLeft + e.deltaY));
            if (next === el.scrollLeft) return; // en el borde: la página sigue
            el.scrollLeft = next;
            e.preventDefault();
        };
        let drag: { x: number; left: number; moved: boolean } | null = null;
        const onDown = (e: PointerEvent) => {
            if (e.pointerType !== 'mouse' || e.button !== 0 || el.scrollWidth - el.clientWidth <= 1) return;
            drag = { x: e.clientX, left: el.scrollLeft, moved: false };
        };
        const onMove = (e: PointerEvent) => {
            if (!drag) return;
            const dx = e.clientX - drag.x;
            if (!drag.moved && Math.abs(dx) < 5) return;
            drag.moved = true;
            el.scrollLeft = drag.left - dx;
        };
        const onUp = () => {
            if (drag?.moved) {
                // El clic que sigue a un arrastre no elige el elemento que quedó debajo del puntero.
                const stop = (ev: MouseEvent) => {
                    ev.preventDefault();
                    ev.stopPropagation();
                };
                el.addEventListener('click', stop, { capture: true, once: true });
                window.setTimeout(() => el.removeEventListener('click', stop, { capture: true }), 0);
            }
            drag = null;
        };
        const observer =
            typeof ResizeObserver === 'undefined'
                ? null
                : new ResizeObserver(() => {
                      reveal();
                      measure();
                  });
        observer?.observe(el);
        el.addEventListener('wheel', onWheel, { passive: false });
        el.addEventListener('scroll', measure, { passive: true });
        el.addEventListener('pointerdown', onDown);
        window.addEventListener('pointermove', onMove);
        window.addEventListener('pointerup', onUp);
        return () => {
            observer?.disconnect();
            el.removeEventListener('wheel', onWheel);
            el.removeEventListener('scroll', measure);
            el.removeEventListener('pointerdown', onDown);
            window.removeEventListener('pointermove', onMove);
            window.removeEventListener('pointerup', onUp);
        };
    }, [measure, reveal]);

    const scrollByPage = useCallback((direction: -1 | 1) => {
        const el = ref.current;
        if (!el) return;
        const delta = Math.max(80, el.clientWidth * 0.8) * direction;
        if (typeof el.scrollBy === 'function') el.scrollBy({ left: delta, behavior: calm() ? 'auto' : 'smooth' });
        else el.scrollLeft += delta;
    }, []);

    const fade = edges.start && edges.end ? FADE_BOTH : edges.start ? FADE_START : edges.end ? FADE_END : undefined;
    return { ref, start: edges.start, end: edges.end, scrollByPage, fade };
}
