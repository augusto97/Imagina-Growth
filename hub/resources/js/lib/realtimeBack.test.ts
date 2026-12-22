import { act, renderHook, waitFor } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';

/* Al volver la conexión con Reverb se pide lo que llegó durante el corte (0.78.0). */

let onState: ((s: { current: string }) => void) | null = null;
vi.mock('pusher-js', () => ({ default: vi.fn() }));
vi.mock('laravel-echo', () => ({
    default: class {
        connector = { pusher: { connection: { state: 'connected', bind: (_: string, cb: (s: { current: string }) => void) => void (onState = cb) } } };
        private() {
            return { listen: () => undefined, stopListening: () => undefined };
        }
        leave() {
            return undefined;
        }
    },
}));
vi.mock('@/lib/runtime', () => ({ reverbConfig: () => ({ key: 'k', host: 'h', port: 443, scheme: 'https' }) }));

afterEach(() => vi.useRealTimers());

it('avisa una vez por cada corte, cuando el canal ya volvió a quedar suscrito', async () => {
    const { RESUBSCRIBE_MS, isRealtimeConnected, usePrivateChannel, useRealtimeBack } = await import('./realtime');
    renderHook(() => usePrivateChannel('workspace.ws_x.inbox', 'inbox.updated', () => undefined));
    await waitFor(() => expect(isRealtimeConnected()).toBe(true));

    const onBack = vi.fn();
    renderHook(() => useRealtimeBack(onBack));
    vi.useFakeTimers();
    act(() => void vi.advanceTimersByTime(5_000));
    expect(onBack).not.toHaveBeenCalled(); // ya estaba conectada

    act(() => onState?.({ current: 'unavailable' }));
    act(() => onState?.({ current: 'connected' }));
    expect(onBack).not.toHaveBeenCalled();
    act(() => void vi.advanceTimersByTime(RESUBSCRIBE_MS));
    expect(onBack).toHaveBeenCalledOnce();
});
