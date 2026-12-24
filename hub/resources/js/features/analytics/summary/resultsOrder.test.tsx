import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import type { ServicesResults } from '@/features/services/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import '@/lib/i18n';
import type { SummaryData } from '../api';
import { ResultsSummaryPage } from './ResultsSummaryPage';
import { SERVICES_TILES } from './ServicesTiles';

/* Resultados (0.84.0, auditoría 84 M1): «Qué hacer ahora» va debajo de la cifra principal, no después de todas las gráficas. */

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

const summary = (patch: Partial<SummaryData> = {}): SummaryData => ({
    business_type: 'store',
    conversations: {
        state: 'live',
        total: 1_648_100,
        orders: 4,
        ai: { revenue: 1_461_400, orders: 3 },
        team: { revenue: 186_700, orders: 1 },
        leads: { revenue: 0, orders: 0 },
        share_pct: 0.9,
        window_days: 5,
        previous: null,
        change_pct: null,
        funnel: { chats: 11, replied: 11, linked: 3, bought: 4 },
        quality: { scored: 0, average: null },
    } as unknown as SummaryData['conversations'],
    sales: { totals: { revenue: 175_081_000, orders: 260, aov: 673_388, new_customers: 81 }, compare: null },
    series: [{ date: '2026-12-01', revenue: 9_000_000, orders: 10 }],
    generated: { total: 4_583_300, orders: 8, store_total: 175_081_000, store_orders: 260, share_pct: 2.6, previous: null, change_pct: null },
    by_strategy: [],
    by_channel: [],
    insights: [{ id: 'ins_1', detector: 'stockout_forecast', severity: 'opportunity', title: 'Tijeras de podar se agota en 10 días', impact: 7_400_000 }] as unknown as SummaryData['insights'],
    ...patch,
});

const zeroKpi = { value: 0, previous: null, change_pct: null };
const services = {
    period: { from: '2026-12-01', to: '2026-12-23', timezone: 'America/Bogota' },
    currency: 'COP',
    units: {},
    kpis: Object.fromEntries(SERVICES_TILES.map((key) => [key, zeroKpi])),
    leads: {
        total: 0,
        conversion_rate: null,
        open: { count: 0, hot: 0, unanswered: 0 },
        first_response: { answered: 0, unanswered: 0, median_seconds: null, within_15m: 0, within_15m_rate: null },
        by_source: [],
        by_origin: [],
        series: [],
        funnel: { pipeline: { id: 'pip_1', name: 'Ventas' }, stages: [] },
    },
    appointments: { booked: 0, completed: 0, no_show: 0, cancelled: 0, pending: 0, confirmed: 0, upcoming: 0, attendance_rate: null },
    quotes: { sent: 0, from_calculator: 0, proposals: 0, accepted: 0, accepted_value: '0', acceptance_rate: null, stages: [] },
    won: { count: 0, value: '0' },
    attribution: { window_days: 7, won: 0, platform_value: '0', groups: [], flows: [], campaigns: [] },
} as unknown as ServicesResults;

const json = (body: unknown) => Promise.resolve(new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } }));

function show(data: SummaryData, businessType: 'store' | 'services', results: Partial<ServicesResults> = {}) {
    vi.stubGlobal(
        'fetch',
        vi.fn((input: RequestInfo | URL) => {
            const url = input instanceof Request ? input.url : String(input);
            if (url.includes('/analytics/summary')) {
                return json({
                    dashboard: 'summary',
                    period: { from: '2026-12-01', to: '2026-12-23', timezone: 'America/Bogota', granularity: 'day', compare: null },
                    filters: {},
                    currency: 'COP',
                    data,
                    took_ms: 1,
                });
            }
            return json(url.includes('/services/results') ? { data: { ...services, ...results }, ...services, ...results } : {});
        }),
    );
    const workspace = {
        id: 'ws_1',
        name: 'Tienda',
        country: 'CO',
        timezone: 'America/Bogota',
        currency: 'COP',
        locale: 'es-CO',
        settings: {},
        status: 'active',
        role: 'owner',
        business_type: businessType,
        abilities: ['viewDashboards', 'useInbox', 'manageMarketing', 'viewAllContacts', 'useLeads'],
    } as unknown as Workspace;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <TooltipProvider>
                <MemoryRouter initialEntries={['/w/ws_1/resultados']}>
                    <WorkspaceContext.Provider value={{ workspace, me: { user: { is_platform_admin: false } } as never }}>
                        <ResultsSummaryPage />
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </TooltipProvider>
        </QueryClientProvider>,
    );
}

/** Los títulos de la pantalla, en el orden en que se leen. */
const headings = () => screen.getAllByRole('heading', { level: 2 }).map((h) => h.textContent);

describe('el orden de Resultados', () => {
    it('en una tienda: la cifra principal, «Qué hacer ahora» y después los chats', async () => {
        show(summary(), 'store');
        await screen.findByRole('heading', { name: 'Qué hacer ahora' });
        const order = headings();
        expect(order.indexOf('Qué hacer ahora')).toBe(1);
        expect(order.indexOf('Qué hacer ahora')).toBeLessThan(order.indexOf('Ventas por tus chats'));
        expect(screen.getAllByRole('heading', { name: 'Qué hacer ahora' })).toHaveLength(1);
    });

    it('en un negocio de servicios, igual', async () => {
        show(summary({ business_type: 'services' }), 'services');
        await screen.findByRole('heading', { name: 'Qué hacer ahora' });
        const order = headings();
        expect(order.indexOf('Qué hacer ahora')).toBe(1);
        expect(order.indexOf('Qué hacer ahora')).toBeLessThan(order.indexOf('Ventas por tus chats'));
    });

    it('las cotizaciones dicen cuántas se hicieron aquí y llevan a ellas (0.92.0)', async () => {
        const none = { sent: 0, from_calculator: 0, proposals: 0, made: 0, accepted: 0, accepted_value: '0', acceptance_rate: null, stages: [] };
        show(summary({ business_type: 'services' }), 'services', { quotes: none });
        expect(await screen.findByRole('link', { name: 'Hacer una cotización' })).toHaveAttribute('href', '/w/ws_1/leads?tab=cotizaciones&cotizar=nueva');
        expect(screen.getByRole('link', { name: 'Configurar el cotizador' })).toBeInTheDocument();
        cleanup();

        show(summary({ business_type: 'services' }), 'services', { quotes: { ...none, sent: 4, made: 4, accepted: 1, accepted_value: '2000000', acceptance_rate: 0.25 } });
        const strip = await screen.findByLabelText('Cotizaciones');
        expect(strip).toHaveTextContent(/Enviadas4Hechas aquí4Aceptadas1Aceptación25/);
        expect(within(strip).getByRole('link', { name: /Hechas aquí/ })).toHaveAttribute('href', '/w/ws_1/leads?tab=cotizaciones&estado=all');
        cleanup();

        show(summary({ business_type: 'services' }), 'services', { quotes: { ...none, sent: 5, from_calculator: 3, made: 2 } });
        expect(await screen.findByLabelText('Cotizaciones')).toHaveTextContent(/Enviadas5Hechas aquí2Del cotizador3/);
        cleanup();

        // Sin ninguna hecha aquí, como siempre.
        show(summary({ business_type: 'services' }), 'services', { quotes: { ...none, sent: 5, from_calculator: 5 } });
        expect(await screen.findByLabelText('Cotizaciones')).not.toHaveTextContent('Hechas aquí');
    });

    it('cada canal dice cuánto fue por tus chats, sin otra fila que se sume dos veces (0.84.0, M3)', async () => {
        show(
            summary({
                by_channel: [
                    { channel: 'whatsapp', revenue: 3_122_000, orders: 5, chats: 1_461_400, previous: null },
                    { channel: 'web', revenue: 186_700, orders: 1, chats: 186_700, previous: null },
                    { channel: 'email', revenue: 90_000, orders: 1, chats: 0, previous: null },
                ],
            }),
            'store',
        );
        const card = (await screen.findByText('Por dónde llegó cada venta. Lo de tus chats ya está dentro de su canal.')).closest('div')?.parentElement as HTMLElement;
        expect(within(card).getByText(/^Tus automatizaciones, campañas y chats por WhatsApp\. Incluye \$\s?1\.461\.400 por tus chats\.$/)).toBeInTheDocument();
        expect(within(card).getByText(/Todo por tus chats\.$/)).toBeInTheDocument();
        expect(within(card).getAllByText(/por tus chats/)).toHaveLength(2);
        expect(screen.queryByText(/Chats con el agente/)).not.toBeInTheDocument();
    });

    it('sin nada por hacer no empuja las cifras: el aviso queda antes de los tableros', async () => {
        show(summary({ insights: [] }), 'store');
        await screen.findByRole('heading', { name: 'Qué hacer ahora' });
        await waitFor(() => expect(headings()).toContain('Mira el detalle en tus tableros'));
        const order = headings();
        expect(order.indexOf('Qué hacer ahora')).toBe(order.indexOf('Mira el detalle en tus tableros') - 1);
    });
});
