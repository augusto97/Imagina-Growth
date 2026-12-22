import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { OrderSettings } from './OrderSettingsCard';

const get = vi.hoisted(() => vi.fn());
const put = vi.hoisted(() => vi.fn());
vi.mock('@/lib/api', async (importOriginal) => ({ ...(await importOriginal<typeof import('@/lib/api')>()), api: { get, put } }));

const { OrderSettingsCard } = await import('./OrderSettingsCard');

/* Qué cuenta como venta y cómo se cobra cada método de pago (0.75.0). */

const settings: OrderSettings = {
    from_store: true,
    statuses: [
        { id: 'processing', name: 'Procesando' },
        { id: 'completed', name: 'Completado' },
        { id: 'empacado', name: 'Empacado' },
    ],
    methods: [
        { id: 'wompi', name: 'Wompi' },
        { id: 'bacs', name: 'Transferencia' },
        { id: 'domicilio', name: 'Pagas al recibir' },
    ],
    paid_statuses: ['processing', 'completed'],
    cod_methods: [],
    cod_paid_statuses: ['completed'],
    manual_methods: ['bacs'],
};

function show(canManage = true, data: OrderSettings = settings) {
    get.mockResolvedValue({ data });
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <OrderSettingsCard workspaceId="ws_1" siteId="st_1" canManage={canManage} />
        </QueryClientProvider>,
    );
}

beforeEach(() => {
    put.mockImplementation((_url: string, body: object) => Promise.resolve({ data: { ...settings, ...body } }));
});
afterEach(() => {
    cleanup();
    vi.clearAllMocks();
});

describe('Qué cuenta como venta', () => {
    it('muestra lo que la tienda tiene, con sus nombres, y guarda el cambio', async () => {
        show();
        const paid = await screen.findByRole('group', { name: 'Un pedido cuenta como venta cuando está' });
        expect(within(paid).getByRole('button', { name: 'Procesando' })).toHaveAttribute('aria-pressed', 'true');
        expect(screen.getByLabelText('Wompi')).toHaveValue('online');
        expect(screen.getByLabelText('Transferencia')).toHaveValue('manual');
        expect(screen.getByRole('button', { name: 'Guardar' })).toBeDisabled();
        expect(screen.queryByText('Elige el estado en el que ya recibiste el dinero.')).not.toBeInTheDocument();

        fireEvent.click(within(paid).getByRole('button', { name: 'Empacado' }));
        fireEvent.change(screen.getByLabelText('Pagas al recibir'), { target: { value: 'cod' } });
        fireEvent.change(screen.getByLabelText('Transferencia'), { target: { value: 'online' } });
        fireEvent.click(screen.getByRole('button', { name: 'Guardar' }));
        await waitFor(() =>
            expect(put).toHaveBeenCalledWith('/api/w/ws_1/sites/st_1/order-settings', {
                paid_statuses: ['processing', 'completed', 'empacado'],
                cod_methods: ['domicilio'],
                cod_paid_statuses: ['completed'],
                manual_methods: [],
            }),
        );
        await waitFor(() => expect(screen.getByRole('button', { name: 'Guardar' })).toBeDisabled());
    });

    it('no deja guardar sin estados y pide en cuál se cobra la contraentrega', async () => {
        show(true, { ...settings, cod_methods: ['domicilio'] });
        const cod = await screen.findByRole('group', { name: 'Un pedido contra entrega cuenta como venta cuando está' });
        fireEvent.click(within(cod).getByRole('button', { name: 'Completado' }));
        expect(screen.getByText('Elige en qué estado queda cobrado un pedido contra entrega.')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Guardar' })).toBeDisabled();
    });

    it('quien no administra lo ve sin poder cambiarlo, y avisa si el plugin es viejo', async () => {
        show(false, { ...settings, from_store: false });
        expect(await screen.findByText(/Actualiza el plugin para verlos todos/)).toBeInTheDocument();
        expect(screen.getByLabelText('Wompi')).toBeDisabled();
        expect(screen.queryByRole('button', { name: 'Guardar' })).not.toBeInTheDocument();
    });
});
