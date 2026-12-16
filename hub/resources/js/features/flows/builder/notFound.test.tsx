import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { createMemoryRouter, RouterProvider, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { workspaceRoutes } from '../routes';
import { FlowBuilderPage } from './FlowBuilderPage';

/*
 * 0.61.0: «/flujos/nuevo» caía en el constructor como si «nuevo» fuera una automatización y mostraba «Algo salió mal».
 * Ahora lleva a la biblioteca, y una automatización que no existe lo dice con un botón para volver.
 */

function Where() {
    const location = useLocation();
    return <p data-testid="where">{`${location.pathname}${location.search}`}</p>;
}

function renderAt(path: string) {
    const workspace = { id: 'ws_1', name: 'Tienda', locale: 'es-CO', currency: 'COP', timezone: 'America/Bogota', abilities: ['manageMarketing'], onboarding: { business: 'store' } } as unknown as Workspace;
    const redirects = workspaceRoutes.filter((r) => r.path === 'flujos/nuevo' || r.path === 'flujos/nueva');
    const router = createMemoryRouter(
        [
            {
                path: '/w/:ws',
                children: [{ path: 'flujos', element: <Where /> }, ...redirects, { path: 'flujos/:flowId', element: <FlowBuilderPage /> }],
            },
        ],
        { initialEntries: [path] },
    );
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'u' }, workspaces: [workspace] } } as never}>
                    <RouterProvider router={router} />
                </WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>,
    );
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('direcciones de automatizaciones que no existen', () => {
    it.each(['nuevo', 'nueva'])('«/flujos/%s» lleva a la biblioteca', async (word) => {
        const get = vi.spyOn(api, 'get').mockImplementation(() => new Promise(() => undefined));
        renderAt(`/w/ws_1/flujos/${word}`);
        expect((await screen.findByTestId('where')).textContent).toBe('/w/ws_1/flujos?tab=biblioteca');
        expect(get).not.toHaveBeenCalledWith(`/api/w/ws_1/flows/${word}`, expect.anything());
    });

    it('una automatización que no existe dice «No encontramos esta automatización» y lleva de vuelta', async () => {
        vi.spyOn(api, 'get').mockImplementation((path: string) =>
            path === '/api/w/ws_1/flows/fl_noexiste' ? Promise.reject(new ApiError(404, 'not_found', 'No encontrado')) : new Promise(() => undefined),
        );
        renderAt('/w/ws_1/flujos/fl_noexiste');
        expect(await screen.findByText('No encontramos esta automatización')).toBeInTheDocument();
        expect(screen.queryByText('Algo salió mal')).not.toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Volver a Automatizaciones' })).toHaveAttribute('href', '/w/ws_1/flujos');
        expect(screen.getByRole('link', { name: 'Ir a la biblioteca' })).toHaveAttribute('href', '/w/ws_1/flujos?tab=biblioteca');
    });
});
