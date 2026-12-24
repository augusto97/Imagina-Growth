import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { loadAllTexts } from '@/lib/i18n';
import { SegmentBuilderPage } from './SegmentBuilderPage';
import { SegmentDetailPage } from './SegmentDetailPage';
import type { SegmentDetail } from './types';

/* El detalle de un grupo y «Nuevo grupo» (0.84.0): lo vacío se dice una vez y lo primero es a quién buscar. */

const workspace = {
    id: 'ws_1', name: 'Clínica Sonrisa', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, role: 'owner', business_type: 'services',
    abilities: ['viewWorkspace', 'viewDashboards', 'manageMarketing', 'viewAllContacts', 'useInbox'], modules: ['inbox', 'services', 'flows', 'campaigns'],
} as unknown as Workspace;

const group = (over: Partial<SegmentDetail> = {}): SegmentDetail => ({
    id: 'sg_1', name: 'De mi ciudad', description: null, folder: null, kind: 'dynamic', is_system: false, system_key: null, audience: null, member_count: 0, revenue_ws: '0', channel_counts: {},
    last_computed_at: '2026-12-10T12:00:00Z', updated_at: null, definition: { op: 'and', conditions: [{ type: 'attribute', field: 'city', operator: 'equals', value: 'Manizales' }] }, ...over,
});
const options = { segments: [], rfm_segments: [], relationships: [], events: [], fields: [], tags: [], channels: [], flows: [], campaigns: [], loyalty_tiers: [], chat_topics: [], chat_outcomes: [], stages: [], services: [], products: [], categories: [] };

const mount = (url: string, segment = group()) => {
    vi.spyOn(api, 'get').mockImplementation((path: string) => {
        if (path.includes('/segments/options')) return Promise.resolve(options);
        if (path.includes('/members')) return Promise.resolve({ data: [], meta: { total: 0, page: 1, per_page: 25 } });
        if (/\/segments\/sg_1$/.test(path)) return Promise.resolve(segment);
        return Promise.resolve({ data: [] });
    });
    render(
        <MemoryRouter initialEntries={[url]}>
            <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1' }, workspaces: [workspace] } as unknown as Me }}>
                        <Routes>
                            <Route path="/w/:ws/segmentos/nuevo" element={<SegmentBuilderPage />} />
                            <Route path="/w/:ws/segmentos/:segmentId" element={<SegmentDetailPage />} />
                        </Routes>
                    </WorkspaceContext.Provider>
                </TooltipProvider>
            </QueryClientProvider>
        </MemoryRouter>,
    );
};

beforeAll(() => loadAllTexts());
beforeEach(() => vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} }));
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('Un grupo sin nadie', () => {
    it('lo dice una sola vez, con sus condiciones y cómo cambiarlas, sin cifras en cero ni una campaña apagada', async () => {
        mount('/w/ws_1/segmentos/sg_1');
        expect(await screen.findByText('Nadie cumple todavía')).toBeInTheDocument();
        expect(screen.getAllByText(/Nadie cumple/)).toHaveLength(1);
        expect(screen.getByRole('link', { name: 'Editar condiciones' })).toHaveAttribute('href', '/w/ws_1/segmentos/sg_1/editar');
        expect(screen.getByText('Condiciones')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Enviar campaña' })).toBeNull();
        expect(screen.queryByText('WhatsApp de marketing')).toBeNull();
        expect(screen.queryByText('Personas en el grupo')).toBeNull();
        expect(screen.queryByText('0')).toBeNull();
        // Lo que sí sirve con cero personas: que arranque algo cuando entre la primera.
        expect(screen.getByRole('button', { name: 'Crear automatización' })).toBeInTheDocument();
    });

    it('si es una lista fija, dice de dónde se agregan', async () => {
        mount('/w/ws_1/segmentos/sg_1', group({ kind: 'static', definition: null }));
        expect(await screen.findByText('Este grupo está vacío')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Ir a Personas' })).toHaveAttribute('href', '/w/ws_1/contactos');
    });

    it('con gente, la campaña y a quiénes escribir siguen ahí', async () => {
        mount('/w/ws_1/segmentos/sg_1', group({ member_count: 4, channel_counts: { whatsapp: 3 } }));
        expect(await screen.findByRole('button', { name: 'Enviar campaña' })).toBeEnabled();
        expect(screen.getByText('WhatsApp de marketing')).toBeInTheDocument();
    });
});

describe('Nuevo grupo', () => {
    it('no propone ideas donde hoy no entra nadie; si en ninguna, las deja todas y sin ceros', async () => {
        const count = vi.fn((definition: string) => (definition.includes('birthday') ? 0 : 31));
        vi.stubGlobal('fetch', vi.fn((_url: string, init?: { body?: string }) => Promise.resolve(new Response(JSON.stringify({ count: count(init?.body ?? ''), channels: { whatsapp: 0, email: 0 }, value: { revenue_ws: '0', predicted_clv_ws: null }, sample: [], took_ms: 3 }), { status: 200, headers: { 'Content-Type': 'application/json' } }))));
        mount('/w/ws_1/segmentos/nuevo');
        expect(await screen.findAllByText('31')).toHaveLength(3);
        expect(screen.queryByText('Cumplen años este mes')).toBeNull();
        cleanup();

        count.mockReturnValue(0);
        mount('/w/ws_1/segmentos/nuevo');
        expect(await screen.findByText('Cumplen años este mes')).toBeInTheDocument();
        await vi.waitFor(() => screen.queryAllByText('0').forEach((zero) => expect(zero.parentElement).toHaveClass('igr:hidden')));
    });

    it('primero a quién buscar y después el nombre, con un solo botón lleno', async () => {
        mount('/w/ws_1/segmentos/nuevo');
        const start = await screen.findByText('¿A quién quieres encontrar?');
        const name = screen.getByRole('textbox', { name: 'Nombre' });
        expect(start.compareDocumentPosition(name) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
        expect(screen.getAllByRole('button').filter((b) => /(^|\s)igr:bg-primary(\s|$)/.test(b.className)).map((b) => b.textContent)).toEqual([expect.stringContaining('Crear grupo')]);
    });
});
