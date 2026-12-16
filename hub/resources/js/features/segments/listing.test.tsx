import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import i18n from '@/lib/i18n';
import { computingCount, dayLabel, familyOptions, filterSections, pickSelected, sizeSeries } from './listing';
import { SegmentsPage } from './SegmentsPage';
import type { SegmentSummary } from './types';

const seg = (over: Partial<SegmentSummary>): SegmentSummary => ({
    id: 'sg_x',
    name: 'X',
    description: null,
    folder: null,
    kind: 'dynamic',
    is_system: false,
    system_key: null,
    audience: null,
    member_count: 0,
    revenue_ws: '0',
    channel_counts: {},
    last_computed_at: '2026-12-15T10:00:00Z',
    updated_at: '2026-12-15T10:00:00Z',
    ...over,
});

describe('la lista de grupos (0.61.0)', () => {
    const sections = [
        { family: 'custom' as const, items: [seg({ id: 'a', last_computed_at: null }), seg({ id: 'b', member_count: 0 })] },
        { family: 'services' as const, items: [] },
        { family: 'rfm' as const, items: [seg({ id: 'c', member_count: 12 })] },
        { family: 'library' as const, items: [seg({ id: 'd', member_count: 3 })] },
    ];

    it('el filtro ofrece «Todos» y solo las familias con grupos, con cuántos hay', () => {
        expect(familyOptions(sections)).toEqual([
            { value: 'all', count: 4 },
            { value: 'custom', count: 2 },
            { value: 'rfm', count: 1 },
            { value: 'library', count: 1 },
        ]);
        expect(filterSections(sections, 'rfm').map((s) => s.family)).toEqual(['rfm']);
        // Una familia que se quedó sin grupos (p. ej. por la búsqueda) no deja la lista en blanco.
        expect(filterSections(sections, 'services').map((s) => s.family)).toEqual(['custom', 'rfm', 'library']);
    });

    it('el panel abre el primero ya calculado con personas, o el que la persona eligió si sigue a la vista', () => {
        expect(pickSelected(sections, null)).toBe('c');
        expect(pickSelected(sections, 'd')).toBe('d');
        expect(pickSelected(sections, 'zz')).toBe('c');
        expect(pickSelected([{ family: 'custom', items: [seg({ id: 'only', last_computed_at: null })] }], null)).toBe('only');
        expect(pickSelected([], null)).toBeNull();
    });

    it('cuenta solo los dinámicos que esperan su primer cálculo', () => {
        expect(computingCount([seg({ last_computed_at: null }), seg({ kind: 'static', last_computed_at: null }), seg({})])).toBe(1);
    });
});

const workspace = {
    id: 'ws_tienda',
    name: 'Tienda',
    slug: 'tienda',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    business_type: 'store',
    abilities: ['viewWorkspace', 'manageMarketing', 'viewAllContacts', 'useInbox', 'viewDashboards'],
    requires_two_factor: false,
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Ana', email: 'ana@tienda.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [workspace], require_two_factor: false };

function wrap(node: ReactNode) {
    const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return (
        <QueryClientProvider client={qc}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

const json = (body: unknown) => Promise.resolve(new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } }));

describe('el tamaño en el tiempo (0.61.0)', () => {
    it('une cada punto con su día y no dibuja nada si no cuadran', () => {
        expect(sizeSeries({ points: [10, 12], change: 20, days: 2, dates: ['2026-12-01', '2026-12-02'] })).toEqual([
            { date: '2026-12-01', count: 10 },
            { date: '2026-12-02', count: 12 },
        ]);
        expect(sizeSeries({ points: [10, 12], change: 20, days: 2 })).toEqual([]);
        expect(sizeSeries({ points: [10, 12], change: 20, days: 2, dates: ['2026-12-01'] })).toEqual([]);
        expect(sizeSeries(null)).toEqual([]);
    });

    it('escribe el día sin correrse por la zona horaria', () => {
        expect(dayLabel('2026-12-01', 'es-CO')).toMatch(/^1 (de )?dic/);
        expect(dayLabel('2026-12-01', 'es-CO', true)).toBe('1 de diciembre');
        expect(dayLabel('no-es-fecha', 'es-CO')).toBe('no-es-fecha');
    });
});

describe('página de grupos de clientes (0.61.0)', () => {
    let segments: SegmentSummary[];
    let previews: number;

    beforeEach(async () => {
        await i18n.changeLanguage('es-CO');
        previews = 0;
        // Pantalla ancha: lista y panel al lado.
        vi.stubGlobal('matchMedia', (query: string) => ({ matches: query.includes('min-width'), media: query, addEventListener: () => undefined, removeEventListener: () => undefined }));
        vi.spyOn(globalThis, 'fetch').mockImplementation((input) => {
            const url = input instanceof Request ? input.url : input.toString();
            if (url.endsWith('/segments')) return json({ data: segments });
            if (url.endsWith('/segments/library')) return json({ system: [], templates: [] });
            if (url.includes('/members')) return json({ data: [{ id: 'ct_1', name: 'Laura Gómez', email: null, phone: null, city: 'Pereira', lifecycle_stage: 'customer', rfm_segment: null, orders_count: 2, revenue_total_ws: '180000', last_order_at: null, last_seen_at: null }], meta: { total: 1, current_page: 1, last_page: 1 } });
            if (url.endsWith('/segments/preview')) {
                previews++;
                return json({ count: 833, sample: [], channels: { email: 0, whatsapp: 0 }, value: { revenue_ws: '0', predicted_clv_ws: null }, took_ms: 4 });
            }
            return json({});
        });
    });

    afterEach(() => {
        cleanup();
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
    });

    it('muestra la tabla con el panel del grupo elegido y cambia de grupo al hacer clic en la fila', async () => {
        segments = [
            seg({ id: 'sg_1', name: 'Mis VIP', member_count: 40, channel_counts: { whatsapp: 10, email: 30 } }),
            seg({ id: 'sg_2', name: 'Campeones', is_system: true, system_key: 'rfm_champions', audience: 'store', member_count: 120 }),
        ];
        render(wrap(<SegmentsPage />));
        const panel = await screen.findByRole('region', { name: /Resumen del grupo Mis VIP/ });
        expect(within(panel).getByText('WhatsApp de marketing')).toBeInTheDocument();
        expect(await within(panel).findByText('Laura Gómez')).toBeInTheDocument();
        // Con grupos propios no salen las ideas para empezar.
        expect(screen.queryByText('Ideas para empezar')).toBeNull();
        // La fila elige el grupo para el panel (el nombre, en cambio, es el enlace al detalle).
        const row = screen.getAllByRole('row').find((r) => within(r).queryByText('Campeones') !== null);
        if (!row) throw new Error('Falta la fila de Campeones');
        fireEvent.click(row);
        expect(await screen.findByRole('region', { name: /Resumen del grupo Campeones/ })).toBeInTheDocument();
    });

    it('avisa una sola vez de los grupos que se calculan y, sin grupos propios, propone ideas con su cifra de hoy', async () => {
        segments = [
            seg({ id: 'sg_2', name: 'Campeones', is_system: true, system_key: 'rfm_champions', audience: 'store', last_computed_at: null }),
            seg({ id: 'sg_3', name: 'Leales', is_system: true, system_key: 'rfm_loyal', audience: 'store', last_computed_at: null }),
        ];
        render(wrap(<SegmentsPage />));
        expect(await screen.findByText(/Estamos calculando 2 grupos por primera vez/)).toBeInTheDocument();
        expect(screen.getByText('Ideas para empezar')).toBeInTheDocument();
        expect(screen.getByText('Compraron una sola vez')).toBeInTheDocument();
        await waitFor(() => expect(screen.getAllByText('833').length).toBe(4));
        expect(previews).toBe(4);
    });
});
