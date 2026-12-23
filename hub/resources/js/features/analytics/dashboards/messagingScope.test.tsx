import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import '@/lib/i18n';
import type { DashboardResponse, MessagingCounts, MessagingData } from '../api';
import { makeFormatters } from '../format';
import { MessagingDashboard } from './MessagingDashboard';

/*
 * Mensajería cuenta solo las ventas que llegaron después de un mensaje enviado (0.84.0, R20): lo dice a la vista y enlaza a lo
 * que se generó por los chats, que es otra cifra. Antes una clínica veía «$0» aquí y $8.790.000 en el Inicio.
 */

afterEach(cleanup);

const workspace = { id: 'ws_1', name: 'Clínica', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner', abilities: ['viewDashboards'] } as unknown as Workspace;
const none: MessagingCounts = {
    total: 0, sent: 0, delivered: 0, read: 0, opened: 0, clicked: 0, replied: 0, unsubscribed: 0, complained: 0, bounced: 0, failed: 0, orders: 0, revenue: 0, cost: null, cost_usd: 0, roi: null, cost_per_sale: null,
};

function show(patch: Partial<MessagingData>) {
    const data = {
        available: true, empty: false, totals: { ...none, total: 10, sent: 10, delivered: 9 }, compare: null, by_channel: [], by_source: [], by_source_total: 0, series: [], opens_exclude_mpp: true, chats: null,
        cost: { currency: 'COP', estimated: true, fx: { rate: 4100, date: '2026-12-22', source: 'x' }, attribution_url: 'https://example.com' }, ...patch,
    } as unknown as MessagingData;
    const response = { dashboard: 'messaging', period: { from: '2026-12-01', to: '2026-12-22', timezone: 'America/Bogota', granularity: 'day', compare: null }, filters: {}, currency: 'COP', data } as unknown as DashboardResponse<MessagingData>;
    render(
        <QueryClientProvider client={new QueryClient()}>
            <MemoryRouter initialEntries={['/w/ws_1/analitica/mensajeria?range=month']}>
                <WorkspaceContext.Provider value={{ workspace, me: undefined as never }}>
                    <TooltipProvider>
                        <MessagingDashboard response={response} data={data} fmt={makeFormatters('es-CO', 'COP')} base="/w/ws_1" catalog={undefined} />
                    </TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

describe('Mensajería dice qué cuenta', () => {
    it('sin tocar ninguna ayuda se lee qué ventas suma y cuánto se generó por los chats', () => {
        show({ chats: { total: 8790000, orders: 1 } });
        expect(screen.getByText(/Aquí solo suman las ventas que llegaron después de un mensaje enviado/)).toBeInTheDocument();
        expect(screen.getByRole('link', { name: /Por tus chats se generaron \$8.790.000/ })).toHaveAttribute('href', '/w/ws_1/resultados?range=month');
    });

    it('también cuando no salió ningún mensaje', () => {
        show({ empty: true, chats: { total: 8790000, orders: 1 } });
        expect(screen.getByRole('link', { name: /Por tus chats se generaron \$8.790.000/ })).toBeInTheDocument();
    });

    it('sin nada de los chats (o con un filtro), solo dice qué cuenta', () => {
        show({ chats: null });
        expect(screen.getByText(/Aquí solo suman las ventas/)).toBeInTheDocument();
        expect(screen.queryByRole('link', { name: /Por tus chats/ })).not.toBeInTheDocument();
    });

    it('si la tabla no muestra todas, lo dice', () => {
        show({ by_source: Array.from({ length: 30 }, (_, i) => ({ ...none, type: 'campaign' as const, id: `cmp_${i}`, name: `Campaña ${i}`, channels: ['email'] })), by_source_total: 47 });
        expect(screen.getByText('Salen las 30 que más vendieron o enviaron, de 47. Las demás están en Automatizaciones y Campañas.')).toBeInTheDocument();
    });
});
