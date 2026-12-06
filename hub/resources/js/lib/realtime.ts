import Echo from 'laravel-echo';
import Pusher from 'pusher-js';
import { useEffect, useRef, useSyncExternalStore } from 'react';
import { api } from '@/lib/api';
import { reverbConfig } from '@/lib/runtime';

/*
 * Tiempo real con Reverb (hub/CLAUDE.md §13). Solo se conecta si el servidor dio la clave
 * pública de Reverb (`window.igrRuntime`, o VITE_REVERB_* en desarrollo); si no, o si se cae
 * la conexión, las pantallas siguen
 * consultando cada pocos segundos. Los canales privados se autorizan con la sesión
 * de Sanctum en /api/broadcasting/auth (el cliente `api` pone el XSRF).
 */

let echo: Echo<'reverb'> | null = null;
let connected = false;
/** Cuántos componentes escuchan cada canal: solo se sale del canal cuando el último deja de escucharlo. */
const subscribers = new Map<string, number>();
const listeners = new Set<() => void>();

function setConnected(value: boolean): void {
    if (connected !== value) {
        connected = value;
        listeners.forEach((l) => l());
    }
}

export function realtimeConfigured(): boolean {
    return reverbConfig() !== null;
}

/** ¿Hay conexión viva con Reverb? (para alargar la consulta periódica). */
export function isRealtimeConnected(): boolean {
    return connected;
}

export function useRealtimeConnected(): boolean {
    return useSyncExternalStore(
        (cb) => {
            listeners.add(cb);
            return () => listeners.delete(cb);
        },
        () => connected,
    );
}

/** Intervalo de consulta: rápido sin tiempo real, lento con Reverb conectado. */
export function pollInterval(fastMs: number, slowMs = 30_000): number {
    return connected ? slowMs : fastMs;
}

function client(): Echo<'reverb'> | null {
    const config = reverbConfig();
    if (config === null) {
        return null;
    }
    if (echo === null) {
        echo = new Echo({
            broadcaster: 'reverb',
            Pusher,
            key: config.key,
            wsHost: config.host,
            wsPort: config.port,
            wssPort: config.port,
            forceTLS: config.scheme === 'https',
            enabledTransports: ['ws', 'wss'],
            authorizer: (channel: { name: string }) => ({
                authorize: (socketId: string, callback: (error: Error | null, data: { auth: string } | null) => void) => {
                    api.post<{ auth: string }>('/api/broadcasting/auth', { socket_id: socketId, channel_name: channel.name })
                        .then((data) => callback(null, data))
                        .catch((error: unknown) => callback(error instanceof Error ? error : new Error('auth'), null));
                },
            }),
        });
        const connection = echo.connector.pusher.connection;
        connection.bind('state_change', (states: { current: string }) => setConnected(states.current === 'connected'));
        setConnected(connection.state === 'connected');
    }
    return echo;
}

export interface PresenceHandlers<M> {
    /** Quiénes están en el canal al entrar. */
    here: (members: M[]) => void;
    joining: (member: M) => void;
    leaving: (member: M) => void;
    /** Un aviso de otra persona (`whisper`): el evento, lo que trae y quién lo manda según Reverb (si lo dice). */
    whisper: (event: string, payload: unknown, userId: string | null) => void;
}

export interface PresenceHandle {
    whisper: (event: string, data: Record<string, unknown>) => void;
    leave: () => void;
}

/**
 * Entra a un canal de presencia (0.19.0, `presence-…`): quién está y avisos entre navegadores (`whisper`) que no pasan
 * por el hub. `channel` sin el prefijo. Sin Reverb devuelve null y la pantalla sigue sin presencia.
 */
export function joinPresence<M>(channel: string, events: readonly string[], handlers: PresenceHandlers<M>): PresenceHandle | null {
    const e = client();
    if (e === null) {
        return null;
    }
    const presence = e.join(channel);
    presence.here((members: M[]) => handlers.here(members));
    presence.joining((member: M) => handlers.joining(member));
    presence.leaving((member: M) => handlers.leaving(member));
    const listeners = events.map((event) => {
        const listener = (payload: unknown, meta?: { user_id?: unknown }) => handlers.whisper(event, payload, typeof meta?.user_id === 'string' ? meta.user_id : null);
        presence.listenForWhisper(event, listener);
        return [event, listener] as const;
    });
    return {
        whisper: (event, data) => {
            presence.whisper(event, data);
        },
        leave: () => {
            listeners.forEach(([event, listener]) => presence.stopListeningForWhisper(event, listener));
            e.leave(channel);
        },
    };
}

/**
 * Escucha un evento de un canal privado mientras el componente está montado.
 * `channel` sin el prefijo `private-` (p. ej. `workspace.ws_….inbox`). Varios componentes pueden escuchar el mismo canal.
 */
export function usePrivateChannel(channel: string | null, event: string, onEvent: (payload: unknown) => void): void {
    const handler = useRef(onEvent);
    useEffect(() => {
        handler.current = onEvent;
    }, [onEvent]);
    useEffect(() => {
        const e = channel === null ? null : client();
        if (e === null || channel === null) {
            return;
        }
        const listener = (payload: unknown) => handler.current(payload);
        e.private(channel).listen(`.${event}`, listener);
        subscribers.set(channel, (subscribers.get(channel) ?? 0) + 1);
        return () => {
            e.private(channel).stopListening(`.${event}`, listener);
            // El aviso de la bandeja (en toda la app) y la bandeja escuchan el mismo canal: salir del canal al cerrar la
            // bandeja dejaría sin avisos al resto de la app.
            const left = (subscribers.get(channel) ?? 1) - 1;
            if (left <= 0) {
                subscribers.delete(channel);
                e.leave(channel);
            } else {
                subscribers.set(channel, left);
            }
        };
    }, [channel, event]);
}
