import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { useStatus } from '@/stores/status';
import { isMissingPart, loadPart, setDestination } from './deployRecovery';

const missing = () => new TypeError('Failed to fetch dynamically imported module: /build/assets/ContactsPage-abc.js');
const network = vi.fn<typeof fetch>();
const reload = vi.fn();
const assign = vi.fn();
const settled = async (p: Promise<unknown>) => {
    let done = false;
    void p.then(
        () => (done = true),
        () => (done = true),
    );
    await vi.advanceTimersByTimeAsync(0);
    return done;
};

beforeEach(() => {
    vi.useFakeTimers({ now: new Date('2026-12-23T10:00:00-05:00') });
    vi.stubGlobal('fetch', network);
    vi.stubGlobal('location', { pathname: '/w/ws_1/bandeja', search: '?chat=cnv_1', reload, assign });
    network.mockResolvedValue(new Response(null, { status: 200 }));
    window.sessionStorage.clear();
    useStatus.setState({ offline: false, outdated: false });
    setDestination(() => null);
});
afterEach(async () => {
    // Que no quede una espera de conexión de una prueba a otra.
    network.mockResolvedValue(new Response(null, { status: 200 }));
    await vi.advanceTimersByTimeAsync(20_000);
    vi.useRealTimers();
    vi.unstubAllGlobals();
    vi.clearAllMocks();
});

describe('una pantalla que no llega', () => {
    it('sin conexión no recarga: espera, lo dice y la baja sola cuando vuelve', async () => {
        network.mockRejectedValue(new TypeError('Failed to fetch'));
        const load = vi.fn().mockRejectedValueOnce(missing()).mockResolvedValue('pantalla');
        const part = loadPart(load);
        expect(await settled(part)).toBe(false);
        expect(useStatus.getState().offline).toBe(true);
        expect(reload).not.toHaveBeenCalled();
        expect(load).toHaveBeenCalledTimes(1);

        network.mockResolvedValue(new Response(null, { status: 200 }));
        await vi.advanceTimersByTimeAsync(3_000);
        await expect(part).resolves.toBe('pantalla');
        expect(useStatus.getState().offline).toBe(false);
        expect(reload).not.toHaveBeenCalled();
    });

    it('con conexión es otra versión: recarga una vez, yendo a donde la persona iba', async () => {
        setDestination(() => '/w/ws_1/contactos?vista=mias');
        const part = loadPart(vi.fn().mockRejectedValue(missing()));
        expect(await settled(part)).toBe(false);
        expect(assign).toHaveBeenCalledWith('/w/ws_1/contactos?vista=mias');
        expect(reload).not.toHaveBeenCalled();

        // Recargó y sigue faltando: no entra en un bucle, sale la página de error.
        await expect(loadPart(vi.fn().mockRejectedValue(missing()))).rejects.toThrow('ContactsPage');
        expect(assign).toHaveBeenCalledTimes(1);

        // Pasado un rato, otra actualización puede volver a recargar. Sin destino, la misma pantalla.
        vi.setSystemTime(new Date('2026-12-23T10:05:00-05:00'));
        setDestination(() => null);
        await settled(loadPart(vi.fn().mockRejectedValue(missing())));
        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('con algo sin guardar no recarga: avisa que hay una versión nueva y no quita la pantalla', async () => {
        const keep = (e: Event) => e.preventDefault();
        window.addEventListener('beforeunload', keep);
        const part = loadPart(vi.fn().mockRejectedValue(missing()));
        expect(await settled(part)).toBe(false);
        window.removeEventListener('beforeunload', keep);
        expect(useStatus.getState().outdated).toBe(true);
        expect(reload).not.toHaveBeenCalled();
        expect(assign).not.toHaveBeenCalled();
    });

    it('la pantalla y sus textos fallan a la vez y se decide una sola vez', async () => {
        const both = Promise.all([loadPart(vi.fn().mockRejectedValue(missing())), loadPart(vi.fn().mockRejectedValue(missing()))]);
        await settled(both);
        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('un error de la pantalla misma sigue siendo un error, y cada navegador dice a su manera que faltó un archivo', async () => {
        await expect(loadPart(() => Promise.reject(new Error('x is undefined')))).rejects.toThrow('x is undefined');
        expect(network).not.toHaveBeenCalled();
        for (const message of ['Failed to fetch dynamically imported module: /a.js', 'error loading dynamically imported module: /a.js', 'Importing a module script failed.', 'Unable to preload CSS for /build/assets/a.css']) {
            expect(isMissingPart(new TypeError(message)), message).toBe(true);
        }
        expect(isMissingPart(new Error('No tienes permiso'))).toBe(false);
    });
});
