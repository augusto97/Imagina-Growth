import { useSyncExternalStore } from 'react';
import { isTypingTarget } from './useShortcuts';

/** ¿Lo último que se usó para moverse fue el teclado? (Escribir en un campo no cuenta.) */
let keyboard = false;
const listeners = new Set<() => void>();

function change(next: boolean): void {
    if (keyboard === next) return;
    keyboard = next;
    for (const listener of listeners) listener();
}

const onKey = (e: KeyboardEvent) => {
    if (e.key === 'Tab' || !isTypingTarget(e.target)) change(true);
};
const onPointer = () => change(false);

function subscribe(listener: () => void): () => void {
    if (listeners.size === 0) {
        window.addEventListener('keydown', onKey, true);
        window.addEventListener('pointerdown', onPointer, true);
    }
    listeners.add(listener);
    return () => {
        listeners.delete(listener);
        if (listeners.size > 0) return;
        window.removeEventListener('keydown', onKey, true);
        window.removeEventListener('pointerdown', onPointer, true);
    };
}

/** Para mostrar la pista de una tecla solo a quien le sirve: quien se mueve con el teclado. */
export function useKeyboardUse(): boolean {
    return useSyncExternalStore(subscribe, () => keyboard);
}
