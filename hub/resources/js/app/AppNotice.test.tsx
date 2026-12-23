import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { keys } from '@/api/queries';
import type { Me } from '@/api/types';

const reload = vi.fn();
const network = vi.fn<typeof fetch>();
const me = (version: string) => ({ user: { id: 'usr_1' }, workspaces: [], require_two_factor: false, version }) as unknown as Me;

async function show(openedWith: string | null) {
    vi.resetModules(); // la versión con la que se abrió se recuerda en el módulo
    window.igrRuntime = { version: openedWith };
    const { AppNotice } = await import('./AppNotice');
    const qc = new QueryClient();
    qc.setQueryData(keys.me, me(openedWith ?? '0.84.0'));
    render(
        <QueryClientProvider client={qc}>
            <AppNotice />
        </QueryClientProvider>,
    );
    const { useStatus } = await import('@/stores/status');
    return {
        useStatus,
        publish: (version: string) =>
            act(async () => {
                qc.setQueryData(keys.me, me(version));
                await new Promise((r) => setTimeout(r, 20)); // la caché avisa a la pantalla en el siguiente turno
            }),
    };
}

beforeEach(() => {
    vi.stubGlobal('fetch', network);
    vi.stubGlobal('location', { pathname: '/', search: '', reload, assign: vi.fn() });
});
afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
    vi.clearAllMocks();
    delete window.igrRuntime;
});

describe('los avisos de la app', () => {
    it('no dice nada mientras todo está bien', async () => {
        await show('0.84.0');
        expect(screen.queryByRole('status')).not.toBeInTheDocument();
    });

    it('con otra versión publicada ofrece actualizar, sin recargar sola, y se puede dejar para después', async () => {
        const user = userEvent.setup();
        const app = await show('0.84.0');
        await app.publish('0.85.0');
        expect(screen.getByRole('status')).toHaveTextContent('Hay una versión nueva');
        expect(reload).not.toHaveBeenCalled();
        await user.click(screen.getByRole('button', { name: 'Más tarde' }));
        expect(screen.queryByRole('status')).not.toBeInTheDocument();
        // Otra más: se vuelve a decir.
        await app.publish('0.86.0');
        await user.click(screen.getByRole('button', { name: 'Actualizar' }));
        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('quien abrió la página sin sesión también se entera', async () => {
        const app = await show(null);
        expect(screen.queryByRole('status')).not.toBeInTheDocument();
        await app.publish('0.85.0');
        expect(screen.getByRole('status')).toHaveTextContent('Hay una versión nueva');
    });

    it('sin conexión lo dice, deja reintentar y se quita solo al volver', async () => {
        const user = userEvent.setup();
        const { useStatus } = await show('0.84.0');
        act(() => useStatus.setState({ offline: true, outdated: true }));
        expect(screen.getByRole('status')).toHaveTextContent('Sin conexión');
        expect(screen.queryByText('Hay una versión nueva')).not.toBeInTheDocument();
        network.mockResolvedValue(new Response(null, { status: 200 }));
        await user.click(screen.getByRole('button', { name: 'Reintentar' }));
        expect(await screen.findByText('Hay una versión nueva')).toBeInTheDocument();
        expect(screen.queryByText(/Sin conexión/)).not.toBeInTheDocument();
    });
});
