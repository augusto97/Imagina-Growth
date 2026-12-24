import { type PointerEvent, useCallback, useMemo, useRef } from 'react';

/*
 * Ordenar arrastrando, con el mouse o con el dedo (0.92.0). La fila que se lleva sigue al puntero y las demás le abren campo; al llegar al
 * borde de lo que se desplaza, se desplaza solo. Mientras se arrastra se mueve con estilos, sin pintar de nuevo la lista: cincuenta renglones
 * van igual que tres. Escape lo deja donde estaba. Con el teclado se ordena con Alt y las flechas o con el menú del renglón.
 *
 * Cada fila lleva `data-line` y su asa `{...drag.handle}` con `touch-action: none`.
 */

const EDGE = 56;
const SPEED = 14;

function scrollerOf(node: HTMLElement): HTMLElement | null {
    for (let el = node.parentElement; el !== null; el = el.parentElement) {
        if (el.scrollHeight > el.clientHeight + 1 && /auto|scroll/.test(getComputedStyle(el).overflowY)) return el;
    }
    return null;
}

export function useRowDrag(onMove: (key: string, to: number) => void) {
    const list = useRef<HTMLOListElement>(null);

    const onPointerDown = useCallback(
        (e: PointerEvent<HTMLElement>) => {
            const row = e.currentTarget.closest<HTMLElement>('[data-line]');
            const box = list.current;
            if (row === null || box === null || e.button !== 0) return;
            // No quita el foco de donde está ni elige texto.
            e.preventDefault();
            const handle = e.currentTarget;
            const rows = [...box.querySelectorAll<HTMLElement>(':scope > [data-line]')];
            const from = rows.indexOf(row);
            const rects = rows.map((r) => r.getBoundingClientRect());
            const own = rects[from];
            if (own === undefined) return;
            const next = rects[from + 1];
            // Lo que ocupa con su separación.
            const size = next !== undefined ? next.top - own.top : own.height;
            const scroller = scrollerOf(box);
            const scrolled = scroller?.scrollTop ?? 0;
            const startY = e.clientY;
            let y = startY;
            let to = from;
            let frame = 0;

            const place = () => {
                const by = y - startY + ((scroller?.scrollTop ?? 0) - scrolled);
                const center = own.top + own.height / 2 + by;
                to = rects.reduce((at, r, i) => at + (i < from && center < r.top + r.height / 2 ? -1 : i > from && center > r.top + r.height / 2 ? 1 : 0), from);
                rows.forEach((r, i) => {
                    r.style.transform = i === from ? `translateY(${by}px)` : i >= to && i < from ? `translateY(${size}px)` : i <= to && i > from ? `translateY(${-size}px)` : '';
                });
            };
            const drift = () => {
                const view = scroller?.getBoundingClientRect();
                if (scroller !== null && view !== undefined) {
                    const step = y < view.top + EDGE ? -SPEED : y > view.bottom - EDGE ? SPEED : 0;
                    if (step !== 0) {
                        scroller.scrollTop += step;
                        place();
                    }
                }
                frame = requestAnimationFrame(drift);
            };
            const move = (ev: globalThis.PointerEvent) => {
                y = ev.clientY;
                place();
            };
            const stop = (keep: boolean) => {
                cancelAnimationFrame(frame);
                handle.removeEventListener('pointermove', move);
                handle.removeEventListener('pointerup', drop);
                handle.removeEventListener('pointercancel', cancel);
                window.removeEventListener('keydown', escape, true);
                box.removeAttribute('data-dragging');
                row.removeAttribute('data-dragged');
                for (const r of rows) r.style.transform = '';
                if (keep && to !== from && row.dataset.line !== undefined) onMove(row.dataset.line, to);
            };
            const drop = () => stop(true);
            const cancel = () => stop(false);
            const escape = (ev: KeyboardEvent) => {
                if (ev.key !== 'Escape') return;
                // Suelta la fila y no cierra la hoja.
                ev.stopPropagation();
                ev.preventDefault();
                stop(false);
            };
            handle.setPointerCapture(e.pointerId);
            handle.addEventListener('pointermove', move);
            handle.addEventListener('pointerup', drop);
            handle.addEventListener('pointercancel', cancel);
            window.addEventListener('keydown', escape, true);
            box.setAttribute('data-dragging', '');
            row.setAttribute('data-dragged', '');
            frame = requestAnimationFrame(drift);
        },
        [onMove],
    );

    // Siempre la misma: si cambiara, escribir en un renglón volvería a pintarlos todos.
    const handle = useMemo(() => ({ onPointerDown }), [onPointerDown]);
    return { list, handle };
}
