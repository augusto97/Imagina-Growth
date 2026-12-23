import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { homeDetailUrl } from '@/features/home/api';
import type { StrategySummary } from './types';
import { OutsideStrategies } from './CatalogParts';
import { YourStrategies } from './YourStrategies';

/* «Tus estrategias» arriba del catálogo con su dinero, su cambio y «Ver los pedidos» (0.34.0, revisión de módulos A7). */

afterEach(cleanup);

const workspace = { id: 'ws_1', name: 'Tienda Café', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', abilities: ['viewDashboards'] } as unknown as Workspace;

function wrap(node: ReactNode) {
    return (
        <MemoryRouter>
            <WorkspaceContext.Provider value={{ workspace, me: {} } as never}>{node}</WorkspaceContext.Provider>
        </MemoryRouter>
    );
}

function mine(key: StrategySummary['key'], name: string, revenue: string, orders: number, change: number | null): StrategySummary {
    return {
        key,
        name,
        goal: 'sell_again',
        status: 'active',
        problems: [],
        result: { revenue, orders, conversions: null, messages: null },
        change_pct: change,
        previous_revenue: '0.00',
    } as unknown as StrategySummary;
}

describe('«Tus estrategias» con su dinero (0.34.0, A7)', () => {
    it('muestra el dinero de cada una, la flecha del cambio y abre sus pedidos', async () => {
        const user = userEvent.setup();
        const onOrders = vi.fn();
        render(
            wrap(
                <YourStrategies
                    strategies={[mine('winback', 'Recupera clientes dormidos', '450000.00', 3, 50), mine('second_purchase', 'Segunda compra', '0.00', 0, null)]}
                    currency="COP"
                    open={(k) => `/w/ws_1/estrategias/${k}`}
                    onOrders={onOrders}
                />,
            ),
        );
        expect(screen.getByRole('heading', { name: 'Tus estrategias' })).toBeInTheDocument();
        const rows = screen.getAllByRole('listitem');
        expect(within(rows[0] as HTMLElement).getByRole('link', { name: /Recupera clientes dormidos/ })).toHaveAttribute('href', '/w/ws_1/estrategias/winback');
        expect(within(rows[0] as HTMLElement).getByText(/^Sube 50\s?%/)).toBeInTheDocument();
        // Sin pedidos, no hay nada que abrir ni flecha.
        expect(within(rows[1] as HTMLElement).queryByRole('button')).not.toBeInTheDocument();

        const orders = within(rows[0] as HTMLElement).getByRole('button', { name: 'Ver los 3 pedidos' });
        // Con el dedo crece hacia abajo: hacia arriba le quitaba media línea al nombre, que abre la estrategia.
        expect(orders).toHaveClass('igr:pointer-coarse:pb-3');
        expect(orders).not.toHaveClass('igr:pointer-coarse:py-2.5');
        await user.click(orders);
        expect(onOrders).toHaveBeenCalledWith(expect.objectContaining({ key: 'winback' }));
    });

    it('en un negocio de servicios dice ventas y no aparece si no hay ninguna prendida', () => {
        const { container } = render(wrap(<YourStrategies strategies={[]} currency="COP" open={() => '/'} onOrders={() => undefined} />));
        expect(container).toBeEmptyDOMElement();
        cleanup();
        render(wrap(<YourStrategies strategies={[mine('service_lead', 'Atiende cada lead', '900000.00', 1, null)]} currency="COP" services open={() => '/'} onOrders={() => undefined} />));
        expect(screen.getByRole('button', { name: 'Ver la venta' })).toBeInTheDocument();
    });

    it('«Ver los pedidos» pide las ventas de esa estrategia', () => {
        expect(homeDetailUrl('ws_1', 'strategy_sales', 'month', null, 'winback')).toBe('/api/w/ws_1/home/detail?metric=strategy_sales&period=month&strategy=winback');
        expect(homeDetailUrl('ws_1', 'generated', 'month', null, 'winback')).toBe('/api/w/ws_1/home/detail?metric=generated&period=month');
    });
});

describe('lo que se generó sin una estrategia (0.84.0, M4)', () => {
    it('dice cuánto fue y de dónde, con el enlace a Resultados', () => {
        const others = [
            { bucket: 'leads', name: 'Contactos ganados', revenue: '8790000.00', orders: 1 },
            { bucket: 'campaigns', name: 'Campañas', revenue: '210000.00', orders: 2 },
        ];
        render(wrap(<OutsideStrategies others={others} currency="COP" base="/w/ws_1" />));
        expect(screen.getByText(/Fuera de tus estrategias, la plataforma generó \$\s?9\.000\.000: Contactos ganados y Campañas\./)).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Ver de dónde salió' })).toHaveAttribute('href', '/w/ws_1/resultados');
    });

    it('sin nada por fuera no ocupa lugar', () => {
        const { container } = render(wrap(<OutsideStrategies others={[]} currency="COP" base="/w/ws_1" />));
        expect(container).toBeEmptyDOMElement();
    });
});
