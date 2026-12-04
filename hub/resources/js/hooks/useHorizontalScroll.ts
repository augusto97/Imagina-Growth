import { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';

/**
 * Una fila que se desplaza de lado (pestañas, chips, subnavegación) también se mueve con el mouse (0.11.0): en el
 * celular basta el dedo, pero en el escritorio no había cómo llegar a lo que no cabía. Con este gancho:
 * - la rueda del mouse (o el trackpad vertical) la desplaza de lado mientras haya hacia dónde; en un borde, la página
 *   sigue con su desplazamiento normal;
 * - se puede arrastrar con el mouse (un arrastre de más de 5 px no cuenta como clic);
 * - `start` y `end` dicen si quedó algo escondido a la izquierda o a la derecha, para pintar las flechas
 *   (`ScrollArrows`), y `scrollByPage` avanza casi un ancho.
 * El teclado no cambia: al enfocar un elemento, el navegador lo trae a la vista.
 */
export function useHorizontalScroll<T extends HTMLElement>() {
    const ref = useRef<T | null>(null);
    const [edges, setEdges] = useState({ start: false, end: false });

    const measure = useCallback(() => {
        const el = ref.current;
        if (!el) return;
        const max = el.scrollWidth - el.clientWidth;
        const next = { start: max > 1 && el.scrollLeft > 1, end: max > 1 && el.scrollLeft < max - 1 };
        setEdges((prev) => (prev.start === next.start && prev.end === next.end ? prev : next));
    }, []);

    // El contenido cambia sin que cambie el tamaño de la fila (conteos, pestañas que aparecen): se mide en cada pintada.
    useLayoutEffect(measure);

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
        const observer = typeof ResizeObserver === 'undefined' ? null : new ResizeObserver(measure);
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
    }, [measure]);

    const scrollByPage = useCallback((direction: -1 | 1) => {
        const el = ref.current;
        if (!el) return;
        const delta = Math.max(80, el.clientWidth * 0.8) * direction;
        if (typeof el.scrollBy === 'function') el.scrollBy({ left: delta, behavior: 'smooth' });
        else el.scrollLeft += delta;
    }, []);

    /** Trae a la vista el elemento activo (`selector` dentro de la fila), con `margin` px de aire si hay que moverse. */
    const reveal = useCallback((selector: string, margin = 0) => {
        const el = ref.current;
        const active = el?.querySelector<HTMLElement>(selector);
        if (!el || !active || el.scrollWidth <= el.clientWidth) return;
        const left = active.getBoundingClientRect().left - el.getBoundingClientRect().left + el.scrollLeft;
        if (left < el.scrollLeft) {
            el.scrollLeft = Math.max(0, left - margin);
        } else if (left + active.offsetWidth > el.scrollLeft + el.clientWidth) {
            el.scrollLeft = margin > 0 ? Math.max(0, left - margin) : left + active.offsetWidth - el.clientWidth;
        }
    }, []);

    return { ref, start: edges.start, end: edges.end, scrollByPage, reveal };
}
