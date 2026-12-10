import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { keys } from '@/api/queries';
import { TooltipProvider } from '@/components/ui/tooltip';
import type { Ability, Me, MembersResponse, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { isRevoking, seatsFull, seatsLabel } from './logic';
import { TeamPage } from './TeamPage';

/*
 * Equipo (0.26.1): el límite de personas del plan se ve y se respeta al invitar (E20) y «Revocar» solo carga en la
 * invitación que se tocó (E21).
 */

function ws(abilities: Ability[]): Workspace {
    return {
        id: 'ws_1',
        name: 'Café del Eje',
        slug: 'cafe',
        account_id: 'acc_1',
        country: 'CO',
        timezone: 'America/Bogota',
        currency: 'COP',
        locale: 'es-CO',
        role: 'owner',
        abilities,
        status: 'active',
        settings: {},
    } as unknown as Workspace;
}

const me = {
    user: { id: 'usr_1', name: 'Laura Gómez', email: 'laura@cafe.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [],
    require_two_factor: false,
} as unknown as Me;

function data(seats: MembersResponse['seats']): MembersResponse {
    return {
        members: [
            { id: 'usr_1', name: 'Laura Gómez', email: 'laura@cafe.co', role: 'owner', two_factor_enabled: true, last_login_at: null },
            { id: 'usr_2', name: 'Pedro Ruiz', email: 'pedro@cafe.co', role: 'agent', two_factor_enabled: false, last_login_at: null },
        ],
        invitations: [
            { id: 'inv_1', email: 'ana@cafe.co', role: 'agent', expires_at: '2026-12-20T00:00:00Z' },
            { id: 'inv_2', email: 'luis@cafe.co', role: 'viewer', expires_at: '2026-12-20T00:00:00Z' },
        ],
        seats,
    };
}

function renderPage(response: MembersResponse, abilities: Ability[] = ['manageMembers', 'manageBilling', 'viewWorkspace']) {
    const workspace = ws(abilities);
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: Infinity } } });
    client.setQueryData(keys.members(workspace.id), response);
    render(
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <TooltipProvider>
                    <MemoryRouter initialEntries={['/w/ws_1/equipo']}>
                        <TeamPage />
                    </MemoryRouter>
                </TooltipProvider>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('reglas de Equipo', () => {
    it('sabe si el plan ya no tiene lugar (miembros e invitaciones pendientes)', () => {
        expect(seatsFull({ used: 4, limit: 4 })).toBe(true);
        expect(seatsFull({ used: 3, limit: 4 })).toBe(false);
        expect(seatsFull({ used: 40, limit: null })).toBe(false);
        expect(seatsFull(undefined)).toBe(false);
        expect(seatsLabel({ used: 3, limit: 4 })).toEqual({ used: 3, limit: 4 });
        expect(seatsLabel({ used: 3, limit: null })).toBeNull();
    });

    it('«Revocar» carga solo en la fila que se tocó', () => {
        expect(isRevoking(true, 'inv_2', 'inv_2')).toBe(true);
        expect(isRevoking(true, 'inv_2', 'inv_1')).toBe(false);
        expect(isRevoking(false, 'inv_2', 'inv_2')).toBe(false);
    });
});

describe('pantalla de Equipo', () => {
    it('con el plan lleno dice el límite, apaga «Invitar» y lleva a los planes al dueño', () => {
        renderPage(data({ used: 4, limit: 4 }));
        expect(screen.getByText('4 de 4 personas de tu plan')).toBeTruthy();
        expect(screen.getByText('Llegaste al límite de personas de tu plan')).toBeTruthy();
        expect(screen.getByText(/Tu plan permite 4 personas en el equipo y ya están todas/)).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Ver planes' }).getAttribute('href')).toBe('/w/ws_1/facturacion#planes');
        expect(screen.getByRole<HTMLButtonElement>('button', { name: /Invitar/ }).disabled).toBe(true);
    });

    it('quien no maneja el plan sabe a quién pedírselo', () => {
        renderPage(data({ used: 2, limit: 2 }), ['manageMembers', 'viewWorkspace']);
        expect(screen.getByText(/pídele al dueño del negocio un plan más grande/)).toBeTruthy();
        expect(screen.queryByRole('link', { name: 'Ver planes' })).toBeNull();
    });

    it('con lugar o sin límite no avisa nada', () => {
        renderPage(data({ used: 4, limit: null }));
        expect(screen.queryByText('Llegaste al límite de personas de tu plan')).toBeNull();
        expect(screen.queryByText(/personas de tu plan/)).toBeNull();
        expect(screen.getByRole<HTMLButtonElement>('button', { name: /Invitar/ }).disabled).toBe(false);
    });

    it('al revocar una invitación, solo esa fila queda cargando', async () => {
        vi.spyOn(api, 'delete').mockReturnValue(new Promise(() => undefined));
        renderPage(data({ used: 4, limit: 10 }));
        const buttons = screen.getAllByRole('button', { name: 'Revocar' });
        expect(buttons).toHaveLength(2);
        await userEvent.click(buttons[1] as HTMLElement);
        const after = screen.getAllByRole('button', { name: 'Revocar' });
        expect(after[0]?.getAttribute('aria-busy')).toBeNull();
        expect(after[1]?.getAttribute('aria-busy')).toBe('true');
    });
});
