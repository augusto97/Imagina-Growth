import { useSyncExternalStore } from 'react';

/*
 * El reloj de los textos con tiempo (0.84.0): «hace 7 minutos» o «esperando 12 min» se calculan al pintar, y una fila
 * que no cambia no se vuelve a pintar, así que se quedaban congelados hasta recargar. Quien usa `useNow` se repinta una
 * vez por minuto. Hay un solo temporizador para toda la app y solo corre mientras alguien lo usa; al volver a la pestaña
 * se pone al día de inmediato (el navegador frena los temporizadores de una pestaña escondida).
 */
const EVERY_MS = 60_000;

const listeners = new Set<() => void>();
let ticks = 0;
let last = 0;
let timer: number | undefined;

function tick(): void {
    ticks += 1;
    last = Date.now();
    for (const listener of [...listeners]) listener();
}

function onVisible(): void {
    if (document.visibilityState === 'visible' && Date.now() - last >= EVERY_MS / 2) tick();
}

function subscribe(listener: () => void): () => void {
    listeners.add(listener);
    if (listeners.size === 1) {
        last = Date.now();
        timer = window.setInterval(tick, EVERY_MS);
        document.addEventListener('visibilitychange', onVisible);
    }
    return () => {
        listeners.delete(listener);
        if (listeners.size > 0) return;
        window.clearInterval(timer);
        document.removeEventListener('visibilitychange', onVisible);
    };
}

const snapshot = () => ticks;

/** La hora de ahora; el componente se vuelve a pintar cada minuto. */
export function useNow(): Date {
    useSyncExternalStore(subscribe, snapshot, snapshot);
    return new Date();
}
