import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { InsightsPage } from '@/features/insights/InsightsPage';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import '@/lib/i18n';
import type { CustomersData, DashboardResponse } from './api';
import { CustomersDashboard } from './dashboards/CustomersDashboard';
import { makeFormatters } from './format';

/*
 * Lo que se calcula de noche dice de cuándo es (0.84.0, auditoría 84 M2): el mapa de clientes y las recomendaciones. Si una
 * noche se salta, lo dice en ámbar en lugar de mostrar lo viejo como si fuera de hoy.
 */

const workspace = { id: 'ws_1', name: 'Taller', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner', abilities: ['viewDashboards', 'manageMarketing'] } as unknown as Workspace;

function show(node: ReactNode) {
    return render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me: undefined as never }}>
                    <TooltipProvider>{node}</TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

const hoursAgo = (h: number) => new Date(Date.now() - h * 3_600_000).toISOString();

function customers(computedAt: string | null, buyers = 12): DashboardResponse<CustomersData> {
    return {
        dashboard: 'customers',
        period: { from: '2026-12-01', to: '2026-12-23', timezone: 'America/Bogota', granularity: 'day', compare: null },
        filters: {},
        currency: 'COP',
        data: {
            rfm: {
                segments: [{ segment: 'champions', customers: buyers, revenue: 1000, revenue_share: 1, recency_days: 3, avg_orders: 4, system_segment: 'rfm_champions' }],
                grid: [{ r: 5, f: 5, customers: buyers }],
                computed_at: computedAt,
            },
            cohorts: [],
            repurchase: { window_months: 12, buyers, repeat_buyers: 4, rate: 0.33, median_days_to_second: 20, second_purchases: 4 },
            concentration: { customers: buyers, top10_share: 0.4, top20_share: 0.6, total_revenue: 1000 },
            new_vs_returning: [],
        },
        took_ms: 3,
    };
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('de cuándo es lo que se calcula de noche', () => {
    const dashboard = (response: DashboardResponse<CustomersData>) => (
        <CustomersDashboard response={response} data={response.data} fmt={makeFormatters('es-CO', 'COP', 'America/Bogota')} base="/w/ws_1" catalog={undefined} />
    );

    it('el mapa de clientes: con la de anoche, solo la fecha; si se saltó, en ámbar', () => {
        const { unmount } = show(dashboard(customers(hoursAgo(8))));
        expect(screen.getByText(/^Cifras al /)).not.toHaveAttribute('data-late');
        unmount();
        show(dashboard(customers(hoursAgo(50))));
        expect(screen.getByText(/^Cifras al .*La actualización de anoche no salió; se repite sola\./)).toHaveAttribute('data-late');
    });

    it('sin clientes que mostrar no habla de fechas', () => {
        show(dashboard(customers(hoursAgo(500), 0)));
        expect(screen.queryByText(/Cifras al/)).toBeNull();
    });

    it('los grupos sin clientes van en una frase y la cuadrícula habla en palabras, no en «R5» y «F5»', () => {
        const response = customers(hoursAgo(8));
        response.data.rfm.segments.push({ segment: 'lost', customers: 0, revenue: 0, revenue_share: 0, recency_days: null, avg_orders: 0, system_segment: 'rfm_lost' });
        show(dashboard(response));
        expect(screen.getByRole('button', { name: /Campeones.*12 clientes/ })).toBeTruthy();
        expect(screen.queryByRole('button', { name: /Perdidos/ })).toBeNull();
        expect(screen.getByText('Sin clientes ahora: Perdidos.')).toBeTruthy();
        expect(screen.getByRole('rowheader', { name: 'Muy seguido' })).toBeTruthy();
        expect(screen.getByRole('columnheader', { name: 'Hace poco' })).toBeTruthy();
        expect(screen.queryByText(/^[RFM]\d+$/)).toBeNull();
    });

    it('las recomendaciones dicen cuándo se revisaron', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({
            data: [],
            meta: { open: 0, impact_open: 0, actioned_month: 0, impact_actioned_month: 0, by_category: {}, checked_at: hoursAgo(60) },
        });
        show(<InsightsPage />);
        expect(await screen.findByText(/^Última revisión: .*La actualización de anoche no salió/)).toHaveAttribute('data-late');
    });
});
