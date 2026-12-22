import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { createMemoryRouter, RouterProvider, useLocation } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';
import { meQuery } from '@/api/queries';
import type { Me } from '@/api/types';
import { useUi } from '@/stores/ui';
import { RootRedirect } from './guards';

const me = {
    user: { id: 'usr_1', name: 'Laura', email: 'laura@example.test', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [
        { id: 'ws_1', status: 'active' },
        { id: 'ws_2', status: 'active' },
    ],
    require_two_factor: false,
} as unknown as Me;

function Where() {
    return <p>{useLocation().pathname}</p>;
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
        go('/');
        expect(await screen.findByText('/w/ws_2')).toBeInTheDocument();
    });
});
