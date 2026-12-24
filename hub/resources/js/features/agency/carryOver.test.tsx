import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useEffect } from 'react';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import type { ClientPiece } from '@/features/agency-rollout/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import type { AgencyKit, AgencyOverview, AgencyTemplate } from './api';
import { ClientsTab } from './ClientsTab';
import { agencyClient } from './fixtures';
import { KitsTab } from './KitsTab';
import { TemplatesTab } from './TemplatesTab';

/* Lo de «Llevar a mis clientes» en Agencia (0.94.0): las tarjetas, guardar una mejora, a quién le falta y la ficha de cada cliente. */

const overview = {
    month: '2026-12',
    accounts: [{ id: 'acc_1', name: 'Agencia' }],
    totals: { clients: 2, disconnected: 0, degraded: 0, over_limit: 0, critical_insights: 0, needs_attention: 0, waiting: 0, money_by_currency: { COP: 0 } },
    clients: [agencyClient({ id: 'ws_dental', name: 'Dental Norte' }), agencyClient({ id: 'ws_spa', name: 'Spa Azul' })],
} as unknown as AgencyOverview;

const template = (over: Partial<AgencyTemplate> = {}): AgencyTemplate => ({
    id: 'atp_1',
    account_id: 'acc_1',
    kind: 'flow',
    name: 'Recordatorio de cita',
    description: null,
    source_workspace: 'Dental Norte',
    includes: { templates: 1, segments: 0 },
    warnings: [],
    created_at: '2026-12-01T15:00:00Z',
    updated_at: '2026-12-10T15:00:00Z',
    version: 3,
    clients: 5,
    behind: 2,
    ...over,
});

const piece = (over: Partial<ClientPiece>): ClientPiece => ({
    template: { id: 'atp_1', name: 'Recordatorio de cita', kind: 'flow', version: 3 },
    unit: 'main',
    kind: 'flow',
    piece: { id: 'fl_1', name: 'Recordatorio de cita' },
    version: 3,
    state: 'current',
    changed: false,
    origin: false,
    ...over,
});

let where = '';
function Where() {
    const { pathname } = useLocation();
    useEffect(() => {
        where = pathname;
    }, [pathname]);
    return null;
}

function show(node: React.ReactNode, routes: Record<string, unknown>) {
    vi.spyOn(api, 'get').mockImplementation((path: string) => {
        const hit = Object.entries({ '/agency/overview': overview, '/agency/rollouts/outdated': { templates: [] }, ...routes }).find(([part]) => path.includes(part));
        return hit ? Promise.resolve(hit[1]) : Promise.reject(new Error(`sin respuesta para ${path}`));
    });
    const workspace = { id: 'ws_agency', name: 'Agencia', locale: 'es-CO', currency: 'COP', timezone: 'America/Bogota', abilities: ['viewAgency'] } as unknown as Workspace;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me: { user: {} } as unknown as Me }}>
                <TooltipProvider>
                    <MemoryRouter>
                        <Where />
                        {node}
                    </MemoryRouter>
                </TooltipProvider>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('las plantillas y los kits', () => {
    it('cada una dice en cuántos clientes está, a cuántos les falta la última versión, y lleva a ponerlos al día', async () => {
        show(<TemplatesTab />, { '/agency/templates': { templates: [template(), template({ id: 'atp_2', name: 'Únete al club', kind: 'widget', version: 1, clients: 0, behind: 0 })] } });
        expect(await screen.findByText(/Versión 3 · en 5 clientes/)).toBeInTheDocument();
        expect(screen.getByText('2 tienen una versión anterior')).toBeInTheDocument();
        expect(screen.getByText('Todavía no está en ningún cliente')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Llevar «Recordatorio de cita» a mis clientes' })).toHaveAttribute('href', '/w/ws_agency/agencia/plantillas/atp_1');
    });

    it('un kit, igual', async () => {
        const kit: AgencyKit = {
            id: 'atp_9', account_id: 'acc_1', name: 'Consultorio', description: null, business: 'services', agent: true, strategies: ['Recordatorio de cita'],
            warnings: [], source_workspace: 'Dental Norte', created_at: null, version: 2, clients: 1, behind: 1,
        };
        show(<KitsTab />, { '/agency/kits': { kits: [kit] } });
        expect(await screen.findByText(/Versión 2 · en 1 cliente/)).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Llevar «Consultorio» a mis clientes' })).toHaveAttribute('href', '/w/ws_agency/agencia/plantillas/atp_9');
    });
});

describe('guardar desde un cliente', () => {
    const items = { '/agency/clients/ws_dental/items': { items: [{ id: 'fl_1', name: 'Recordatorio de cita', detail: null }] } };
    const open = async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        await user.click(await screen.findByRole('button', { name: 'Guardar desde un cliente' }));
        const dialog = await screen.findByRole('dialog', { name: 'Guardar desde un cliente' });
        await user.selectOptions(within(dialog).getByRole('combobox', { name: 'Cliente de origen' }), 'ws_dental');
        await within(dialog).findByRole('option', { name: 'Recordatorio de cita' });
        await user.selectOptions(within(dialog).getByRole('combobox', { name: 'Qué copiar' }), 'fl_1');
        return { user, dialog };
    };

    it('la que ya está en tus plantillas se guarda como una mejora de esa, o como otra si así lo quieres', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ template: { id: 'atp_1', version: 4 } });
        show(<TemplatesTab />, { '/agency/templates': { templates: [template()] }, '/agency/pieces': { others: 3, templates: [{ id: 'atp_1', name: 'Recordatorio de cita', kind: 'flow', version: 3, behind: false, installed: 5, news: true }] }, ...items });
        const { user, dialog } = await open();
        expect(await within(dialog).findByText('Ya está en tus plantillas como «Recordatorio de cita»')).toBeInTheDocument();
        // Un nombre nuevo solo hace falta para guardarla aparte.
        expect(within(dialog).queryByRole('textbox', { name: 'Nombre en la biblioteca' })).toBeNull();
        await user.click(within(dialog).getByRole('button', { name: 'Guardar como otra' }));
        expect(within(dialog).getByRole('textbox', { name: 'Nombre en la biblioteca' })).toBeInTheDocument();
        await user.selectOptions(within(dialog).getByRole('combobox', { name: 'Qué copiar' }), '');
        await user.selectOptions(within(dialog).getByRole('combobox', { name: 'Qué copiar' }), 'fl_1');
        await user.click(await within(dialog).findByRole('button', { name: 'Guardar esta mejora' }));
        await waitFor(() => expect(where).toBe('/w/ws_agency/agencia/plantillas/atp_1'));
        expect(post).toHaveBeenCalledExactlyOnceWith('/api/w/ws_agency/agency/templates/atp_1/versions', { source_workspace: 'ws_dental', id: 'fl_1' });
    });

    it('si no ha cambiado nada, ofrece llevarla sin guardar otra versión', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({});
        show(<TemplatesTab />, { '/agency/templates': { templates: [template()] }, '/agency/pieces': { others: 3, templates: [{ id: 'atp_1', name: 'Recordatorio de cita', kind: 'flow', version: 3, behind: false, installed: 5, news: false }] }, ...items });
        const { user, dialog } = await open();
        await user.click(await within(dialog).findByRole('button', { name: 'Llevar a mis clientes' }));
        await waitFor(() => expect(where).toBe('/w/ws_agency/agencia/plantillas/atp_1'));
        expect(post).not.toHaveBeenCalled();
    });

    it('la nueva queda en las plantillas y el aviso ofrece llevarla de una vez', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ template: { id: 'atp_5' } });
        show(<TemplatesTab />, { '/agency/templates': { templates: [] }, '/agency/pieces': { others: 3, templates: [] }, ...items });
        const { user, dialog } = await open();
        await user.click(within(dialog).getByRole('button', { name: 'Guardar desde un cliente' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_agency/agency/templates', expect.objectContaining({ source_workspace: 'ws_dental', kind: 'flow', id: 'fl_1' })));
        await waitFor(() => expect(useToasts.getState().toasts[0]?.action?.label).toBe('Llevar a mis clientes'));
    });
});

describe('en Agencia → Clientes', () => {
    it('dice a cuántos les falta la última versión, por el nombre de la pieza', async () => {
        show(<ClientsTab />, { '/agency/rollouts/outdated': { templates: [{ id: 'atp_1', name: 'Recordatorio de cita', kind: 'flow', version: 3, clients: 3 }] } });
        expect(await screen.findByText('3 clientes tienen una versión anterior de «Recordatorio de cita»')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Ponerlos al día: Recordatorio de cita' })).toHaveAttribute('href', '/w/ws_agency/agencia/plantillas/atp_1');
    });

    it('el nombre abre la ficha: qué tiene de la agencia, en qué versión y si la cambió; desde ahí se entra', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show(<ClientsTab />, {
            '/agency/clients/ws_dental/pieces': {
                pieces: [
                    piece({ version: 2, state: 'behind', changed: true }),
                    piece({ template: { id: 'atp_2', name: 'Compradores fieles', kind: 'segment', version: 1 }, kind: 'segment', piece: { id: 'sg_1', name: 'Los de siempre' }, version: 1 }),
                    piece({ template: { id: 'atp_3', name: 'Únete al club', kind: 'widget', version: 1 }, kind: 'widget', piece: null, version: 1, state: 'deleted' }),
                ],
            },
        });
        await user.click(await screen.findByRole('button', { name: 'Dental Norte' }));
        const sheet = await screen.findByRole('dialog', { name: 'Dental Norte' });
        const [behind, renamed, gone] = await within(sheet).findAllByRole('listitem');
        expect(behind).toHaveTextContent('Automatización · versión 2 · el cliente la cambió');
        expect(within(behind as HTMLElement).getByRole('link')).toHaveAttribute('href', '/w/ws_agency/agencia/plantillas/atp_1?cliente=ws_dental');
        expect(renamed).toHaveTextContent('Los de siempre');
        expect(renamed).toHaveTextContent('de «Compradores fieles»');
        expect(gone).toHaveTextContent('Únete al club');
        await user.click(within(sheet).getByRole('button', { name: 'Entrar' }));
        expect(await screen.findByRole('dialog', { name: 'Entrar a Dental Norte' })).toBeInTheDocument();
    });
});
