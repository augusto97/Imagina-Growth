import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Ability, Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { SupportBanner } from './SupportBanner';
import { rememberSupportOrigin, supportReturnPath } from './support';

/*
 * Franja «Estás como soporte en X · Volver» (0.34.0, revisión de módulos A14, modulos.md M22).
 */

function ws(id: string, over: Partial<Workspace> = {}): Workspace {
    return { id, name: `Negocio ${id}`, status: 'active', support: false, abilities: ['viewWorkspace', 'viewAgency'] as Ability[], ...over } as Workspace;
}

afterEach(() => {
    cleanup();
    sessionStorage.clear();
    vi.restoreAllMocks();
});

describe('a dónde vuelve el soporte', () => {
    const client = ws('ws_c', { support: true });

    it('nada si la persona es del equipo del negocio', () => {
        expect(supportReturnPath({ workspaces: [ws('ws_a')] }, ws('ws_a'), null)).toBeNull();
    });

    it('al panel desde el que entró; si no se sabe, al de un negocio propio; si no, al del cliente', () => {
        const own = ws('ws_own');
        const other = ws('ws_x', { support: true });
        expect(supportReturnPath({ workspaces: [own, other, client] }, client, 'ws_x')).toBe('/w/ws_x/agencia');
        expect(supportReturnPath({ workspaces: [other, own, client] }, client, null)).toBe('/w/ws_own/agencia');
        expect(supportReturnPath({ workspaces: [client] }, client, 'ws_desconocido')).toBe('/w/ws_c/agencia');
        expect(supportReturnPath({ workspaces: [client] }, ws('ws_c', { support: true, abilities: ['viewWorkspace'] }), null)).toBe('/');
    });

    it('como soporte de la plataforma vuelve a Plataforma desde un negocio propio (0.44.0)', () => {
        const entered = ws('ws_c', { support: true, support_via: 'platform', abilities: ['viewWorkspace'] as Ability[] });
        const own = ws('ws_own', { abilities: ['viewWorkspace'] as Ability[] });
        const closed = ws('ws_closed', { status: 'closed' });
        expect(supportReturnPath({ workspaces: [closed, entered, own] }, entered, 'ws_x')).toBe('/w/ws_own/plataforma');
        // 0.84.0 (P24): sin negocio propio, el panel también abre solo.
        expect(supportReturnPath({ workspaces: [entered] }, entered, null)).toBe('/plataforma');
    });
});

describe('franja de soporte', () => {
    function show(current: Workspace, all: Workspace[], path = `/w/${current.id}/clientes`) {
        render(
            <MemoryRouter initialEntries={[path]}>
                <WorkspaceContext.Provider value={{ workspace: current, me: { workspaces: all } as unknown as Me }}>
                    <SupportBanner />
                </WorkspaceContext.Provider>
            </MemoryRouter>,
        );
    }

    it('dice en qué negocio está y vuelve al panel de agencia de donde entró', () => {
        const client = ws('ws_c', { name: 'Café Sierra', support: true });
        rememberSupportOrigin('ws_own');
        show(client, [ws('ws_own'), client]);

        expect(screen.getByText('Estás como soporte en Café Sierra')).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Volver a la agencia' }).getAttribute('href')).toBe('/w/ws_own/agencia');
    });

    it('no aparece para el equipo del negocio ni dentro del panel de agencia', () => {
        show(ws('ws_a'), [ws('ws_a')]);
        expect(screen.queryByRole('link', { name: 'Volver a la agencia' })).toBeNull();
        cleanup();

        const client = ws('ws_c', { support: true });
        show(client, [client], '/w/ws_c/agencia');
        expect(screen.queryByRole('link', { name: 'Volver a la agencia' })).toBeNull();
    });
});

describe('franja de soporte de la plataforma (0.44.0)', () => {
    it('dice que entró como soporte de la plataforma y «Salir del soporte» cierra la entrada y vuelve a Plataforma', async () => {
        const del = vi.spyOn(api, 'delete').mockResolvedValue({ closed: true });
        const entered = ws('ws_c', { name: 'Café Sierra', support: true, support_via: 'platform', abilities: ['viewWorkspace', 'manageWorkspace'] as Ability[] });
        const own = ws('ws_own');
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        render(
            <QueryClientProvider client={client}>
                <MemoryRouter initialEntries={['/w/ws_c/clientes']}>
                    <WorkspaceContext.Provider value={{ workspace: entered, me: { workspaces: [own, entered] } as unknown as Me }}>
                        <Routes>
                            <Route path="/w/ws_c/clientes" element={<SupportBanner />} />
                            <Route path="/w/ws_own/plataforma" element={<p>Pantalla de Plataforma</p>} />
                        </Routes>
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </QueryClientProvider>,
        );

        expect(screen.getByText('Estás como soporte de la plataforma en Café Sierra')).toBeTruthy();
        expect(screen.queryByRole('link', { name: 'Volver a la agencia' })).toBeNull();
        fireEvent.click(screen.getByRole('button', { name: 'Salir del soporte' }));

        expect(await screen.findByText('Pantalla de Plataforma')).toBeTruthy();
        await waitFor(() => expect(del).toHaveBeenCalledWith('/api/platform/workspaces/ws_c/support'));
    });
});
