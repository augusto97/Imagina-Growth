import '@/lib/i18n';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { BubbleCards } from './Bubble';
import { ProductDialog } from './SellDialogs';
import type { InboxProducts } from './types';

/* Los productos que salen del archivo de la tienda (0.95.0): se mandan con su enlace. No hay carrito ni enlace de pago que ofrecer. */

const workspace = { id: 'ws_1', currency: 'COP', locale: 'es-CO', timezone: 'America/Bogota' } as unknown as Workspace;
const tenis = { id: 'g:TENIS', name: 'Tenis urbanos', sku: null, price: '189900.00', currency: 'COP', in_stock: true, image: null, url: 'https://mitienda.com/tenis', variable: true, cart: false };
const at = new Date(Date.now() - 2 * 3_600_000).toISOString();

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

const open = (answer: InboxProducts) => {
    vi.spyOn(api, 'get').mockResolvedValue(answer);
    const onSend = vi.fn();
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me: {} as Me }}>
                <ProductDialog open onOpenChange={() => {}} onSend={onSend} busy={false} conversationId="cnv_1" />
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return onSend;
};

describe('vender desde el chat con productos de un archivo', () => {
    it('manda la ficha y dice de cuándo son los precios, sin carrito', async () => {
        const onSend = open({ data: [tenis], cart: false, catalog: { at, stale: false } });
        expect(await screen.findByText('Precios de tu catálogo, actualizados hace 2 horas.')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /Elegir opción|Agregar uno/ })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Enviar carrito listo' })).not.toBeInTheDocument();
        expect(screen.queryByText(/carrito/)).not.toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Enviar ficha' }));
        expect(onSend).toHaveBeenCalledWith({ type: 'product', product_id: 'g:TENIS' });
    });

    it('con el catálogo viejo avisa que el mensaje va sin precio', async () => {
        open({ data: [{ ...tenis, price: null }], cart: false, catalog: { at, stale: true } });
        expect(await screen.findByText(/el mensaje lleva el enlace, sin el precio/)).toBeInTheDocument();
        expect(screen.getByText('Envía la ficha con el enlace para comprar.')).toBeInTheDocument();
        // Ya lo dice el aviso: no se repite en cada uno, como si a todos les faltara.
        expect(screen.queryByText('Sin precio')).not.toBeInTheDocument();
    });

    it('si además hay una tienda con carrito, cada producto muestra lo suyo', async () => {
        open({ data: [tenis, { ...tenis, id: '88', name: 'Brocha', variable: false, cart: true }], cart: true, catalog: { at, stale: false } });
        expect(await screen.findByRole('button', { name: 'Agregar uno de Brocha' })).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Elegir opción' })).not.toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Enviar carrito listo' })).toBeInTheDocument();
    });
});

it('la tarjeta de un producto sin precio no dice que vale cero', () => {
    render(
        <WorkspaceContext.Provider value={{ workspace, me: {} as Me }}>
            <BubbleCards cards={[{ kind: 'product', title: 'Tenis urbanos', url: 'https://mitienda.com/tenis' }]} />
        </WorkspaceContext.Provider>,
    );
    expect(screen.getByText('Tenis urbanos')).toBeInTheDocument();
    expect(screen.queryByText(/\$/)).not.toBeInTheDocument();
});
