import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import '@/lib/i18n';
import { toast } from '@/stores/toast';
import { FlowsPage } from './FlowsPage';
import type { LibraryFlow } from './types';

/*
 * 0.84.0, R15: «Ver la automatización» del informe semanal (`flujos?biblioteca=CLAVE`) abre esa automatización en la
 * biblioteca, no «Mis automatizaciones».
 */

const libraryFlow = (key: string, number: number, name: string): LibraryFlow => ({
    key, number, name, description: `Lo que hace ${name}.`, phase: 2, available: true, module: null, trigger: null, templates: [], missing_templates: [], created_flow_id: null, steps: 3,
    goal_event: null, goal: 'recover_sales', audience: 'store', verticals: null, rank: null, strategy: null, channels: ['email'], messages: 1, discount: null,
});

function Address() {
    const { pathname, search } = useLocation();
    return <output aria-label="dirección">{pathname + search}</output>;
}

function open(address: string) {
    const workspace = {
        id: 'ws_1', name: 'Tienda Café', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner',
        abilities: ['viewWorkspace', 'viewDashboards', 'manageMarketing'], business_type: 'store', onboarding: { business: 'store' },
    } as unknown as Workspace;
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[address]}>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1' }, workspaces: [workspace] } } as never}>
                        <FlowsPage />
                        <Address />
                    </WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

beforeEach(() => {
    vi.spyOn(api, 'get').mockImplementation((path: string) => {
        if (path === '/api/w/ws_1/flows/library') {
            return Promise.resolve({
                data: [libraryFlow('abandoned_cart', 2, 'Carrito abandonado'), libraryFlow('second_purchase', 5, 'Segunda compra')],
                meta: { whatsapp_connected: true, goals: ['recover_sales'], vertical: null, business_type: 'store' },
            });
        }
        return new Promise(() => undefined);
    });
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('un enlace a una automatización de la biblioteca', () => {
    it('la abre con su recorrido y, al cerrarla, queda la biblioteca', async () => {
        const user = userEvent.setup();
        open('/w/ws_1/flujos?biblioteca=second_purchase');
        const sheet = await screen.findByRole('dialog', { name: 'Segunda compra' });
        expect(sheet).toHaveTextContent('Lo que hace Segunda compra.');
        await user.keyboard('{Escape}');
        expect(screen.queryByRole('dialog')).toBeNull();
        expect(screen.getByRole('tab', { name: /Biblioteca/ })).toHaveAttribute('aria-selected', 'true');
        expect(screen.getByLabelText('dirección')).toHaveTextContent('/w/ws_1/flujos?tab=biblioteca');
    });

    it('si esa automatización no existe, abre la biblioteca', async () => {
        open('/w/ws_1/flujos?biblioteca=no_existe');
        expect(await screen.findByText('Carrito abandonado')).toBeInTheDocument();
        expect(screen.queryByRole('dialog')).toBeNull();
    });
});

describe('una automatización que ya existe (0.84.0, revisión M11)', () => {
    it('no se crea otra vez: abre la que ya tiene y lo dice', async () => {
        const user = userEvent.setup();
        const info = vi.spyOn(toast, 'info');
        const success = vi.spyOn(toast, 'success');
        vi.spyOn(api, 'post').mockResolvedValue({ id: 'fl_9', name: 'Segunda compra', status: 'active', activated: true, existing: true, issues: {} });
        open('/w/ws_1/flujos?biblioteca=second_purchase');
        const sheet = await screen.findByRole('dialog', { name: 'Segunda compra' });
        await user.click(within(sheet).getByRole('button', { name: 'Activar' }));
        await waitFor(() => expect(screen.getByLabelText('dirección')).toHaveTextContent('/w/ws_1/flujos/fl_9'));
        expect(info).toHaveBeenCalledWith('«Segunda compra» ya estaba activa');
        expect(success).not.toHaveBeenCalled();
    });
});
