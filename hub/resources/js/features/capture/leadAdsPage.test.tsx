import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeAll, beforeEach, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { loadTexts } from '@/lib/i18n';
import { LeadAdsPage } from './LeadAdsPage';
import type { LeadAdLeadRow, LeadAdsState } from './types';

/*
 * «Leads de anuncios» (0.84.0): lo que la plataforma todavía no ofrece se dice una vez y no ocupa una tarjeta por red, y sin leads no
 * salen filtros ni una tabla que filtrar.
 */

const workspace = { id: 'ws_1', name: 'Clínica', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', role: 'owner', abilities: ['manageServices', 'useLeads'], business_type: 'services' } as unknown as Workspace;

const state = (meta: LeadAdsState['meta']['status'], linkedin: LeadAdsState['linkedin']['status']): LeadAdsState => ({
    meta: { status: meta, message: 'Mensaje de Meta', connection: null, missing_permissions: [], pages: [] },
    google: { status: 'not_configured', message: 'Genera la URL y la clave.', webhook_url: null, key_hint: null, source: null },
    linkedin: { status: linkedin, message: 'Mensaje de LinkedIn', connection: null, ad_accounts: [], ad_account: null, accounts: [] },
});
const lead = {
    id: 'l1',
    platform: 'google',
    status: 'processed',
    is_test: false,
    error: null,
    form_id: 'f1',
    form_name: 'Valoración gratis',
    campaign: { id: 'c', name: 'Diciembre' },
    adset: { id: null, name: null },
    ad: { id: null, name: null },
    consents: ['whatsapp'],
    lead_id: 'le_1',
    contact: { id: 'ct_1', name: 'Marta Ruiz', email: null, phone: null },
    received_at: '2026-12-20T15:00:00Z',
    processed_at: null,
} as unknown as LeadAdLeadRow;

let current: LeadAdsState;
let leads: LeadAdLeadRow[] = [];
const get = vi.spyOn(api, 'get');

function open() {
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [] } as never }}>
                <TooltipProvider>
                    <MemoryRouter>
                        <LeadAdsPage />
                    </MemoryRouter>
                </TooltipProvider>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

beforeAll(() => loadTexts(['capture', 'guides']));
beforeEach(() => {
    leads = [];
    current = state('not_configured', 'not_configured');
    get.mockImplementation((url: string) => Promise.resolve(url.includes('/lead-ads/leads') ? { data: leads } : current));
});
afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

it('lo que no está disponible se dice una vez, con sus nombres, y no ocupa una tarjeta', async () => {
    open();
    const notice = await screen.findByText('Facebook, Instagram y LinkedIn todavía no están disponibles en tu cuenta');
    expect(notice).toBeInTheDocument();
    expect(screen.getAllByRole('status')).toHaveLength(1);
    expect(screen.queryByText('No disponible')).toBeNull();
    expect(screen.queryByText('Mensaje de Meta')).toBeNull();
    expect(screen.getByRole('heading', { level: 2, name: 'Google Ads' })).toBeInTheDocument();
    expect(screen.queryByRole('heading', { name: 'LinkedIn' })).toBeNull();
});

it('si falta una sola red, nombra solo esa', async () => {
    current = state('active', 'not_configured');
    open();
    expect(await screen.findByText('LinkedIn todavía no está disponible en tu cuenta')).toBeInTheDocument();
    expect(screen.getByRole('heading', { level: 2, name: 'Facebook e Instagram' })).toBeInTheDocument();
});

it('sin leads no salen filtros ni tabla; con leads, sí', async () => {
    open();
    expect(await screen.findByText('Todavía no llegan leads de anuncios')).toBeInTheDocument();
    expect(screen.queryByRole('table')).toBeNull();
    expect(screen.queryByRole('combobox', { name: 'Estado' })).toBeNull();
    expect(screen.queryByText('Laura Gómez')).toBeNull();
    cleanup();
    leads = [lead];
    open();
    expect(within(await screen.findByRole('table')).getByText('Marta Ruiz')).toBeInTheDocument();
    expect(screen.getByRole('combobox', { name: 'Estado' })).toBeInTheDocument();
});

it('en el celular cada lead es una fila completa, sin columnas que se corten', async () => {
    vi.stubGlobal('matchMedia', (query: string) => ({ matches: query.includes('767'), media: query, addEventListener: () => {}, removeEventListener: () => {} }));
    leads = [lead];
    open();
    const list = await screen.findByRole('list', { name: 'Últimos leads de anuncios' });
    expect(within(list).getByText('Marta Ruiz')).toBeInTheDocument();
    expect(within(list).getByText(/Valoración gratis/)).toBeInTheDocument();
    expect(screen.queryByRole('table')).toBeNull();
});
