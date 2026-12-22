import '@/lib/i18n';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { api } from '@/lib/api';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { ProductDialog } from './SellDialogs';

const workspace = { id: 'ws_1', currency: 'COP', locale: 'es-CO', timezone: 'America/Bogota' } as unknown as Workspace;
const product = (id: string, name: string) => ({ id, name, sku: null, price: '80000', currency: 'COP', in_stock: true, image: null, url: null });

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

/** El enlace de pago directo no cobra el envío ni pide la dirección (0.75.0): solo sale si la tienda dice que nada se envía. */
describe('enlace de pago directo', () => {
    const open = (direct: boolean | null) => {
        const get = vi.spyOn(api, 'get').mockImplementation((path: string) => {
            if (path.includes('/direct-payment')) return direct === null ? Promise.reject(new Error('sin tienda')) : Promise.resolve({ direct });
            return Promise.resolve({ data: [product('88', 'Pintura'), product('90', 'Asesoría')] });
        });
        const onSend = vi.fn();
        render(
            <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
                <WorkspaceContext.Provider value={{ workspace, me: {} as Me }}>
                    <ProductDialog open onOpenChange={() => {}} onSend={onSend} busy={false} conversationId="cnv_1" />
                </WorkspaceContext.Provider>
            </QueryClientProvider>,
        );
        const asked = () => get.mock.calls.map((c) => c[0]).filter((p) => p.includes('/direct-payment'));
        return { onSend, asked };
    };
    const payment = () => screen.queryByRole('button', { name: 'Enviar enlace de pago' });

    it('con un producto que se envía solo queda el carrito listo, y dice por qué', async () => {
        const { onSend, asked } = open(false);
        expect(asked()).toEqual([]);
        fireEvent.click(await screen.findByRole('button', { name: 'Agregar uno de Pintura' }));
        await waitFor(() => expect(asked()).toHaveLength(1));
        expect(screen.getByText(/elige el envío y paga en la tienda/)).toBeTruthy();
        expect(payment()).toBeNull();
        fireEvent.click(screen.getByRole('button', { name: 'Enviar carrito listo' }));
        expect(onSend).toHaveBeenCalledWith({ type: 'cart_link', items: [{ product_id: '88', qty: 1 }] });
    });

    it('con un servicio también se puede mandar el enlace de pago', async () => {
        const { onSend } = open(true);
        fireEvent.click(await screen.findByRole('button', { name: 'Agregar uno de Asesoría' }));
        fireEvent.click(await screen.findByRole('button', { name: 'Enviar enlace de pago' }));
        expect(onSend).toHaveBeenCalledWith({ type: 'payment_link', items: [{ product_id: '90', qty: 1 }] });
    });

    it('si la tienda no responde se trata como un producto que se envía', async () => {
        const { asked } = open(null);
        fireEvent.click(await screen.findByRole('button', { name: 'Agregar uno de Asesoría' }));
        await waitFor(() => expect(asked()).toHaveLength(1));
        expect(payment()).toBeNull();
    });
});
