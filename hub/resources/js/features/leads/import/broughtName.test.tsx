import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import type { ContactServiceLead, ContactServices } from '@/features/contacts/api';
import { ServicesTab } from '@/features/contacts/profile/ServicesTab';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { loadAllTexts } from '@/lib/i18n';
import { ContactLeadCard } from '../ContactLeadCard';
import { LeadCard } from '../LeadCard';
import { LeadDrawer } from '../LeadDrawer';
import { LeadList } from '../LeadList';
import type { LeadDetail, LeadRow } from '../types';

/* Una venta que vino de otro programa sin el servicio se reconoce por el nombre que tenía allá (0.92.0), en todas partes. */

const workspace = { id: 'ws_1', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP', country: 'CO', settings: {}, modules: null, abilities: ['useLeads', 'viewAllContacts'] } as unknown as Workspace;
const STAGES = [{ key: 'new', label: 'Nuevo', kind: 'open' as const }];
const row = {
    id: 'ld_1', stage: 'new', pipeline_id: null, contact: { id: 'ct_1', name: 'Ana Ruiz', city: 'Cali' }, service: null, need: 'Cocina integral', value: null, currency: 'COP', owner: null, score: 0, temperature: 'cold', origin: 'import',
    channel: 'import', channel_label: 'otro programa', next_step: null, next_step_at: null, stage_changed_at: null, first_response_at: '2026-12-01T10:00:00Z', last_activity_at: '2026-12-01T10:00:00Z', won_at: null, lost_at: null, lost_reason: null,
    created_at: '2026-12-01T10:00:00Z',
} as LeadRow;
const profile = { currency: 'COP', appointments: [], quotes: [], totals: {}, leads: [{ ...row, stage_label: 'Nuevo', stage_kind: 'open' } as unknown as ContactServiceLead] } as unknown as ContactServices;

function show(node: ReactNode) {
    return render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1' }, workspaces: [workspace] } as never }}>{node}</WorkspaceContext.Provider>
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

describe('el nombre que tenía la venta en el otro programa', () => {
    it('sale en su tarjeta del tablero; si tiene servicio, el servicio', () => {
        const card = (over: Partial<LeadRow> = {}) => <LeadCard lead={{ ...row, ...over }} onOpen={() => undefined} now={Date.parse('2026-12-20T15:00:00Z')} stages={STAGES} onMove={() => undefined} />;
        show(card());
        expect(screen.getByText('Cocina integral · Cali')).toBeInTheDocument();
        cleanup();
        show(card({ service: 'Cocinas', need: null }));
        expect(screen.getByText('Cocinas · Cali')).toBeInTheDocument();
        cleanup();
        show(card({ need: null, contact: { id: 'ct_1', name: 'Ana Ruiz', city: null } }));
        expect(screen.getByText('Sin servicio')).toBeInTheDocument();
    });

    it('sale en la lista y arriba en su ficha', async () => {
        const detail = { ...row, pipeline_stages: STAGES, email: null, phone: null, source: { has_gclid: false, has_fbclid: false }, score_reasons: [], brief: {}, brief_updated_at: null, tasks: [], activities: [], offline_conversion_at: null, external_crm_id: null } as unknown as LeadDetail;
        vi.spyOn(api, 'get').mockImplementation((url: string) => {
            if (url.includes('/notices') || url.includes('/leads/team')) return Promise.resolve({ data: [] });
            if (url.includes('/leads/ld_1')) return Promise.resolve(detail);
            if (url.includes('/leads/settings')) return Promise.resolve({ pipelines: [] });
            if (url.includes('/services/contacts/')) return Promise.resolve({ appointments: [], quotes: [] });
            return Promise.resolve({ pipeline: { id: 'lpl_1', name: 'Ventas', is_default: true, stages: STAGES }, data: [row], meta: { page: 1, last_page: 1, total: 1 } });
        });
        show(<LeadList filters={{ sort: 'recent', page: 1 }} onOpen={() => undefined} onChange={() => undefined} />);
        expect(await screen.findByText('Cocina integral · Cali')).toBeInTheDocument();
        expect(screen.getByText('Nuevo · Cocina integral')).toBeInTheDocument();
        expect(screen.getAllByText('Otro programa')).toHaveLength(1); // de dónde vino, una sola vez
        cleanup();
        show(<LeadDrawer id="ld_1" onClose={() => undefined} />);
        expect(await screen.findByText('Cocina integral · Cali')).toBeInTheDocument();
    });

    it('su ficha cuenta lo que pasó allá y no se inventa una primera respuesta', async () => {
        const activity = (id: string, kind: string, at: string, data: object) => ({ id, kind, at, actor: 'system', actor_name: null, data });
        const activities = [
            activity('a3', 'imported', '2026-12-24T15:00:00Z', { from: 'kommo', stage: 'Closed - lost' }),
            activity('a2', 'imported', '2026-11-20T15:00:00Z', { from: 'kommo', outcome: 'lost', reason: 'Muy caro' }),
            activity('a1', 'created', '2026-11-02T15:00:00Z', { origin: 'import', from: 'kommo', score: 0 }),
        ];
        const detail = { ...row, pipeline_stages: STAGES, email: 'ana@correo.co', phone: null, source: { has_gclid: false, has_fbclid: false }, score_reasons: [], brief: {}, brief_updated_at: null, tasks: [], activities, offline_conversion_at: null, external_crm_id: null } as unknown as LeadDetail;
        vi.spyOn(api, 'get').mockImplementation((url: string) => Promise.resolve(url.includes('/notices') ? { data: [] } : url.includes('/leads/ld_1') ? detail : url.includes('/services/contacts/') ? { appointments: [], quotes: [] } : { pipelines: [], data: [] }));
        show(<LeadDrawer id="ld_1" onClose={() => undefined} />);
        expect(await screen.findByText('Se perdió, según Kommo · Muy caro')).toBeInTheDocument();
        expect(screen.getByText('Se creó, según Kommo')).toBeInTheDocument();
        expect(screen.getByText('Vino de Kommo: estaba en «Closed - lost»')).toBeInTheDocument();
        expect(screen.getByText('ana@correo.co')).toBeInTheDocument();
        expect(screen.queryByText('Primera respuesta')).toBeNull();
    });

    it('sale en el perfil de la persona', () => {
        show(<ServicesTab data={profile} error={null} onRetry={() => undefined} />);
        expect(screen.getByText('Cocina integral')).toBeInTheDocument();
        cleanup();
        show(<ContactLeadCard contactId="ct_1" services={profile} loading={false} />);
        expect(screen.getByText('Cocina integral')).toBeInTheDocument();
    });
});
