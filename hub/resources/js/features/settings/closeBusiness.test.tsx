import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Ability, Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { CloseBusinessCard } from './CloseBusiness';
import { ClosedBusinessScreen } from './ClosedBusinessScreen';
import { closedDownloads, landingWorkspace, nameMatches } from './closure';

/*
 * «Cerrar este negocio» (0.34.0, revisión de módulos A14, modulos.md M01): solo el dueño, escribiendo el nombre; cerrado,
 * el dueño solo descarga sus datos o lo vuelve a abrir.
 */

function ws(over: Partial<Workspace> = {}): Workspace {
    return {
        id: 'ws_1',
        name: 'Panadería La Espiga',
        locale: 'es-CO',
        timezone: 'America/Bogota',
        status: 'active',
        abilities: ['viewWorkspace', 'deleteWorkspace'] as Ability[],
        ...over,
    } as Workspace;
}

const closure = { closed_at: '2027-01-12T15:00:00Z', export_until: '2027-02-11T15:00:00Z', purge_at: '2027-03-13T15:00:00Z', can_reopen: true };

function wrap(node: ReactNode, workspace: Workspace) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const me = { user: { id: 'usr_1' }, workspaces: [workspace] } as unknown as Me;
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('reglas de cerrar el negocio', () => {
    it('el nombre coincide sin espacios a los lados ni mayúsculas, y vacío nunca', () => {
        expect(nameMatches(' panadería la espiga ', 'Panadería La Espiga')).toBe(true);
        expect(nameMatches('Panaderia La Espiga', 'Panadería La Espiga')).toBe(false);
        expect(nameMatches('', '')).toBe(false);
    });

    it('«/» va a un negocio abierto; uno cerrado solo si no queda otro', () => {
        const closed = ws({ id: 'ws_c', status: 'closed' });
        const open = ws({ id: 'ws_o' });
        expect(landingWorkspace({ workspaces: [closed, open] }, 'ws_c')?.id).toBe('ws_o');
        expect(landingWorkspace({ workspaces: [closed] }, null)?.id).toBe('ws_c');
        expect(landingWorkspace({ workspaces: [] }, null)).toBeNull();
    });

    it('las descargas son las que siguen abiertas con el negocio cerrado', () => {
        expect(closedDownloads('ws_1')).toEqual({ contacts: '/api/w/ws_1/contacts/export?all=1', activity: '/api/w/ws_1/audit-logs/export' });
    });
});

describe('tarjeta «Cerrar este negocio»', () => {
    it('no aparece para quien no es el dueño', () => {
        wrap(<CloseBusinessCard />, ws({ abilities: ['viewWorkspace', 'manageWorkspace'] }));
        expect(screen.queryByRole('button', { name: 'Cerrar este negocio' })).toBeNull();
    });

    it('cierra solo después de escribir el nombre', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({});
        const user = userEvent.setup();
        wrap(<CloseBusinessCard />, ws());

        await user.click(screen.getByRole('button', { name: 'Cerrar este negocio' }));
        const dialog = screen.getByRole('alertdialog');
        const confirm = within(dialog).getByRole('button', { name: 'Cerrar el negocio' });
        expect(confirm).toBeDisabled();

        await user.type(within(dialog).getByLabelText('Escribe «Panadería La Espiga» para confirmar'), 'panadería la espiga');
        expect(confirm).toBeEnabled();
        await user.click(confirm);

        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/close', { confirm_name: 'panadería la espiga' }));
    });
});

describe('pantalla del negocio cerrado', () => {
    it('dice los plazos, ofrece las descargas y vuelve a abrirlo', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({});
        const user = userEvent.setup();
        const closed = ws({ status: 'closed', closure });
        wrap(<ClosedBusinessScreen workspace={closed} me={{ workspaces: [closed] } as unknown as Me} />, closed);

        expect(screen.getByText('Panadería La Espiga está cerrado')).toBeTruthy();
        expect(screen.getByText(/Hasta el 11 de feb de 2027/)).toBeTruthy();
        expect(screen.getByText(/El 13 de mar de 2027 se borra todo/)).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Descargar la lista de personas' }).getAttribute('href')).toBe('/api/w/ws_1/contacts/export?all=1');
        expect(screen.getByRole('link', { name: 'Descargar el registro de actividad' }).getAttribute('href')).toBe('/api/w/ws_1/audit-logs/export');
        // Sin otro negocio abierto no hay a dónde ir.
        expect(screen.queryByRole('link', { name: 'Ir a otro negocio' })).toBeNull();

        await user.click(screen.getByRole('button', { name: 'Volver a abrir el negocio' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/reopen'));
    });

    it('pasados los 30 días ya no ofrece volver a abrirlo y lleva a otro negocio', () => {
        const closed = ws({ status: 'closed', closure: { ...closure, can_reopen: false } });
        const other = ws({ id: 'ws_2', name: 'Otro' });
        wrap(<ClosedBusinessScreen workspace={closed} me={{ workspaces: [closed, other] } as unknown as Me} />, closed);

        expect(screen.queryByRole('button', { name: 'Volver a abrir el negocio' })).toBeNull();
        expect(screen.getByText(/Ya pasaron los 30 días/)).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Ir a otro negocio' })).toBeTruthy();
    });
});
