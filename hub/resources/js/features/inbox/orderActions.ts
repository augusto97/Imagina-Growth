import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { inboxKeys } from './api';

/*
 * Pedidos desde el chat (0.48.0, `Commerce\Support\OrderActions` en el hub): cancelar, cambiar la dirección o pasar una
 * contraentrega a pago anticipado. Quien atiende pide, el cliente confirma con un botón en el chat y solo entonces la
 * tienda lo hace. Aquí van los tipos, la lógica pura de los botones, del diálogo de dirección y del recuadro de ajustes,
 * y los hooks de la API.
 */

export type OrderActionKind = 'cancel' | 'address' | 'prepay';

/** Por qué no se puede: sitio sin conexión, plugin anterior a la 0.1.16, ya no se puede cambiar, ya pagado o no es contraentrega. */
export type OrderActionBlocked = 'site_off' | 'plugin_old' | 'status' | 'paid' | 'not_cod';

export type OrderActionStatus = 'asked' | 'link_sent' | 'declined' | 'expired' | 'withdrawn' | 'done' | 'paid' | 'reverted' | 'failed';

export interface OrderActionView {
    id: string;
    kind: OrderActionKind;
    status: OrderActionStatus;
    requested_by: 'ai' | 'auto' | 'team';
    discount: string | null;
    currency: string | null;
    expires_at: string | null;
    created_at: string | null;
}

/** Lo que el panel trae de cada pedido: el motivo por acción (null = se puede) y la pregunta abierta. */
export interface OrderActionsOfOrder {
    actions?: Partial<Record<OrderActionKind, OrderActionBlocked | null>>;
    open_action?: OrderActionView | null;
}

export const ORDER_ACTION_KINDS: readonly OrderActionKind[] = ['cancel', 'address', 'prepay'];

/**
 * Los botones de un pedido en «Últimos pedidos»: solo lo que se puede pedir ahora. Ninguno si ya hay una pregunta abierta
 * (se ve la pregunta). Por qué no se puede lo demás va en palabras, no en botones apagados (v5): `paidNote` y `siteBlock`.
 */
export function orderActionButtons(order: OrderActionsOfOrder): OrderActionKind[] {
    if (order.open_action) return [];
    const actions = order.actions ?? {};
    return ORDER_ACTION_KINDS.filter((kind) => kind in actions && (actions[kind] ?? null) === null);
}

/** ¿Hay que decir que ese pedido no se cancela desde aquí porque ya está pagado? */
export function paidNote(order: OrderActionsOfOrder): boolean {
    return !order.open_action && order.actions?.cancel === 'paid';
}

/** Lo que falta en el sitio para cambiar pedidos desde el chat: se dice una vez, no en cada pedido. */
export function siteBlock(orders: readonly OrderActionsOfOrder[]): 'site_off' | 'plugin_old' | null {
    for (const order of orders) {
        for (const reason of Object.values(order.actions ?? {})) {
            if (reason === 'site_off' || reason === 'plugin_old') return reason;
        }
    }
    return null;
}

/** La clave del texto de la pregunta abierta: `inbox.orderActions.open.cancel_asked`, `…prepay_link_sent`. */
export function openActionKey(action: Pick<OrderActionView, 'kind' | 'status'>): string {
    return `inbox.orderActions.open.${action.kind}_${action.status === 'link_sent' ? 'link_sent' : 'asked'}`;
}

/** Solo se retira una pregunta que el cliente no ha respondido (el enlace de pago ya salió). */
export function canWithdraw(action: Pick<OrderActionView, 'status'>): boolean {
    return action.status === 'asked';
}

export interface AddressDraft {
    address_1: string;
    address_2: string;
    city: string;
    state: string;
    postcode: string;
}

export const EMPTY_ADDRESS: AddressDraft = { address_1: '', address_2: '', city: '', state: '', postcode: '' };

/** Como el hub: la dirección de al menos 4 letras y la ciudad. */
export function addressValid(draft: AddressDraft): boolean {
    return draft.address_1.trim().length >= 4 && draft.city.trim() !== '';
}

export interface AddressBody {
    address_1: string;
    address_2: string | null;
    city: string;
    state: string | null;
    postcode: string | null;
}

export function addressBody(draft: AddressDraft): AddressBody {
    const clean = (v: string) => v.trim().replace(/\s+/g, ' ');
    const optional = (v: string) => (clean(v) === '' ? null : clean(v));
    return {
        address_1: clean(draft.address_1),
        address_2: optional(draft.address_2),
        city: clean(draft.city),
        state: optional(draft.state),
        postcode: optional(draft.postcode),
    };
}

export interface RequestOrderActionBody {
    order_id: string;
    kind: OrderActionKind;
    address?: AddressBody;
}

/* ---------- Ajustes (`settings.orders`) ---------- */

export type DiscountType = 'percent' | 'fixed' | 'none';

export interface OrdersSettings {
    prepay: { enabled: boolean; discount_type: DiscountType; discount_value: string; hours: number };
    cod_cancel: boolean;
}

export interface OrdersData {
    settings: OrdersSettings;
    limits: { percent_max: number; hours_min: number; hours_max: number };
    stats: {
        days: number;
        cancel: { asked: number; done: number };
        address: { asked: number; done: number };
        prepay: { offered: number; accepted: number; paid: number; reverted: number; paid_total: string; discount_total: string; currency: string | null };
    };
    plugin: { version: string; old_sites: { id: string; name: string; plugin_version: string | null }[] };
}

/** Cuánto espera el pago anticipado antes de volver el pedido a contraentrega. */
export const PREPAY_HOURS = [2, 6, 12, 24, 48, 72] as const;

/** Las opciones del select, con la guardada si no es una de las de siempre. */
export function hoursOptions(current: number): number[] {
    const list: number[] = [...PREPAY_HOURS];
    if (!list.includes(current)) list.push(current);
    return list.sort((a, b) => a - b);
}

/** El error del descuento, o null si está bien: un valor mayor que cero y, en porcentaje, hasta el tope. */
export function discountError(settings: OrdersSettings, percentMax: number): 'required' | 'max' | null {
    const { discount_type: type, discount_value: raw } = settings.prepay;
    if (type === 'none') return null;
    const value = Number(raw.replace(',', '.'));
    if (!Number.isFinite(value) || value <= 0) return 'required';
    if (type === 'percent' && value > percentMax) return 'max';
    return null;
}

export function ordersBody(draft: OrdersSettings): OrdersSettings {
    const type = draft.prepay.discount_type;
    return {
        prepay: {
            enabled: draft.prepay.enabled,
            discount_type: type,
            discount_value: type === 'none' ? '0' : draft.prepay.discount_value.trim().replace(',', '.'),
            hours: draft.prepay.hours,
        },
        cod_cancel: draft.cod_cancel,
    };
}

export function ordersChanged(draft: OrdersSettings, saved: OrdersSettings): boolean {
    const a = ordersBody(draft);
    const b = ordersBody(saved);
    const sameValue = a.prepay.discount_type === 'none' || Number(a.prepay.discount_value) === Number(b.prepay.discount_value);
    return (
        a.cod_cancel !== b.cod_cancel ||
        a.prepay.enabled !== b.prepay.enabled ||
        a.prepay.discount_type !== b.prepay.discount_type ||
        a.prepay.hours !== b.prepay.hours ||
        !sameValue
    );
}

/** Tasa de aceptación del pago anticipado (pagaron de los que se les ofreció), o null sin ofertas. */
export function prepayRate(stats: OrdersData['stats']['prepay']): number | null {
    return stats.offered > 0 ? Math.round((stats.paid / stats.offered) * 100) : null;
}

/* ---------- API ---------- */

export const ordersKey = (ws: string) => ['ws', ws, 'inbox', 'orders'] as const;

function invalidateChat(qc: ReturnType<typeof useQueryClient>, ws: string, conversationId: string) {
    void qc.invalidateQueries({ queryKey: inboxKeys.panel(ws, conversationId) });
    void qc.invalidateQueries({ queryKey: inboxKeys.detail(ws, conversationId) });
}

/** POST inbox/conversations/{id}/order-actions: le pregunta al cliente (sale un mensaje con «Sí» y «No»). */
export function useRequestOrderAction(ws: string, conversationId: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (body: RequestOrderActionBody) => api.post<{ data: OrderActionView }>(`${wsPath(ws)}/inbox/conversations/${conversationId}/order-actions`, body).then((r) => r.data),
        onSettled: () => invalidateChat(qc, ws, conversationId),
    });
}

/** DELETE …/order-actions/{oac}: retira la pregunta que el cliente no ha respondido. */
export function useWithdrawOrderAction(ws: string, conversationId: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (actionId: string) => api.delete<{ data: OrderActionView }>(`${wsPath(ws)}/inbox/conversations/${conversationId}/order-actions/${actionId}`).then((r) => r.data),
        onSettled: () => invalidateChat(qc, ws, conversationId),
    });
}

export function useOrdersSettings(ws: string, enabled = true) {
    return useQuery({
        queryKey: ordersKey(ws),
        queryFn: ({ signal }) => api.get<{ data: OrdersData }>(`${wsPath(ws)}/inbox/orders`, signal).then((r) => r.data),
        enabled,
    });
}

export function useSaveOrdersSettings(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (body: OrdersSettings) => api.put<{ data: OrdersData }>(`${wsPath(ws)}/inbox/orders`, body).then((r) => r.data),
        onSuccess: (data) => qc.setQueryData(ordersKey(ws), data),
    });
}
