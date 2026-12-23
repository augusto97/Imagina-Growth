import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { eventLine } from './lib';
import { OrderActionsNote, OrderActionsRow, OrdersCard } from './OrderActions';
import {
    type OrdersData,
    type OrdersSettings,
    addressBody,
    addressValid,
    canWithdraw,
    discountError,
    hoursOptions,
    openActionKey,
    orderActionButtons,
    paidNote,
    siteBlock,
    ordersBody,
    ordersChanged,
    prepayRate,
} from './orderActions';
import type { ChatEvent } from './types';

/* Pedidos desde el chat (0.48.0): la lógica de los botones y del formulario, las líneas del chat, el perfil y Ajustes. */

const workspace = {
    id: 'ws_1',
    name: 'Tienda Andina',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    role: 'owner',
    abilities: ['useInbox', 'manageInbox'],
    modules: [],
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

const settings: OrdersSettings = { prepay: { enabled: false, discount_type: 'percent', discount_value: '5', hours: 24 }, cod_cancel: true };

const data: OrdersData = {
    settings,
    limits: { percent_max: 30, hours_min: 2, hours_max: 72 },
    stats: {
        days: 30,
        cancel: { asked: 4, done: 3 },
        address: { asked: 2, done: 2 },
        prepay: { offered: 10, accepted: 6, paid: 5, reverted: 1, paid_total: '450000', discount_total: '22500', currency: 'COP' },
    },
    plugin: { version: '0.1.16', old_sites: [] },
};

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

function wrap(node: React.ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

describe('la lógica de los pedidos desde el chat', () => {
    it('los botones: solo lo que se puede pedir ahora, y ninguno con una pregunta abierta', () => {
        expect(orderActionButtons({ actions: { cancel: null, address: null, prepay: null } })).toEqual(['cancel', 'address', 'prepay']);
        expect(orderActionButtons({ actions: { cancel: null, address: null } })).toEqual(['cancel', 'address']);
        expect(orderActionButtons({ actions: { cancel: 'status', address: 'status', prepay: 'status' } })).toEqual([]);
        expect(orderActionButtons({ actions: { cancel: 'paid', address: null, prepay: 'paid' } })).toEqual(['address']);
        expect(orderActionButtons({ actions: { cancel: 'plugin_old', address: 'plugin_old' } })).toEqual([]);
        const open = { id: 'oac_1', kind: 'cancel', status: 'asked', requested_by: 'team', discount: null, currency: null, expires_at: null, created_at: null } as const;
        expect(orderActionButtons({ actions: { cancel: null }, open_action: open })).toEqual([]);
        expect(orderActionButtons({})).toEqual([]);
    });

    it('por qué no se puede: lo del pedido en el pedido, lo del sitio una sola vez (0.84.0)', () => {
        expect(paidNote({ actions: { cancel: 'paid', address: null } })).toBe(true);
        expect(paidNote({ actions: { cancel: null, prepay: 'paid' } })).toBe(false);
        expect(siteBlock([{ actions: { cancel: 'status' } }, { actions: { cancel: 'plugin_old', address: 'plugin_old' } }])).toBe('plugin_old');
        expect(siteBlock([{ actions: { cancel: 'site_off' } }])).toBe('site_off');
        expect(siteBlock([{ actions: { cancel: 'status', address: 'status' } }, {}])).toBeNull();
    });

    it('la pregunta abierta: su texto y si se puede retirar', () => {
        expect(openActionKey({ kind: 'cancel', status: 'asked' })).toBe('inbox.orderActions.open.cancel_asked');
        expect(openActionKey({ kind: 'prepay', status: 'link_sent' })).toBe('inbox.orderActions.open.prepay_link_sent');
        expect(canWithdraw({ status: 'asked' })).toBe(true);
        expect(canWithdraw({ status: 'link_sent' })).toBe(false);
    });

    it('la dirección: como el hub, al menos 4 letras y la ciudad; lo opcional vacío viaja como null', () => {
        expect(addressValid({ address_1: 'Cra', address_2: '', city: 'Cali', state: '', postcode: '' })).toBe(false);
        expect(addressValid({ address_1: 'Cra 23 #65-10', address_2: '', city: ' ', state: '', postcode: '' })).toBe(false);
        expect(addressValid({ address_1: 'Cra 23 #65-10', address_2: '', city: 'Manizales', state: '', postcode: '' })).toBe(true);
        expect(addressBody({ address_1: '  Cra 23   #65-10 ', address_2: ' ', city: 'Manizales ', state: 'Caldas', postcode: '' })).toEqual({
            address_1: 'Cra 23 #65-10',
            address_2: null,
            city: 'Manizales',
            state: 'Caldas',
            postcode: null,
        });
    });

    it('el descuento: mayor que cero y hasta el tope en porcentaje; sin descuento no se valida', () => {
        const with_ = (discount_type: OrdersSettings['prepay']['discount_type'], discount_value: string): OrdersSettings => ({ ...settings, prepay: { ...settings.prepay, discount_type, discount_value } });
        expect(discountError(with_('percent', '5'), 30)).toBeNull();
        expect(discountError(with_('percent', '31'), 30)).toBe('max');
        expect(discountError(with_('percent', ''), 30)).toBe('required');
        expect(discountError(with_('fixed', '5000'), 30)).toBeNull();
        expect(discountError(with_('fixed', '0'), 30)).toBe('required');
        expect(discountError(with_('none', ''), 30)).toBeNull();
        expect(ordersBody(with_('none', '7')).prepay.discount_value).toBe('0');
        expect(ordersBody(with_('percent', ' 7,5 ')).prepay.discount_value).toBe('7.5');
        expect(ordersChanged(with_('percent', '5.0'), settings)).toBe(false);
        expect(ordersChanged(with_('percent', '6'), settings)).toBe(true);
        expect(ordersChanged({ ...settings, cod_cancel: false }, settings)).toBe(true);
    });

    it('las horas conservan un valor guardado que no está en la lista y la tasa del pago anticipado', () => {
        expect(hoursOptions(24)).toEqual([2, 6, 12, 24, 48, 72]);
        expect(hoursOptions(36)).toEqual([2, 6, 12, 24, 36, 48, 72]);
        expect(prepayRate(data.stats.prepay)).toBe(50);
        expect(prepayRate({ ...data.stats.prepay, offered: 0 })).toBeNull();
    });
});

describe('las líneas del chat', () => {
    const event = (over: Partial<ChatEvent>): ChatEvent => ({ id: 1, kind: 'order_action', at: '2026-12-14T15:00:00Z', actor: { kind: 'system', name: null }, data: {}, ...over });

    it('quién preguntó y cómo terminó', () => {
        expect(eventLine(event({ actor: { kind: 'user', name: 'Laura' }, data: { kind: 'cancel', status: 'asked', number: '1234' } }))).toEqual({
            key: 'inbox.timeline.order.cancel.askedBy',
            values: { number: '1234', name: 'Laura' },
        });
        expect(eventLine(event({ actor: { kind: 'ai', name: null }, data: { kind: 'address', status: 'asked', number: '77' } }))?.key).toBe('inbox.timeline.order.address.askedAi');
        expect(eventLine(event({ data: { kind: 'prepay', status: 'asked', number: '9' } }))?.key).toBe('inbox.timeline.order.prepay.asked');
        expect(eventLine(event({ actor: { kind: 'contact', name: null }, data: { kind: 'prepay', status: 'link_sent', number: '9' } }))?.key).toBe('inbox.timeline.order.prepay.link_sent');
        expect(eventLine(event({ data: { kind: 'prepay', status: 'reverted', number: '9' } }))?.key).toBe('inbox.timeline.order.prepay.reverted');
        expect(eventLine(event({ actor: { kind: 'user', name: 'Laura' }, data: { kind: 'cancel', status: 'withdrawn', number: '1' } }))?.key).toBe('inbox.timeline.order.cancel.withdrawnBy');
        // Un estado que no es de esa acción (la cancelación no tiene enlace de pago) no pinta nada.
        expect(eventLine(event({ data: { kind: 'cancel', status: 'link_sent', number: '1' } }))).toBeNull();
        expect(eventLine(event({ data: {} }))).toBeNull();
        expect(i18n.t('inbox.timeline.order.cancel.done', { number: '1234' })).toBe('El cliente canceló el pedido #1234');
    });
});

describe('«Últimos pedidos» en el perfil', () => {
    const order = { id: 'ord_1', number: '1234', actions: { cancel: null, address: null, prepay: null } };

    it('«Cancelar» le pregunta al cliente después de confirmar', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: { id: 'oac_1', kind: 'cancel', status: 'asked' } });
        wrap(<OrderActionsRow conversationId="cnv_1" order={order} />);
        fireEvent.click(screen.getByRole('button', { name: 'Cancelar' }));
        expect(await screen.findByText('¿Preguntarle al cliente si cancela el pedido #1234?')).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Preguntarle' }));
        await waitFor(() => expect(post).toHaveBeenCalledTimes(1));
        expect(post.mock.calls[0]).toEqual(['/api/w/ws_1/inbox/conversations/cnv_1/order-actions', { order_id: 'ord_1', kind: 'cancel' }]);
    });

    it('«Pagar ya» muestra el descuento configurado', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ data: { ...data, settings: { ...settings, prepay: { ...settings.prepay, discount_value: '10', hours: 12 } } } });
        wrap(<OrderActionsRow conversationId="cnv_1" order={order} />);
        fireEvent.click(screen.getByRole('button', { name: 'Pagar ya' }));
        expect(await screen.findByText(/Con 10 % de descuento si paga ya/)).toBeTruthy();
        expect(screen.getByText(/Si no paga en 12 horas, vuelve a contraentrega/)).toBeTruthy();
    });

    it('«Cambiar dirección» pide la dirección y la ciudad antes de preguntar', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: { id: 'oac_2', kind: 'address', status: 'asked' } });
        wrap(<OrderActionsRow conversationId="cnv_1" order={order} />);
        fireEvent.click(screen.getByRole('button', { name: 'Cambiar dirección' }));
        fireEvent.change(await screen.findByLabelText('Dirección'), { target: { value: 'Cra 23 #65-10' } });
        fireEvent.click(screen.getByRole('button', { name: 'Preguntarle' }));
        expect(await screen.findByText('Escribe la dirección y la ciudad.')).toBeTruthy();
        expect(post).not.toHaveBeenCalled();
        fireEvent.change(screen.getByLabelText('Ciudad'), { target: { value: 'Manizales' } });
        fireEvent.click(screen.getByRole('button', { name: 'Preguntarle' }));
        await waitFor(() => expect(post).toHaveBeenCalledTimes(1));
        expect(post.mock.calls[0]?.[1]).toEqual({
            order_id: 'ord_1',
            kind: 'address',
            address: { address_1: 'Cra 23 #65-10', address_2: null, city: 'Manizales', state: null, postcode: null },
        });
    });

    it('una pregunta abierta se ve con quién la pidió y se puede retirar', async () => {
        const del = vi.spyOn(api, 'delete').mockResolvedValue({ data: { id: 'oac_1', kind: 'cancel', status: 'withdrawn' } });
        wrap(
            <OrderActionsRow
                conversationId="cnv_1"
                order={{ ...order, open_action: { id: 'oac_1', kind: 'cancel', status: 'asked', requested_by: 'ai', discount: null, currency: null, expires_at: '2026-12-15T15:00:00Z', created_at: null } }}
            />,
        );
        expect(screen.getByText('Esperando que el cliente confirme la cancelación')).toBeTruthy();
        expect(screen.getByText(/Lo pidió la IA/)).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Cancelar' })).toBeNull();
        fireEvent.click(screen.getByRole('button', { name: 'Retirar' }));
        await waitFor(() => expect(del).toHaveBeenCalledWith('/api/w/ws_1/inbox/conversations/cnv_1/order-actions/oac_1'));
    });

    it('un plugin viejo no llena cada pedido de botones apagados: lo dice una vez al final (0.84.0)', () => {
        const old = { ...order, actions: { cancel: 'plugin_old', address: 'plugin_old' } } as const;
        wrap(
            <>
                <OrderActionsRow conversationId="cnv_1" order={old} />
                <OrderActionsRow conversationId="cnv_1" order={{ ...old, id: 'ord_2' }} />
                <OrderActionsNote orders={[old, { ...old }]} />
            </>,
        );
        expect(screen.queryAllByRole('button')).toHaveLength(0);
        expect(screen.getAllByText(/actualiza el plugin de tu sitio a la 0\.1\.16/)).toHaveLength(1);
    });

    it('un pedido pagado dice por qué no se cancela desde aquí, y deja cambiar la dirección', () => {
        wrap(<OrderActionsRow conversationId="cnv_1" order={{ ...order, actions: { cancel: 'paid', address: null, prepay: 'not_cod' } }} />);
        expect(screen.getAllByRole('button').map((b) => b.textContent)).toEqual(['Cambiar dirección']);
        expect(screen.getByText(/para cancelarlo, devuelve el dinero desde WooCommerce/)).toBeTruthy();
    });
});

describe('Ajustes → «Pedidos desde el chat»', () => {
    it('prende el pago anticipado, no deja pasar del tope y guarda', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ data });
        const put = vi.spyOn(api, 'put').mockResolvedValue({ data });
        wrap(<OrdersCard />);
        expect(await screen.findByText('3 de 4')).toBeTruthy();
        expect(screen.getByText('5 de 10')).toBeTruthy();
        // El descuento y el plazo salen al prenderlo, y «Guardar» con el primer cambio (0.84.0).
        expect(screen.queryByLabelText('Valor del descuento')).toBeNull();
        expect(screen.queryByRole('button', { name: 'Guardar' })).toBeNull();

        fireEvent.click(screen.getByRole('switch', { name: /Ofrecer pagar ya al confirmar la contraentrega/ }));
        const save = screen.getByRole('button', { name: 'Guardar' });
        fireEvent.change(screen.getByLabelText('Valor del descuento'), { target: { value: '40' } });
        expect(screen.getByText('El descuento puede ser hasta del 30 %.')).toBeTruthy();
        expect(save.hasAttribute('disabled')).toBe(true);
        fireEvent.change(screen.getByLabelText('Valor del descuento'), { target: { value: '10' } });
        fireEvent.change(screen.getByLabelText('Si no paga, vuelve a contraentrega en'), { target: { value: '48' } });
        fireEvent.click(save);
        await waitFor(() => expect(put).toHaveBeenCalledTimes(1));
        expect(put.mock.calls[0]).toEqual(['/api/w/ws_1/inbox/orders', { prepay: { enabled: true, discount_type: 'percent', discount_value: '10', hours: 48 }, cod_cancel: true }]);
    });

    it('avisa de los sitios con un plugin anterior a la 0.1.16', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ data: { ...data, plugin: { version: '0.1.16', old_sites: [{ id: 'st_1', name: 'tienda.co', plugin_version: '0.1.15' }] } } });
        wrap(<OrdersCard />);
        expect(await screen.findByText('Para hacerlo desde el chat, actualiza el plugin a la 0.1.16 en: tienda.co.')).toBeTruthy();
    });
});
