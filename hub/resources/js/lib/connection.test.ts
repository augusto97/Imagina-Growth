import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/lib/api';
import { useStatus } from '@/stores/status';
import { checkConnection, isUnreachable, watchNetwork } from './connection';

const network = vi.fn<typeof fetch>();
beforeEach(() => {
    vi.useFakeTimers();
    vi.stubGlobal('fetch', network);
    useStatus.setState({ offline: false });
});
afterEach(async () => {
    network.mockResolvedValue(new Response(null, { status: 200 }));
    await vi.advanceTimersByTimeAsync(20_000);
    vi.useRealTimers();
    vi.unstubAllGlobals();
    vi.clearAllMocks();
});

describe('¿hay conexión con la plataforma?', () => {
    it('si el servidor responde no dice nada; si no, lo dice y sigue intentando cada vez más espaciado', async () => {
        network.mockResolvedValueOnce(new Response(null, { status: 200 }));
        expect(await checkConnection()).toBe(true);
        expect(useStatus.getState().offline).toBe(false);

        network.mockResolvedValue(new Response(null, { status: 502 }));
        expect(await checkConnection()).toBe(false);
        expect(useStatus.getState().offline).toBe(true);
        await vi.advanceTimersByTimeAsync(3_000);
        expect(network).toHaveBeenCalledTimes(3);
        await vi.advanceTimersByTimeAsync(3_000);
        expect(network).toHaveBeenCalledTimes(3); // la segunda espera es de 4,5 s
        network.mockResolvedValue(new Response(null, { status: 200 }));
        await vi.advanceTimersByTimeAsync(1_500);
        expect(useStatus.getState().offline).toBe(false);
        await vi.advanceTimersByTimeAsync(60_000);
        expect(network).toHaveBeenCalledTimes(4); // ya no pregunta
    });

    it('sin red ni siquiera pregunta, y el navegador avisa cuando vuelve', async () => {
        const online = vi.spyOn(navigator, 'onLine', 'get').mockReturnValue(false);
        const target = new EventTarget();
        watchNetwork(target);
        target.dispatchEvent(new Event('offline'));
        await vi.advanceTimersByTimeAsync(0);
        expect(useStatus.getState().offline).toBe(true);
        expect(network).not.toHaveBeenCalled();
        online.mockReturnValue(true);
        network.mockResolvedValue(new Response(null, { status: 200 }));
        target.dispatchEvent(new Event('online'));
        await vi.advanceTimersByTimeAsync(0);
        expect(useStatus.getState().offline).toBe(false);
        online.mockRestore();
    });

    it('distingue lo que no llegó a la app de un error de la app', () => {
        expect(isUnreachable(new ApiError(0, 'network', ''))).toBe(true);
        expect(isUnreachable(new ApiError(502, 'server', '', {}, '<html>'))).toBe(true);
        expect(isUnreachable(new ApiError(503, 'server', '', {}, ''))).toBe(true);
        expect(isUnreachable(new ApiError(503, 'ai_off', 'La IA está en pausa.', {}, { message: 'La IA está en pausa.' }))).toBe(false);
        expect(isUnreachable(new ApiError(500, 'server', '', {}, {}))).toBe(false);
        expect(isUnreachable(new Error('x'))).toBe(false);
    });
});
