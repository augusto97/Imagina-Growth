import { act, renderHook } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';

/*
 * «Conectado» es que los avisos sí llegan (0.84.0, auditoría C13). Antes bastaba el websocket: si el permiso del canal fallaba una
 * vez (el hub ocupado, una actualización), el panel se quedaba sin avisos en vivo, no lo decía y consultaba cada minuto.
 */

type Handler = (data?: unknown) => void;
type Authorizer = (channel: { name: string }) => { authorize: (socket: string, callback: (error: Error | null, data: unknown) => void) => void };

/** Lo que hace pusher-js con los canales: pide el permiso al suscribirse y avisa si quedó o si falló. */
class FakePusher {
    static last: FakePusher;
    channels = new Map<string, { name: string; handlers: Map<string, Set<Handler>>; pending: boolean; subscribed: boolean }>();
    private state: Handler[] = [];
    connection = {
        state: 'connected',
        bind: (_: string, cb: Handler) => void this.state.push(cb),
    };
    constructor(
        _key: string,
        private options: { authorizer: Authorizer },
    ) {
        FakePusher.last = this;
    }
    subscribe(name: string) {
        const channel = this.channels.get(name) ?? { name, handlers: new Map<string, Set<Handler>>(), pending: false, subscribed: false };
        this.channels.set(name, channel);
        if (!channel.pending && !channel.subscribed && this.connection.state === 'connected') {
            channel.pending = true;
            this.options.authorizer(channel).authorize('1.1', (error) => {
                channel.pending = false;
                if (error === null) channel.subscribed = true;
                this.emit(name, error === null ? 'pusher:subscription_succeeded' : 'pusher:subscription_error');
            });
        }
        return this.api(name);
    }
    channel(name: string) {
        return this.api(name);
    }
    unsubscribe(name: string) {
        this.channels.delete(name);
    }
    emit(name: string, event: string, data?: unknown) {
        [...(this.channels.get(name)?.handlers.get(event) ?? [])].forEach((cb) => cb(data));
    }
    /** Se cae o vuelve la conexión: al volver, pusher-js se suscribe otra vez a todos. */
    go(current: string) {
        this.connection.state = current;
        if (current !== 'connected') this.channels.forEach((c) => (c.subscribed = false));
        this.state.forEach((cb) => cb({ current }));
        if (current === 'connected') [...this.channels.keys()].forEach((name) => this.subscribe(name));
    }
    private api(name: string) {
        const handlers = () => this.channels.get(name)?.handlers ?? new Map<string, Set<Handler>>();
        return {
            bind: (event: string, cb: Handler) => void handlers().set(event, (handlers().get(event) ?? new Set()).add(cb)),
            unbind: (event: string, cb: Handler) => void handlers().get(event)?.delete(cb),
        };
    }
}

vi.mock('pusher-js', () => ({ default: FakePusher }));
vi.mock('@/lib/runtime', () => ({ reverbConfig: () => ({ key: 'k', host: 'h', port: 443, scheme: 'https' }) }));

const CHANNEL = 'workspace.ws_x.inbox';
let answers: number[];
let asked: number;
let grant: (() => void) | null;

/** Reverb conectado y escuchando el canal; `answers` es lo que contesta el hub al pedir el permiso, en orden (el último se repite). */
async function listen(channel = CHANNEL) {
    const realtime = await import('./realtime');
    const hook = renderHook(() => realtime.usePrivateChannel(channel, 'inbox.updated', () => undefined));
    // Echo y pusher-js llegan con `import()` (ya bajados: solo faltan unas vueltas).
    for (let i = 0; i < 20 && asked === 0; i++) await act(() => vi.advanceTimersByTimeAsync(0));
    return { realtime, ...hook };
}

beforeEach(async () => {
    // Cada caso con su propia conexión: el módulo guarda una sola para toda la app.
    vi.resetModules();
    const [{ api, ApiError }] = await Promise.all([import('@/lib/api'), import('laravel-echo'), import('pusher-js'), import('./realtime')]);
    vi.useFakeTimers();
    vi.spyOn(Math, 'random').mockReturnValue(0);
    asked = 0;
    answers = [200];
    vi.spyOn(api, 'post').mockImplementation(() => {
        const answer = answers[Math.min(asked, answers.length - 1)] ?? 500;
        asked += 1;
        // 0: el permiso queda pendiente hasta `grant()`.
        if (answer === 0) return new Promise((done) => (grant = () => done({ auth: 'k:firma' })));
        return answer === 200 ? Promise.resolve({ auth: 'k:firma' }) : Promise.reject(new ApiError(answer, 'server', 'no'));
    });
});
afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
});

const pass = (ms: number) => act(() => vi.advanceTimersByTimeAsync(ms));

it('con el canal suscrito está conectado y la consulta va despacio', async () => {
    const { realtime } = await listen();
    expect(realtime.isRealtimeConnected()).toBe(true);
    expect(realtime.pollInterval(5_000)).toBe(60_000);
    expect(asked).toBe(1);
});

it('si el permiso falla, no está conectado: consulta rápido y lo vuelve a pedir hasta que queda', async () => {
    answers = [503, 503, 200];
    const { realtime } = await listen();
    expect(realtime.isRealtimeConnected()).toBe(false);
    expect(realtime.pollInterval(5_000)).toBe(5_000);

    await pass(2_000);
    expect(asked).toBe(2);
    expect(realtime.isRealtimeConnected()).toBe(false);
    await pass(2_000);
    expect(asked).toBe(2); // la segunda espera es más larga
    await pass(2_000);
    expect(asked).toBe(3);
    expect(realtime.isRealtimeConnected()).toBe(true);
    await pass(120_000);
    expect(asked).toBe(3);
});

it('espera cada vez más, hasta medio minuto; si el hub dijo que no, cinco', async () => {
    const { realtime } = await listen();
    expect([1, 2, 3, 4, 5, 9].map((n) => realtime.channelRetryMs(n, 503))).toEqual([2_000, 4_000, 8_000, 16_000, 30_000, 30_000]);
    expect(realtime.channelRetryMs(1, 403)).toBe(300_000);
});

it('un permiso que no llega en diez segundos cuenta como sin avisos, y al llegar vuelve', async () => {
    answers = [0];
    const { realtime } = await listen();
    await pass(9_000);
    expect(realtime.isRealtimeConnected()).toBe(true);
    await pass(1_500);
    expect(realtime.isRealtimeConnected()).toBe(false);
    await act(async () => {
        grant?.();
        await vi.advanceTimersByTimeAsync(0);
    });
    expect(realtime.isRealtimeConnected()).toBe(true);
});

it('salir del canal que falla deja de pedirlo y no cuenta para los demás', async () => {
    answers = [503];
    const { realtime, unmount } = await listen();
    expect(realtime.isRealtimeConnected()).toBe(false);
    unmount();
    expect(realtime.isRealtimeConnected()).toBe(true);
    await pass(60_000);
    expect(asked).toBe(1);
});

it('si la conexión se cae y al volver el permiso falla, también lo repite', async () => {
    const { realtime } = await listen();
    answers = [200, 503, 200];
    act(() => FakePusher.last.go('unavailable'));
    expect(realtime.isRealtimeConnected()).toBe(false);
    act(() => FakePusher.last.go('connected'));
    await pass(0);
    expect(asked).toBe(2);
    expect(realtime.isRealtimeConnected()).toBe(false);
    await pass(2_000);
    expect(realtime.isRealtimeConnected()).toBe(true);
});

it('dentro de una pantalla, el ritmo cambia en el momento en que falla o vuelve', async () => {
    answers = [503, 200];
    const realtime = await import('./realtime');
    const poll = renderHook(() => realtime.usePollInterval(4_000, 30_000));
    expect(poll.result.current).toBe(4_000);
    await listen();
    expect(poll.result.current).toBe(4_000);
    await pass(2_000);
    expect(poll.result.current).toBe(30_000);
});
