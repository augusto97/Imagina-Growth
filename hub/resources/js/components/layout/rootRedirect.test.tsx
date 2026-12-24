import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { createMemoryRouter, RouterProvider, useLocation } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';
import { meQuery } from '@/api/queries';
import type { Me } from '@/api/types';
import { useUi } from '@/stores/ui';
import { needsTwoFactor, RootRedirect } from './guards';

const me = {
    user: { id: 'usr_1', name: 'Laura', email: 'laura@example.test', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [
        { id: 'ws_1', status: 'active' },
        { id: 'ws_2', status: 'active' },
    ],
    require_two_factor: false,
} as unknown as Me;

function Where() {
    const { pathname, search } = useLocation();
    return <p>{pathname + search}</p>;
}

afterEach(() => {
    cleanup();
    useUi.setState({ lastWorkspaceId: null });
});

describe('/bandeja (el aviso del celular que llegó sin datos, 0.77.0)', () => {
    it('abre la bandeja del último negocio, y la raíz sigue yendo al Inicio', async () => {
        useUi.setState({ lastWorkspaceId: 'ws_2' });
        const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: Infinity } } });
        client.setQueryData(meQuery.queryKey, me);
        const go = (path: string) => {
            const router = createMemoryRouter(
                [
                    { path: '/', element: <RootRedirect /> },
                    { path: '/bandeja', element: <RootRedirect to="bandeja" /> },
                    { path: '/celular', element: <RootRedirect to="celular" /> },
                    { path: '*', element: <Where /> },
                ],
                { initialEntries: [path] },
            );
            render(
                <QueryClientProvider client={client}>
                    <RouterProvider router={router} />
                </QueryClientProvider>,
            );
        };
        go('/bandeja');
        expect(await screen.findByText('/w/ws_2/bandeja')).toBeInTheDocument();
        cleanup();
        // La dirección corta de «App en el celular» (0.85.0): la del QR y la que se manda al equipo.
        go('/celular');
        expect(await screen.findByText('/w/ws_2/celular')).toBeInTheDocument();
        cleanup();
        go('/');
        expect(await screen.findByText('/w/ws_2')).toBeInTheDocument();
        cleanup();
        // El enlace para conectar una cuenta venció (0.81.0): se dice en Conexiones, no se queda callado en Inicio.
        go('/?conexion=invalida');
        expect(await screen.findByText('/w/ws_2/conexiones?conexion=invalida')).toBeInTheDocument();
    });
});

describe('quien administra la plataforma y no tiene negocio propio (0.84.0, P24)', () => {
    it('entra a su panel, no a «Creemos tu espacio de trabajo»', async () => {
        const go = (workspaces: object[]) => {
            const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: Infinity } } });
            client.setQueryData(meQuery.queryKey, { ...me, user: { ...me.user, is_platform_admin: true }, workspaces } as unknown as Me);
            const router = createMemoryRouter(
                [
                    { path: '/', element: <RootRedirect /> },
                    { path: '*', element: <Where /> },
                ],
                { initialEntries: ['/'] },
            );
            render(
                <QueryClientProvider client={client}>
                    <RouterProvider router={router} />
                </QueryClientProvider>,
            );
        };
        go([]);
        expect(await screen.findByText('/plataforma')).toBeInTheDocument();
        cleanup();
        // Solo está dentro de un cliente como soporte: tampoco es su negocio.
        go([{ id: 'ws_c', status: 'active', support: true, support_via: 'platform' }]);
        expect(await screen.findByText('/plataforma')).toBeInTheDocument();
        cleanup();
        go([{ id: 'ws_1', status: 'active' }]);
        expect(await screen.findByText('/w/ws_1')).toBeInTheDocument();
    });
});

describe('verificación restablecida por la plataforma (0.81.0)', () => {
    it('la pide otra vez aunque el rol no la exija', () => {
        expect(needsTwoFactor(me, false)).toBe(false);
        expect(needsTwoFactor({ ...me, user: { ...me.user, two_factor_enabled: false, two_factor_reset: true } }, false)).toBe(true);
    });
});
