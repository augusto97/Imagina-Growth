import { useEffect, useRef, useSyncExternalStore } from 'react';
import { usePresence } from './api';

/*
 * «Disponible» (0.78.0): la elección vive en el navegador, por negocio, y se avisa al hub desde **cualquier** pantalla de la
 * app (`InboxHost`). Antes solo avisaba la Bandeja: al pasar a Tableros o a Contactos se dejaba de recibir chats y
 * llamadas a los 2 minutos, con el interruptor todavía encendido.
 */

/** Menos de un minuto: con la pestaña en segundo plano el navegador revisa los relojes una vez por minuto, y la marca vence a los 2. */
export const HEARTBEAT_MS = 45_000;

const key = (ws: string) => `igr:inbox:available:${ws}`;
const listeners = new Set<() => void>();

function subscribe(onChange: () => void): () => void {
    listeners.add(onChange);
    // También si se cambió en otra pestaña: si no, esa la apaga y esta la vuelve a encender.
    window.addEventListener('storage', onChange);
    return () => {
        listeners.delete(onChange);
        window.removeEventListener('storage', onChange);
    };
}

export function useAvailable(ws: string): boolean {
    return useSyncExternalStore(subscribe, () => localStorage.getItem(key(ws)) === '1');
}

export function setAvailable(ws: string, available: boolean): void {
    localStorage.setItem(key(ws), available ? '1' : '0');
    listeners.forEach((l) => l());
}

/** Mientras la persona está «Disponible», lo avisa cada poco; al apagarlo, lo avisa una vez. */
export function useAvailabilityHeartbeat(ws: string): void {
    const available = useAvailable(ws);
    const { mutate } = usePresence(ws);
    const told = useRef<string | null>(null);
    useEffect(() => {
        if (!available) {
            // Al entrar sin estar disponible no hay nada que avisar.
            if (told.current === ws) mutate(false);
            told.current = null;
            return undefined;
        }
        told.current = ws;
        mutate(true);
        const timer = window.setInterval(() => mutate(true), HEARTBEAT_MS);
        // El celular duerme los relojes: al volver a la app se avisa enseguida.
        const wake = () => {
            if (document.visibilityState === 'visible') mutate(true);
        };
        document.addEventListener('visibilitychange', wake);
        return () => {
            window.clearInterval(timer);
            document.removeEventListener('visibilitychange', wake);
        };
    }, [ws, available, mutate]);
}
