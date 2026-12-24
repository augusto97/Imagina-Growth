import { useEffect, useRef } from 'react';
import { useKeyboardUse } from './useKeyboardUse';

/**
 * Con el teclado, cuando lo que se tocó desaparece (una tarjeta que cambió de columna, una tarea que ya se hizo), el foco pasa a lo que sigue en vez
 * de caer al comienzo de la página (0.92.0). `shown` es lo que se ve: cuando cambia, y si el foco quedó en nada, va a lo que encuentre `find`.
 */
export function useFollowFocus(shown: unknown): (find: () => HTMLElement | null) => void {
    const keyboard = useKeyboardUse();
    const next = useRef<(() => HTMLElement | null) | null>(null);
    useEffect(() => {
        const find = next.current;
        next.current = null;
        if (find === null) return;
        // Después de lo que se cierra a la vez (un menú), que todavía intenta devolver el foco a un botón que ya no está.
        window.setTimeout(() => {
            if (document.activeElement === null || document.activeElement === document.body) find()?.focus();
        }, 0);
    }, [shown]);
    return (find) => {
        if (keyboard) next.current = find;
    };
}
