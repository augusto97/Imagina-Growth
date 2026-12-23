import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { ErrorState } from '@/components/ui/misc';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { ApiError, api, toApiError } from '@/lib/api';

/* Un enlace directo a una pantalla que el rol no ve (0.84.0, P20): decía «Algo salió mal» con «Reintentar», que nunca servía. */

const member = (name: string, role: string) => ({ id: name, name, role });

function show(error: ApiError, members: unknown[] | null = [member('Ana Agente', 'agent'), member('Beto Admin', 'admin'), member('Laura Dueña', 'owner')], inside = true) {
    vi.spyOn(api, 'get').mockImplementation(() => (members === null ? Promise.reject(new ApiError(500, 'server', '', {}, {})) : Promise.resolve({ members, invitations: [], seats: null })));
    const state = <ErrorState error={error} onRetry={() => undefined} />;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                {inside ? <WorkspaceContext.Provider value={{ workspace: { id: 'ws_1', abilities: [] } as unknown as Workspace, me: { user: {} } as unknown as Me }}>{state}</WorkspaceContext.Provider> : state}
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('una pantalla que el rol no ve', () => {
    it('lo dice, nombra a quién pedírselo y vuelve al Inicio, sin «Reintentar»', async () => {
        show(toApiError(403, { message: 'No tienes permiso para hacer esto.' }));
        expect(screen.getByText('Tu rol no ve esto')).toBeInTheDocument();
        expect(await screen.findByText('Si lo necesitas para tu trabajo, pide el permiso a Laura Dueña o Beto Admin.')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Volver al Inicio' }).getAttribute('href')).toBe('/w/ws_1');
        expect(screen.queryByRole('button', { name: 'Reintentar' })).toBeNull();
        expect(screen.queryByText('Algo salió mal')).toBeNull();
    });

    it('sin nombres (no cargaron o no hay quien administre) igual se entiende', async () => {
        show(toApiError(403, null), null);
        expect(await screen.findByText('Si lo necesitas para tu trabajo, pide el permiso a quien administra el negocio.')).toBeInTheDocument();
    });

    it('fuera de un negocio no pregunta por el equipo', () => {
        show(toApiError(403, null), [], false);
        expect(screen.getByText('Tu rol no ve esto')).toBeInTheDocument();
        expect(api.get).not.toHaveBeenCalled();
        expect(screen.getByRole('link', { name: 'Volver al Inicio' }).getAttribute('href')).toBe('/');
    });

    it('si el servidor explica por qué, se muestra eso', () => {
        show(toApiError(403, { message: 'Solo el dueño puede cerrar el negocio.' }));
        expect(screen.getByText('Solo el dueño puede cerrar el negocio.')).toBeInTheDocument();
    });

    it('cualquier otro error sigue como antes', () => {
        show(toApiError(500, null));
        expect(screen.getByText('Algo salió mal')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Reintentar' })).toBeInTheDocument();
    });
});
