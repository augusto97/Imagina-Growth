import { useEffect, useRef } from 'react';

/** Cuánto espera la letra que sigue a una «g» (ms). */
export const GO_WINDOW_MS = 900;

/** Cuándo se tocó la «g» que espera su letra (0, ninguna). Es una sola para toda la app: la bandeja también la mira. */
let goAt = 0;

/** ¿La próxima letra es de la navegación («g» y una letra)? Los atajos de una letra de cada pantalla no la toman. */
export function goPending(): boolean {
    return goAt > 0 && Date.now() - goAt < GO_WINDOW_MS;
}

/** ¿El foco está en algo donde se escribe? */
export function isTypingTarget(target: EventTarget | null): boolean {
    if (typeof HTMLElement === 'undefined' || !(target instanceof HTMLElement)) return false;
    if (target.isContentEditable) return true;
    if (['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName)) {
        // Una casilla o un interruptor no escriben.
        return !(target instanceof HTMLInputElement && ['checkbox', 'radio', 'button', 'submit', 'range'].includes(target.type));
    }
    const role = target.getAttribute('role');
    return role === 'textbox' || role === 'combobox' || role === 'searchbox';
}

const MODAL = '[role="dialog"][data-state="open"], [role="menu"][data-state="open"], [role="alertdialog"]';

/** ¿Hay un diálogo, un cajón o un menú abiertos? */
export function modalOpen(): boolean {
    return document.querySelector(MODAL) !== null;
}

/** Con un diálogo, un menú o una lista abiertos, las letras son de ellos (escribir busca en un menú, 0.84.0). */
export function overlayOpen(): boolean {
    return document.querySelector(`${MODAL}, [role="listbox"]`) !== null;
}

/**
 * Atajos globales: ⌘K / Ctrl+K abre la paleta, ⌘B / Ctrl+B contrae o expande la barra lateral del escritorio (fuera de
 * los campos de texto, donde suele ser «negrita») y las secuencias «g x» navegan (g h inicio, g c contactos, g s sitios,
 * g e equipo).
 *
 * 0.84.0: después de una «g», la letra que sigue es de la navegación y de nadie más. Se escucha en la fase de captura y
 * no se deja pasar: con un chat abierto, «g e» cerraba el chat y «g t» pausaba la IA. No hay secuencia mientras se
 * escribe ni con un diálogo, un menú o una lista abiertos. `onGo` dice si esa tecla llevó a alguna parte.
 */
export function useShortcuts(handlers: { onPalette: () => void; onGo: (key: string) => boolean; onToggleSidebar?: () => void }): void {
    const { onPalette, onGo, onToggleSidebar } = handlers;
    useEffect(() => {
        const listener = (event: KeyboardEvent) => {
            if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
                event.preventDefault();
                onPalette();
                return;
            }
            if (onToggleSidebar && (event.metaKey || event.ctrlKey) && !event.altKey && !event.shiftKey && event.key.toLowerCase() === 'b' && !isTypingTarget(event.target)) {
                event.preventDefault();
                onToggleSidebar();
            }
        };
        window.addEventListener('keydown', listener);
        return () => window.removeEventListener('keydown', listener);
    }, [onPalette, onToggleSidebar]);

    // El oyente de la «g» se pone una sola vez: si se volviera a poner entre las dos teclas, la letra caería en el chat.
    const go = useRef(onGo);
    useEffect(() => {
        go.current = onGo;
    });
    useEffect(() => {
        const listener = (event: KeyboardEvent) => {
            // Una mayúscula se escribe con Shift: tocarla sola no cancela la «g».
            if (event.isComposing || event.repeat || event.key === 'Shift') return;
            const pending = goPending();
            goAt = 0;
            if (event.metaKey || event.ctrlKey || event.altKey || isTypingTarget(event.target) || overlayOpen()) return;
            const key = event.key.toLowerCase();
            if (pending && /^\p{L}$/u.test(key)) {
                event.preventDefault();
                event.stopImmediatePropagation();
                // «g g» sin una pantalla para esa tecla: la segunda «g» empieza de nuevo.
                if (!go.current(key) && key === 'g') goAt = Date.now();
                return;
            }
            if (key === 'g') goAt = Date.now();
        };
        window.addEventListener('keydown', listener, true);
        return () => {
            goAt = 0;
            window.removeEventListener('keydown', listener, true);
        };
    }, []);
}
