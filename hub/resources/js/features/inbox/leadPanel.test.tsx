import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { BRIEF_KEYS, type Brief } from '@/features/leads/types';
import type { HighlightItem } from '@/features/contacts/highlights';
import { ContactPanel } from './ContactPanel';
import type { ContactPanelData } from './types';

/* El lead en el perfil del chat no repite lo que ya dicen los destacados de arriba (0.20.0). */

const workspace = {
    id: 'ws_1',
    name: 'Consultores Andinos',
    slug: 'andinos',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'manageInbox'],
    capabilities: { store: false, services: true },
    business_type: 'services',
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueño', email: 'dueno@andinos.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

const brief = Object.fromEntries(BRIEF_KEYS.map((k) => [k, null])) as Brief;

const data: ContactPanelData = {
    contact: { id: 'cnt_1', name: 'Laura Gómez', phone: '+57 300 *** 4567', city: 'Manizales', lifecycle_stage: 'lead', orders_count: 0, revenue_total: '0', rfm_segment: null, points: 0, tier: null, wallet: '0' },
    orders: [],
    cart: null,
    segments: [],
    last_product_viewed: null,
    origin: { ad: false, source: null, first_source: null },
    lead: { id: 'ld_1', stage: 'proposal', stage_label: 'Propuesta enviada', service: null, score: 72, temperature: 'hot', owner: null, brief, brief_updated_at: null, qualification: null, can_open: false },
    ai_memory: null,
};

function wrap(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

function answer(items: HighlightItem[]) {
    return (path: string) =>
        Promise.resolve(
            path.endsWith('/panel')
                ? data
                : path.endsWith('/contact-suggestions')
                  ? { data: [] }
                  : path.endsWith('/highlights')
                    ? { kind: 'services', items }
                    : { lines: [], source: 'fallback', generated_at: null, kind: 'services' },
        );
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('el lead en el perfil del chat', () => {
    it('la etapa se dice una vez, arriba en «En qué va», y la temperatura no se repite con los destacados', async () => {
        vi.spyOn(api, 'get').mockImplementation(
            answer([
                { key: 'lead_stage', value: { stage: 'proposal', label: 'Propuesta enviada', service: null, open: true } },
                { key: 'temperature', value: { temperature: 'hot', score: 72 } },
            ]),
        );
        render(wrap(<ContactPanel id="cnv_1" />));
        // Los destacados llegan después del perfil: cuando dicen «Caliente · 72», el recuadro del lead ya no lo repite.
        expect(await screen.findByText('Caliente · 72')).toBeTruthy();
        await waitFor(() => expect(screen.queryByText('Caliente · 72 de 100')).toBeNull());
        expect(screen.getAllByText(/Propuesta enviada/)).toHaveLength(1);
    });

    it('si los destacados no traen la temperatura, el recuadro del lead la muestra', async () => {
        vi.spyOn(api, 'get').mockImplementation(answer([]));
        render(wrap(<ContactPanel id="cnv_1" />));
        expect(await screen.findByText('Propuesta enviada')).toBeTruthy();
        expect(screen.getByText('Caliente · 72 de 100')).toBeTruthy();
    });
});
