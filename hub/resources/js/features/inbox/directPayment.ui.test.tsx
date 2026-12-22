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
    const open = (direct: boolean | null, shipping = false) => {
        const get = vi.spyOn(api, 'get').mockImplementation((path: string) => {
            if (path.includes('/direct-payment')) return direct === null ? Promise.reject(new Error('sin tienda')) : Promise.resolve({ direct, shipping });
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

    it('si la tienda calcula el envío, el enlace de pago sale con la dirección, la tarifa y el total de la tienda (0.80.0)', async () => {
        const quote = (address: Record<string, string>) => ({
            needs_shipping: true,
            currency: 'COP',
            country: 'CO',
            state: address.state ?? '',
            states: [{ code: 'CO-CAL', name: 'Caldas' }],
            fields: { state: { label: 'Departamento', required: true }, city: { label: 'Ciudad', required: true } },
            missing: address.state ? [] : ['state'],
            rates: address.state ? [{ id: 'flat_rate:3', label: 'Transportadora', cost: '12000.00', total: '92000.00' }, { id: 'local_pickup:4', label: 'Recoger en tienda', cost: '0.00', total: '80000.00' }] : [],
            address: { country: 'CO', state: '', ...address },
        });
        const post = vi.spyOn(api, 'post').mockImplementation((_path: string, body: unknown) => Promise.resolve(quote((body as { address?: Record<string, string> }).address ?? { city: 'Manizales' })));
        const { onSend } = open(false, true);
        fireEvent.click(await screen.findByRole('button', { name: 'Agregar uno de Pintura' }));
        fireEvent.click(await screen.findByRole('button', { name: 'Enlace de pago con envío' }));
        // La primera consulta trae la ciudad que ya se sabe y los departamentos de la tienda.
        await waitFor(() => expect(screen.getByLabelText<HTMLInputElement>('Ciudad').value).toBe('Manizales'));
        expect(screen.getByText('Completa para ver los envíos: departamento.')).toBeTruthy();
        fireEvent.change(screen.getByLabelText('Departamento'), { target: { value: 'CO-CAL' } });
        fireEvent.click(screen.getByRole('button', { name: 'Volver a calcular' }));
        fireEvent.click(await screen.findByLabelText(/Transportadora/));
        expect(screen.getByText(/Total: \$\s?92\.000/)).toBeTruthy();
        const send = () => screen.getByRole<HTMLButtonElement>('button', { name: 'Enviar enlace de pago' });
        expect(send().disabled).toBe(true);
        fireEvent.change(screen.getByLabelText('Dirección'), { target: { value: 'Carrera 23 # 65-10' } });
        fireEvent.click(send());
        expect(onSend).toHaveBeenCalledWith({
            type: 'payment_link',
            items: [{ product_id: '88', qty: 1 }],
            shipping: { address: { country: 'CO', state: 'CO-CAL', city: 'Manizales', address_1: 'Carrera 23 # 65-10' }, rate_id: 'flat_rate:3', total: '92000.00' },
        });
        // Otra ciudad: la tarifa vieja ya no sirve.
        fireEvent.change(screen.getByLabelText('Ciudad'), { target: { value: 'Pereira' } });
        expect(screen.queryByRole('button', { name: 'Enviar enlace de pago' })).toBeNull();
        expect(post).toHaveBeenCalledTimes(2);
    });
});
