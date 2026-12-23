import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeAll, beforeEach, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { loadTexts } from '@/lib/i18n';
import type { WatchSettings, WatchSummary } from './api';
import { WatchesPage } from './WatchesPage';

/*
 * «Avisos de stock y precio» (0.84.0): en un negocio de servicios no se ofrece, el periodo sale solo cuando hay algo que contar y las
 * plantillas van por canal, solo de los que están encendidos.
 */

const workspace = (business_type: 'store' | 'services') =>
    ({ id: 'ws_1', name: 'Pinturas', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', role: 'owner', abilities: ['viewDashboards', 'manageMarketing'], business_type }) as unknown as Workspace;

const settings: WatchSettings = {
    enabled: true,
    channels: ['whatsapp', 'email'],
    templates: { back_in_stock: { whatsapp: null, email: null, sms: null, push: null }, price_drop: { whatsapp: null, email: null, sms: null, push: null } },
    library: { back_in_stock: { email: true }, price_drop: { email: true } },
    available_templates: [],
    push_available: false,
} as unknown as WatchSettings;

const summary = (active: number): WatchSummary => ({
    days: 90,
    currency: 'COP',
    totals: { active, active_back_in_stock: active, active_price_drop: 0, notified: 0, notified_in_range: 0, cancelled: 0, orders_after: 0, revenue_after: '0', buyers_after: 0, conversion_rate: null },
    weekly: [],
    top_products: [],
    sale_window_days: 7,
    settings,
});

let active = 0;
let rows: unknown[] = [];
const get = vi.spyOn(api, 'get');

function open(type: 'store' | 'services' = 'store') {
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace: workspace(type), me: { workspaces: [] } as never }}>
                <TooltipProvider>
                    <MemoryRouter>
                        <WatchesPage />
                    </MemoryRouter>
                </TooltipProvider>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

beforeAll(() => loadTexts(['onsite-commerce', 'strategies']));
beforeEach(() => {
    active = 0;
    rows = [];
    get.mockReset();
    get.mockImplementation((url: string) =>
        (url.includes('/watches/summary') ? Promise.resolve(summary(active)) : url.includes('/watches') ? Promise.resolve({ data: rows, total: rows.length, page: 1, per_page: 25 }) : Promise.reject(new Error(url))),
    );
});
afterEach(cleanup);

it('en un negocio de servicios dice que es para tiendas y no muestra ajustes', () => {
    open('services');
    expect(screen.getByRole('heading', { level: 1, name: 'Avisos de stock y precio' })).toBeInTheDocument();
    expect(screen.getByText('Esto es para tiendas en línea')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Ver estrategias para tu negocio' })).toHaveAttribute('href', '/w/ws_1/estrategias');
    expect(screen.queryByText('Ajustes de los avisos')).toBeNull();
    expect(get).not.toHaveBeenCalled();
});

it('el periodo sale solo cuando ya hay avisos', async () => {
    open();
    expect(await screen.findByText('Todavía nadie ha pedido un aviso')).toBeInTheDocument();
    expect(screen.queryByRole('radiogroup', { name: 'Periodo' })).toBeNull();
    cleanup();
    active = 3;
    open();
    expect(await screen.findByText('Esperando aviso')).toBeInTheDocument();
    expect(screen.getByRole('radiogroup', { name: 'Periodo' })).toBeInTheDocument();
});

it('las plantillas van por canal, solo de los canales encendidos', async () => {
    open();
    const group = await screen.findByRole('group', { name: 'Avísame cuando vuelva' });
    expect(within(group).getAllByRole('combobox')).toHaveLength(2);
    expect(within(group).getByLabelText('WhatsApp')).toHaveDisplayValue('Elige una plantilla');
    expect(within(group).getByLabelText('Correo')).toHaveDisplayValue('La de la biblioteca');
    expect(within(group).queryByLabelText('SMS')).toBeNull();
});

it('dice en palabras por qué un aviso no ha salido, también cuando el motivo es nuevo', async () => {
    active = 2;
    const base = { kind: 'back_in_stock', status: 'active', channel: 'whatsapp', product: { id: 'p', name: 'Vinilo', image: null, in_stock: true }, contact: null, threshold: null, notified_price: null, created_at: '2026-12-10 15:00:00', notified_at: null, next_attempt_at: null };
    rows = [
        { ...base, id: 'w1', last_reason: 'active_chat' },
        { ...base, id: 'w2', last_reason: 'motivo_que_no_existe' },
    ];
    open();
    expect(await screen.findByText('Estaba conversando con tu equipo: se aplazó')).toBeInTheDocument();
    expect(screen.getByText('No se pudo avisar')).toBeInTheDocument();
    expect(screen.queryByText(/motivo_que_no_existe|active_chat/)).toBeNull();
});
