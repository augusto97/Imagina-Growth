import { useLayoutEffect, useState, type RefObject } from 'react';

/** Lo que queda libre entre el calendario y el fondo del panel. */
const BREATHING = 20;

/**
 * El alto que le queda a un bloque hasta el fondo del panel (0.84.0): lo de adentro se desplaza y la página no, con o sin avisos arriba y
 * con la barra lateral abierta o contraída. `null` hasta que se puede medir (en las pruebas no hay medidas): manda el alto de su clase.
 */
export function useRoomBelow(ref: RefObject<HTMLElement | null>): number | null {
    const [room, setRoom] = useState<number | null>(null);
    useLayoutEffect(() => {
        const block = ref.current;
        const main = document.getElementById('igr-main');
        if (block === null || main === null) return;
        const measure = () => {
            const top = block.getBoundingClientRect().top - main.getBoundingClientRect().top + main.scrollTop;
            if (main.clientHeight > 0) setRoom(Math.floor(main.clientHeight - top - BREATHING));
        };
        measure();
        if (typeof ResizeObserver === 'undefined') return;
        let frame = 0;
        const observer = new ResizeObserver(() => {
            cancelAnimationFrame(frame);
            frame = requestAnimationFrame(measure);
        });
        observer.observe(main);
        // Un aviso que sale o se cierra arriba cambia el alto de la página.
        if (main.firstElementChild !== null) observer.observe(main.firstElementChild);
        return () => {
            cancelAnimationFrame(frame);
            observer.disconnect();
        };
    }, [ref]);
    return room;
}
