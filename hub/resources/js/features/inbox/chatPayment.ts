import type { ContactPanelData } from './types';

/**
 * «Confirmar pago» en el chat (0.32.0, revisión de módulos C4): la lógica pura del botón y del diálogo. El hub decide
 * qué pedido se puede confirmar (`can_confirm`: sin pagar, en espera o pendiente y no de contraentrega) y si el sitio lo
 * deja (`confirm_blocked`: `plugin_old` con un plugin anterior a la 0.1.11, `site_off` sin conexión); aquí solo se
 * pinta. La IA nunca confirma un pago: lo hace una persona.
 */

export type PanelOrder = ContactPanelData['orders'][number];

export type ConfirmBlocked = 'plugin_old' | 'site_off';

/** `hidden`: el pedido no espera un pago; `ready`: se puede confirmar; si no, por qué el sitio no lo deja. */
export type ConfirmState = 'hidden' | 'ready' | ConfirmBlocked;

export function confirmState(order: Pick<PanelOrder, 'can_confirm' | 'confirm_blocked'>): ConfirmState {
    if (order.can_confirm !== true) return 'hidden';
    return order.confirm_blocked === 'plugin_old' || order.confirm_blocked === 'site_off' ? order.confirm_blocked : 'ready';
}

/** Los pedidos del panel que esperan un pago (listos o bloqueados por el sitio), el más nuevo primero, como llegan. */
export function confirmableOrders(panel: Pick<ContactPanelData, 'orders'> | undefined): PanelOrder[] {
    return (panel?.orders ?? []).filter((o) => confirmState(o) !== 'hidden');
}

/** El pedido que el diálogo abre elegido: el pedido pedido si está, si no el primero que se puede confirmar. */
export function initialOrder(orders: readonly PanelOrder[], wanted?: string | null): string | null {
    if (wanted && orders.some((o) => o.id === wanted)) return wanted;
    return orders.find((o) => confirmState(o) === 'ready')?.id ?? orders[0]?.id ?? null;
}

/** El botón «Confirmar pago» junto a un comprobante: solo en lo que mandó el cliente y si hay un pedido esperando pago. */
export function showReceiptConfirm(direction: 'in' | 'out', hasReceipt: boolean, panel: Pick<ContactPanelData, 'orders'> | undefined): boolean {
    return direction === 'in' && hasReceipt && confirmableOrders(panel).length > 0;
}

/** El texto propio solo viaja si se cambió (si no, el hub pone el de fábrica en el idioma del negocio). */
export function messageToSend(text: string, defaultText: string): string | null {
    const clean = text.trim();
    return clean === '' || clean === defaultText.trim() ? null : clean;
}

export const PAID_MESSAGE_MAX = 1000;

export interface ConfirmPaymentBody {
    order_id: string;
    notify: boolean;
    message: string | null;
    receipt_message_id: string | null;
}

export function confirmBody(orderId: string, notify: boolean, text: string, defaultText: string, receiptMessageId?: string | null): ConfirmPaymentBody {
    return {
        order_id: orderId,
        notify,
        message: notify ? messageToSend(text, defaultText) : null,
        receipt_message_id: receiptMessageId ?? null,
    };
}

export interface ConfirmPaymentNotice {
    /** `queued`, `deferred`, `denied` o `duplicate` (los de `DispatchResult`). */
    status: string;
    reason: string | null;
    until: string | null;
    message: string | null;
}

export interface ConfirmPaymentResult {
    status: 'confirmed' | 'already';
    order: { id: string; number: string; status: string };
    notice: ConfirmPaymentNotice | null;
}

/** Qué decirle a quien confirmó: el pago y, si se pidió, si el aviso al cliente salió, sale después o no salió. */
export function resultToast(r: ConfirmPaymentResult): { tone: 'success' | 'warning'; key: string; detail: string | null } {
    const base = r.status === 'already' ? 'inbox.payment.already' : 'inbox.payment.confirmed';
    if (r.notice === null) return { tone: 'success', key: base, detail: null };
    if (r.notice.status === 'queued' || r.notice.status === 'duplicate') return { tone: 'success', key: `${base}Notified`, detail: null };
    if (r.notice.status === 'deferred') return { tone: 'success', key: base, detail: r.notice.message };
    return { tone: 'warning', key: `${base}NotNotified`, detail: r.notice.message };
}
