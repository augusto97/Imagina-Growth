import { describe, expect, it } from 'vitest';
import { confirmBody, confirmState, confirmableOrders, initialOrder, messageToSend, resultToast, showReceiptConfirm, type PanelOrder } from './chatPayment';
import { eventLine } from './lib';
import type { ChatEvent } from './types';

const order = (over: Partial<PanelOrder> = {}): PanelOrder => ({
    id: 'ord_1',
    number: '1055',
    status: 'on-hold',
    total: '85000.00',
    currency: 'COP',
    created_at: null,
    can_confirm: true,
    confirm_blocked: null,
    ...over,
});

describe('confirmar pago en el chat (C4)', () => {
    it('dice si el pedido se puede confirmar o por qué el sitio no deja', () => {
        expect(confirmState(order())).toBe('ready');
        expect(confirmState(order({ confirm_blocked: 'plugin_old' }))).toBe('plugin_old');
        expect(confirmState(order({ confirm_blocked: 'site_off' }))).toBe('site_off');
        expect(confirmState(order({ can_confirm: false }))).toBe('hidden');
        expect(confirmState(order({ can_confirm: undefined }))).toBe('hidden');
    });

    it('lista los pedidos que esperan pago y abre el pedido pedido o el primero que se puede confirmar', () => {
        const orders = [order({ id: 'a', confirm_blocked: 'plugin_old' }), order({ id: 'b' }), order({ id: 'c', can_confirm: false })];
        expect(confirmableOrders({ orders }).map((o) => o.id)).toEqual(['a', 'b']);
        expect(confirmableOrders(undefined)).toEqual([]);
        const shown = confirmableOrders({ orders });
        expect(initialOrder(shown, 'a')).toBe('a');
        expect(initialOrder(shown, 'zzz')).toBe('b');
        expect(initialOrder(shown)).toBe('b');
        expect(initialOrder([])).toBeNull();
    });

    it('el botón junto al comprobante solo sale en lo que mandó el cliente y con un pedido esperando pago', () => {
        const panel = { orders: [order()] };
        expect(showReceiptConfirm('in', true, panel)).toBe(true);
        expect(showReceiptConfirm('out', true, panel)).toBe(false);
        expect(showReceiptConfirm('in', false, panel)).toBe(false);
        expect(showReceiptConfirm('in', true, { orders: [order({ can_confirm: false })] })).toBe(false);
        expect(showReceiptConfirm('in', true, undefined)).toBe(false);
    });

    it('solo manda el mensaje propio si se cambió, y nada si no se avisa', () => {
        const def = '¡Recibimos tu pago del pedido #1055!';
        expect(messageToSend(def, def)).toBeNull();
        expect(messageToSend(`  ${def} `, def)).toBeNull();
        expect(messageToSend('   ', def)).toBeNull();
        expect(messageToSend('Listo Ana, gracias', def)).toBe('Listo Ana, gracias');
        expect(confirmBody('ord_1', true, 'Listo', def, 'msg_1')).toEqual({ order_id: 'ord_1', notify: true, message: 'Listo', receipt_message_id: 'msg_1' });
        expect(confirmBody('ord_1', false, 'Listo', def)).toEqual({ order_id: 'ord_1', notify: false, message: null, receipt_message_id: null });
    });

    it('el aviso dice si el mensaje al cliente salió, sale después o no salió', () => {
        const base = { status: 'confirmed' as const, order: { id: 'ord_1', number: '1055', status: 'processing' } };
        expect(resultToast({ ...base, notice: null })).toEqual({ tone: 'success', key: 'inbox.payment.confirmed', detail: null });
        expect(resultToast({ ...base, notice: { status: 'queued', reason: null, until: null, message: null } }).key).toBe('inbox.payment.confirmedNotified');
        expect(resultToast({ ...base, notice: { status: 'deferred', reason: 'quiet_hours', until: 'x', message: 'Sale a las 8' } })).toEqual({
            tone: 'success',
            key: 'inbox.payment.confirmed',
            detail: 'Sale a las 8',
        });
        expect(resultToast({ ...base, notice: { status: 'denied', reason: 'window_closed', until: null, message: 'Ventana cerrada' } })).toEqual({
            tone: 'warning',
            key: 'inbox.payment.confirmedNotNotified',
            detail: 'Ventana cerrada',
        });
        expect(resultToast({ ...base, status: 'already', notice: null }).key).toBe('inbox.payment.already');
    });

    it('la historia del chat dice quién confirmó el pago de qué pedido', () => {
        const e: ChatEvent = { id: 1, kind: 'payment_confirmed', at: '2026-12-10T15:00:00Z', actor: { kind: 'user', name: 'Laura' }, data: { number: '1055' } };
        expect(eventLine(e)).toEqual({ key: 'inbox.timeline.paymentConfirmed', values: { name: 'Laura', number: '1055' } });
        expect(eventLine({ ...e, data: {} })).toBeNull();
    });
});
