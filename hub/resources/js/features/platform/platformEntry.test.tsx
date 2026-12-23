import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { createMemoryRouter, RouterProvider, useLocation } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { meQuery } from '@/api/queries';
import type { Me } from '@/api/types';
import { useWorkspace } from '@/hooks/useWorkspace';
import { useUi } from '@/stores/ui';

const post = vi.fn<(...args: unknown[]) => Promise<object>>(() => Promise.resolve({}));
vi.mock('@/lib/browserPush', () => ({ dropBrowserPush: () => Promise.resolve() }));
vi.mock('@/lib/api', async (original) => ({ ...(await original<typeof import('@/lib/api')>()), api: { get: () => new Promise(() => undefined), post: (...args: unknown[]) => post(...args) } }));
vi.mock('./PlatformPage', () => ({
    PlatformPage: () => <p>Panel en {useWorkspace().workspace.locale}</p>,
}));

const { PlatformEntry } = await import('./PlatformEntry');

const me = (over: { admin?: boolean; workspaces?: object[]; twoFactor?: boolean }): Me =>
    ({
        user: { id: 'usr_1', name: 'Laura Gómez', email: 'laura@example.test', locale: 'es-MX', two_factor_enabled: over.twoFactor ?? true, two_factor_pending: false, is_platform_admin: over.admin ?? true },
        workspaces: over.workspaces ?? [],
        require_two_factor: true,
    }) as unknown as Me;

function Where() {
    const { pathname, search } = useLocation();
    return <p>{pathname + search}</p>;
}

function open(who: Me, path = '/plataforma?pestana=doctor') {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: Infinity } } });
    client.setQueryData(meQuery.queryKey, who);
    render(
        <QueryClientProvider client={client}>
            <RouterProvider
                router={createMemoryRouter(
                    [
                        { path: '/plataforma', element: <PlatformEntry /> },
                        { path: '*', element: <Where /> },
                    ],
                    { initialEntries: [path] },
                )}
            />
        </QueryClientProvider>,
    );
}

afterEach(() => {
    cleanup();
    post.mockClear();
    useUi.setState({ lastWorkspaceId: null });
});

describe('/plataforma sin pasar por un negocio (0.84.0, P24)', () => {
    it('con un negocio propio abre el panel de siempre, en la misma pestaña y dentro de su menú', async () => {
        useUi.setState({ lastWorkspaceId: 'ws_2' });
        open(me({ workspaces: [{ id: 'ws_c', status: 'active', support: true, support_via: 'platform' }, { id: 'ws_1', status: 'active' }, { id: 'ws_2', status: 'active' }] }));
        expect(await screen.findByText('/w/ws_2/plataforma?pestana=doctor')).toBeInTheDocument();
    });

    it('sin negocio propio (aunque esté ayudando a un cliente) muestra el panel, con su cuenta y la salida', async () => {
        open(me({ workspaces: [{ id: 'ws_c', status: 'active', support: true, support_via: 'platform' }] }));
        expect(await screen.findByText('Panel en es-MX')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Mi cuenta' })).toHaveAttribute('href', '/cuenta?next=%2Fplataforma');
        expect(screen.getByRole('link', { name: 'Crear un negocio' })).toHaveAttribute('href', '/onboarding');
        await userEvent.click(screen.getByRole('button', { name: 'Cerrar sesión' }));
        expect(post).toHaveBeenCalledWith('/auth/logout');
        expect(await screen.findByText('/login')).toBeInTheDocument();
    });

    it('sin la verificación en dos pasos la pide primero: el servidor no abre el panel sin ella', async () => {
        open(me({ twoFactor: false }));
        expect(await screen.findByText('/seguridad?next=%2Fplataforma%3Fpestana%3Ddoctor&requerido=1')).toBeInTheDocument();
    });

    it('quien no es de la plataforma va a su Inicio', async () => {
        open(me({ admin: false, workspaces: [{ id: 'ws_1', status: 'active' }] }));
        expect(await screen.findByText('/')).toBeInTheDocument();
    });
});
