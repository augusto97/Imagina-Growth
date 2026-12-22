import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import '@/lib/i18n';
import type { DashboardResponse, ProductsData } from './api';
import { CityFilter } from './components/CityFilter';
import { FilterNotes } from './components/FilterNotes';
import { MoneyGeneratedCard } from './components/MoneyGeneratedCard';
import { ProductsDashboard } from './dashboards/ProductsDashboard';
import { makeFormatters } from './format';

const workspace = { id: 'ws_1', name: 'Pinturas', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner', abilities: ['viewDashboards'] } as unknown as Workspace;

function show(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me: undefined as never }}>
                    <TooltipProvider>{node}</TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('el filtro de ciudad (0.76.0)', () => {
    it('se elige de la lista con pedidos, con búsqueda, y dice que las visitas son aproximadas', async () => {
        const user = userEvent.setup();
        const get = vi.spyOn(api, 'get').mockResolvedValue({ data: [{ city: 'Bogotá D.C.', orders: 1200 }, { city: 'Medellín', orders: 1 }] });
        const onChange = vi.fn();
        show(<CityFilter id="c" value="" onChange={onChange} />);

        const field = screen.getByRole('combobox', { name: 'Ciudad' });
        expect(get).not.toHaveBeenCalled();
        await user.click(field);
        expect(await screen.findByRole('option', { name: /Bogotá D\.C\..*1\.200 pedidos/ })).toBeInTheDocument();
        expect(screen.getByText(/visitas por ciudad son aproximadas/)).toBeInTheDocument();
        await user.type(field, 'mede');
        // Escribir no filtra el tablero: solo elegir de la lista.
        expect(onChange).not.toHaveBeenCalled();
        await vi.waitFor(() => expect(get).toHaveBeenLastCalledWith(expect.stringContaining('/analytics/cities?search=mede'), expect.anything()));
        await user.click(screen.getByRole('option', { name: /Medellín.*1 pedido/ }));
        expect(onChange).toHaveBeenCalledWith('Medellín');
        expect(screen.queryByRole('listbox')).not.toBeInTheDocument();
    });

    it('con el teclado se elige y con la equis se quita', async () => {
        const user = userEvent.setup();
        vi.spyOn(api, 'get').mockResolvedValue({ data: [{ city: 'Cali', orders: 3 }, { city: 'Pereira', orders: 2 }] });
        const onChange = vi.fn();
        show(<CityFilter id="c" value="Cali" onChange={onChange} />);
        await user.click(screen.getByRole('button', { name: 'Todas las ciudades' }));
        expect(onChange).toHaveBeenLastCalledWith('');
        await user.click(screen.getByRole('combobox'));
        await screen.findByRole('option', { name: /Pereira/ });
        await user.keyboard('{ArrowDown}{Enter}');
        expect(onChange).toHaveBeenLastCalledWith('Pereira');
    });
});

describe('lo que los filtros no alcanzan a ver (0.76.0)', () => {
    it('dice cuántos pedidos no traen el dispositivo y que la ciudad de las visitas es aproximada', () => {
        const { container, rerender } = show(<FilterNotes city="" ordersWithoutDevice={0} />);
        expect(container).toBeEmptyDOMElement();
        rerender(
            <WorkspaceContext.Provider value={{ workspace, me: undefined as never }}>
                <FilterNotes city="Cali" ordersWithoutDevice={12} />
            </WorkspaceContext.Provider>,
        );
        expect(screen.getByText(/12 pedidos no dicen desde qué dispositivo/)).toBeInTheDocument();
        expect(screen.getByText(/Los pedidos de Cali salen de la dirección de envío/)).toBeInTheDocument();
    });
});

describe('productos de varias tiendas (0.76.0)', () => {
    const product = { product_id: '88', name: 'Pintura', views: 1, add_to_carts: 0, orders: 1, units: 1, revenue: 10, view_to_purchase: 0, cart_abandonment: null, stock_qty: null, days_of_stock: null };
    const data = (stores: (string | null)[]): ProductsData => ({ products: stores.map((store) => ({ ...product, store })), viewed_not_sold: [], entry_products: [], bought_together: [] });
    const dashboard = (d: ProductsData) => (
        <ProductsDashboard response={{ dashboard: 'products', period: { from: '2026-12-01', to: '2026-12-22' }, currency: 'COP', data: d } as unknown as DashboardResponse<ProductsData>} data={d} fmt={makeFormatters('es-CO', 'COP')} base="/w/ws_1" catalog={undefined} />
    );

    it('la columna «Tienda» sale solo si hay más de una', () => {
        const { unmount } = show(dashboard(data(['caracas.com', 'valencia.com'])));
        expect(screen.getAllByText('Tienda').length).toBeGreaterThan(0);
        expect(screen.getByText('valencia.com')).toBeInTheDocument();
        unmount();
        show(dashboard(data([null])));
        expect(screen.queryByText('Tienda')).not.toBeInTheDocument();
    });
});

it('«Dinero generado» dice que no usa los filtros cuando hay uno puesto', () => {
    const data = { revenue: 7826300, orders: 8, share_pct: 14.4, modules: [] } as unknown as Parameters<typeof MoneyGeneratedCard>[0]['data'];
    show(<MoneyGeneratedCard data={data} money={(v) => String(v)} base="/w/ws_1" filtered />);
    expect(screen.getByText(/aquí no aplican los filtros/)).toBeInTheDocument();
    cleanup();
    show(<MoneyGeneratedCard data={data} money={(v) => String(v)} base="/w/ws_1" />);
    expect(screen.queryByText(/no aplican los filtros/)).not.toBeInTheDocument();
});
