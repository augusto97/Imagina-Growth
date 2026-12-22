import type Echo from 'laravel-echo';
import { useEffect, useRef, useSyncExternalStore } from 'react';
import { api } from '@/lib/api';
import { reverbConfig } from '@/lib/runtime';

/*
 * Tiempo real con Reverb (hub/CLAUDE.md §13). Solo se conecta si el servidor dio la clave
 * pública de Reverb (`window.igrRuntime`, o VITE_REVERB_* en desarrollo); si no, o si se cae
 * la conexión, las pantallas siguen
 * consultando cada pocos segundos. Los canales privados se autorizan con la sesión
 * de Sanctum en /api/broadcasting/auth (el cliente `api` pone el XSRF).
 *
 * laravel-echo y pusher-js (~26 kB gzip) se bajan con `import()` la primera vez que una pantalla escucha un canal
 * (0.42.0, docs/rendimiento.md): el arranque solo trae este módulo, que la campana de avisos y la bandeja importan
 * para `pollInterval`.
 */

type ReverbEcho = Echo<'reverb'>;
type PresenceChannel = ReturnType<ReverbEcho['join']>;

let echo: Promise<ReverbEcho> | null = null;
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

/** Lo que tarda en volver a quedar suscrito a los canales después de conectarse: lo que llegue antes ya no lo avisa Reverb. */
export const RESUBSCRIBE_MS = 1_000;

/**
 * Al conectarse otra vez (0.78.0: el portátil que vuelve de estar suspendido, un cambio de red), `onBack` pide lo que pudo
 * llegar mientras tanto; antes se veía hasta un minuto después, en la siguiente consulta de respaldo.
 */
export function useRealtimeBack(onBack: () => void): void {
    const live = useRealtimeConnected();
    const before = useRef(live);
    const handler = useRef(onBack);
    useEffect(() => {
        handler.current = onBack;
    }, [onBack]);
    useEffect(() => {
        const back = live && !before.current;
        before.current = live;
        if (!back) return undefined;
        const timer = setTimeout(() => handler.current(), RESUBSCRIBE_MS);
        return () => clearTimeout(timer);
    }, [live]);
}

/**
 * Intervalo de consulta: rápido sin tiempo real, lento con Reverb conectado. Con tiempo real lo nuevo llega por el aviso;
 * esta vuelta es solo el respaldo por si uno se pierde (un minuto desde la 0.72.0: era la mitad de la carga del panel).
 */
export function pollInterval(fastMs: number, slowMs = 60_000): number {
    return connected ? slowMs : fastMs;
}

/** Echo con Reverb, cargado la primera vez que se pide (null si el servidor no dio la clave de Reverb). */
function client(): Promise<ReverbEcho> | null {
    const config = reverbConfig();
    if (config === null) {
        return null;
    }
    if (echo !== null) {
        return echo;
    }
    const loading = Promise.all([import('laravel-echo'), import('pusher-js')]).then(([{ default: EchoClass }, { default: Pusher }]) => {
        const instance: ReverbEcho = new EchoClass({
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
        const connection = instance.connector.pusher.connection;
        connection.bind('state_change', (states: { current: string }) => setConnected(states.current === 'connected'));
        setConnected(connection.state === 'connected');
        return instance;
    });
    // Si el chunk no baja (sin red al cambiar de versión), la próxima pantalla lo vuelve a intentar.
    loading.catch(() => {
        if (echo === loading) echo = null;
    });
    echo = loading;
    return loading;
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
    const pending = client();
    if (pending === null) {
        return null;
    }
    // Echo llega después (import dinámico): lo que se susurra antes de entrar se pierde, como sin conexión, y `here`
    // vuelve a anunciar al entrar.
    let ready: { e: ReverbEcho; presence: PresenceChannel; listeners: (readonly [string, (payload: unknown, meta?: { user_id?: unknown }) => void])[] } | null = null;
    let left = false;
    void pending.then(
        (e) => {
            if (left) {
                return;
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
            ready = { e, presence, listeners };
        },
        () => undefined,
    );
    return {
        whisper: (event, data) => {
            ready?.presence.whisper(event, data);
        },
        leave: () => {
            left = true;
            if (ready === null) {
                return;
            }
            const { e, presence, listeners } = ready;
            listeners.forEach(([event, listener]) => presence.stopListeningForWhisper(event, listener));
            e.leave(channel);
            ready = null;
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
        const pending = channel === null ? null : client();
        if (pending === null || channel === null) {
            return;
        }
        const listener = (payload: unknown) => handler.current(payload);
        let active = true;
        let e: ReverbEcho | null = null;
        void pending.then(
            (ready) => {
                if (!active) {
                    return;
                }
                e = ready;
                ready.private(channel).listen(`.${event}`, listener);
                subscribers.set(channel, (subscribers.get(channel) ?? 0) + 1);
            },
            () => undefined,
        );
        return () => {
            active = false;
            if (e === null) {
                return;
            }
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
