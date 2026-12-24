import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { loadAllTexts } from '@/lib/i18n';
import { LeadDrawer } from './LeadDrawer';
import type { LeadDetail } from './types';

/* La hoja del lead de una pieza (0.84.0): apartados con el mismo título, sin datos repetidos ni apartados que no dicen nada. */

const workspace = { id: 'ws_1', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP', country: 'CO', settings: {}, modules: null, abilities: ['useLeads', 'viewAllContacts', 'editContacts', 'viewWorkspace'] } as unknown as Workspace;
const STAGES = [
    { key: 'new', label: 'Nuevo', kind: 'open' },
    { key: 'won', label: 'Ganado', kind: 'won' },
    { key: 'lost', label: 'Perdido', kind: 'lost' },
];
const lead = (over: Partial<LeadDetail> = {}): LeadDetail =>
    ({
        id: 'ld_1',
        stage: 'new',
        pipeline_stages: STAGES,
        contact: { id: 'ct_1', name: 'Ana Pérez', city: 'Bogotá' },
        service: 'Implante dental',
        value: '1200000.00',
        currency: 'COP',
        owner: null,
        score: 82,
        temperature: 'hot',
        origin: 'form',
        channel: 'organic_search',
        email: 'ana@correo.co',
        phone: null,
        source: { page: '/implantes', has_gclid: false, has_fbclid: false },
        score_reasons: [{ signal: 'form', points: 20 }],
        brief: {},
        brief_updated_at: null,
        qualification: null,
        tasks: [],
        activities: [{ id: 'a1', kind: 'created', at: '2026-12-01T10:00:00Z', actor: 'system', actor_name: null, data: { origin: 'form', score: 82 } }],
        won_at: null,
        lost_at: null,
        first_response_at: null,
        next_step: null,
        next_step_at: null,
        offline_conversion_at: null,
        external_crm_id: null,
        created_at: '2026-12-01T10:00:00Z',
        last_activity_at: null,
        ...over,
    }) as unknown as LeadDetail;

function show(data: LeadDetail, services: object = { appointments: [], quotes: [] }) {
    vi.spyOn(api, 'get').mockImplementation((url: string) => {
        if (url.includes('/leads/ld_1/notices') || url.includes('/notices')) return Promise.resolve({ data: [] });
        if (url.includes('/leads/ld_1')) return Promise.resolve(data);
        if (url.includes('/leads/settings')) return Promise.resolve({ pipelines: [] });
        if (url.includes('/services/contacts/')) return Promise.resolve(services);
        return Promise.resolve({ data: [] });
    });
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1' }, workspaces: [workspace] } as never }}>
                        <LeadDrawer id="ld_1" onClose={() => undefined} />
                    </WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

beforeAll(() => loadAllTexts());
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('la hoja del lead', () => {
    it('no monta apartados sin nada que decir ni renglones con una raya', async () => {
        show(lead());
        const sheet = await screen.findByRole('dialog', { name: 'Ana Pérez' });
        expect(await within(sheet).findByRole('heading', { level: 3, name: 'Historia' })).toBeInTheDocument();
        expect(within(sheet).queryByText(/^Citas/)).toBeNull();
        expect(within(sheet).queryByRole('heading', { name: 'Cotizaciones' })).toBeNull();
        expect(within(sheet).queryByText('—')).toBeNull();
        expect(within(sheet).queryByText('Campaña')).toBeNull();
        expect(within(sheet).queryByText('Clic de anuncio')).toBeNull();
        expect(within(sheet).getByText('/implantes')).toBeInTheDocument();
        expect(within(sheet).getByText('ana@correo.co')).toBeInTheDocument();
    });

    it('la etapa, el valor y el camino al perfil salen una sola vez', async () => {
        show(lead());
        const sheet = await screen.findByRole('dialog', { name: 'Ana Pérez' });
        expect(within(sheet).getAllByText('Nuevo')).toHaveLength(1);
        expect(within(sheet.querySelector('[data-igr-header]') as HTMLElement).queryByText(/1\.200\.000/)).toBeNull();
        expect(within(sheet).getByLabelText('Valor')).toHaveValue('1200000');
        expect(within(sheet).getAllByRole('link', { name: /perfil/ })).toHaveLength(1);
    });

    it('con una cita la muestra, sin una caja por fila', async () => {
        show(lead(), { appointments: [{ id: 'ap_1', starts_at: '2026-12-24T14:00:00Z', service: 'Valoración', status: 'confirmed' }], quotes: [] });
        const sheet = await screen.findByRole('dialog', { name: 'Ana Pérez' });
        const title = await within(sheet).findByRole('heading', { level: 3, name: 'Citas' });
        const list = within(title.closest('section') as HTMLElement).getByRole('list');
        expect(within(list).getByText('Valoración')).toBeInTheDocument();
        expect(list.className).not.toContain('igr:border');
    });

    it('lo que calculó en el cotizador de la página no se confunde con sus cotizaciones', async () => {
        show(lead(), { appointments: [], quotes: [{ id: 'qt_1', calculator: 'Remodelación', estimate_min: '900000.00', estimate_max: '1200000.00', currency: 'COP', created_at: '2026-12-24T14:00:00Z', lead_id: null }] });
        const sheet = await screen.findByRole('dialog', { name: 'Ana Pérez' });
        const title = await within(sheet).findByRole('heading', { level: 3, name: 'Citas y cotizador de tu página' });
        expect(within(title.closest('section') as HTMLElement).getByText('Remodelación')).toBeInTheDocument();
    });
});
