import { queryOptions, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { once } from '@/lib/attempts';

/*
 * Cobros (0.51.0): Mercado Pago o Wompi conectados con las llaves del negocio (Conexiones → Cobros) y los enlaces de pago o
 * anticipo que salen del chat o del lead. La lógica pura está en `payments.ts`.
 */

export type PaymentProvider = 'mercadopago' | 'wompi';
export type PaymentLinkKind = 'payment' | 'deposit';
/** Lo que falta de una cita que se reservó con un anticipo (0.82.0): lo crea la agenda, no «Cobrar». */
export type AnyPaymentKind = PaymentLinkKind | 'balance';
/** `manual` (0.82.0): se pagó en el negocio; no hay pasarela ni enlace. `bank` (0.96.0): lo pagó con una transferencia que avisó el banco. */
export type AnyPaymentProvider = PaymentProvider | 'manual' | 'bank';
/** `refunded` (0.69.9): se pagó y después la pasarela lo devolvió, lo anuló o hubo contracargo; ya no cuenta como venta. */
export type PaymentLinkStatus = 'pending' | 'paid' | 'expired' | 'cancelled' | 'refunded';

export interface PaymentLink {
    id: string;
    kind: AnyPaymentKind;
    concept: string;
    amount: string;
    currency: string;
    provider: AnyPaymentProvider;
    provider_label: string;
    status: PaymentLinkStatus;
    /** Solo mientras está pendiente. */
    url: string | null;
    expires_at: string | null;
    paid_at: string | null;
    /** Lo que queda cobrado: si devolvieron una parte (`refunded_amount`, 0.84.0), sin ella. */
    paid_amount: string | null;
    refunded_amount?: string | null;
    /** El medio en palabras (PSE, Nequi, tarjeta…). */
    payment_method: string | null;
    created_at: string | null;
    /** Guarda la hora de una cita mientras se paga (0.84.0): al anularlo, esa hora queda libre. */
    holds_slot?: boolean;
    /** Lo que escribió quien anotó un pago a mano (0.85.0). */
    note?: string | null;
    /** Es un pago que se anotó en un lead y se puede deshacer (0.85.0): corrige la anotación, no devuelve dinero. */
    can_undo?: boolean;
}

/** Con qué se paga por fuera de la plataforma. */
export const PAID_METHODS = ['cash', 'transfer', 'card_reader', 'other'] as const;
export type PaidMethod = (typeof PAID_METHODS)[number];
/** Un pago que anota una persona (0.85.0). */
export interface RecordedPayment {
    amount: string;
    method: PaidMethod;
    note: string | null;
}

/** Lo que va en el perfil del chat y en el lead: si hay una pasarela lista y los últimos enlaces de la persona. */
export interface Charges {
    ready: boolean;
    provider: string | null;
    currency: string | null;
    links: PaymentLink[];
}

export interface PaymentAccount {
    id: string;
    provider: PaymentProvider;
    provider_label: string;
    name: string | null;
    mode: 'production' | 'test';
    currency: string;
    is_default: boolean;
    status: 'active' | 'error';
    last_error: string | null;
    last_event_at: string | null;
    /** Wompi: la URL de eventos que el negocio pega en su panel. Mercado Pago no la necesita. */
    webhook_url: string | null;
    /** 0.67.0: si los avisos se revisan con una firma (Wompi siempre; Mercado Pago con la clave secreta de webhooks). */
    signed_notices?: boolean;
}

export interface PaymentsData {
    accounts: PaymentAccount[];
    currency: string;
    /** Las pasarelas que cobran en la moneda del negocio (0.81.0); vacía si no hay ninguna. */
    providers: PaymentProvider[];
    /** null sin `viewDashboards` (0.67.0). */
    stats: { days: number; paid: number; paid_total: string; pending: number } | null;
}

export type ConnectInput = { provider: 'mercadopago'; access_token: string; webhook_secret?: string } | { provider: 'wompi'; public_key: string; private_key: string; events_secret: string };

export interface ChargeInput {
    kind: PaymentLinkKind;
    concept: string;
    amount: number;
    hours: number;
}

/** La respuesta al crear: el enlace, la lista de la persona y, si salió por el chat, el resultado del envío. */
export interface ChargeResult {
    link: PaymentLink;
    links: PaymentLink[];
    status?: string;
    message_id?: string | null;
}

export const paymentsKey = (ws: string) => ['ws', ws, 'payments'] as const;

export function usePayments(ws: string, enabled = true) {
    return useQuery({
        queryKey: paymentsKey(ws),
        queryFn: ({ signal }) => api.get<{ data: PaymentsData }>(`${wsPath(ws)}/payments/accounts`, signal).then((r) => r.data),
        enabled,
    });
}

function useSetPayments(ws: string) {
    const qc = useQueryClient();
    return (data: PaymentsData) => {
        qc.setQueryData(paymentsKey(ws), data);
        // «Cobrar» aparece en el chat según `connections.payments` del negocio, y «Cobros» en el menú según `connections.charges`.
        void qc.invalidateQueries({ queryKey: ['me'] });
    };
}

/** POST payments/accounts: las llaves se revisan con la pasarela antes de guardarlas. */
export function useConnectPayments(ws: string) {
    const set = useSetPayments(ws);
    return useMutation({
        mutationFn: (body: ConnectInput) => api.post<{ data: PaymentsData }>(`${wsPath(ws)}/payments/accounts`, body).then((r) => r.data),
        onSuccess: set,
    });
}

/** PATCH payments/accounts/{id} {is_default: true}: con qué pasarela salen los cobros. */
export function useDefaultPayments(ws: string) {
    const set = useSetPayments(ws);
    return useMutation({
        mutationFn: (id: string) => api.patch<{ data: PaymentsData }>(`${wsPath(ws)}/payments/accounts/${id}`, { is_default: true }).then((r) => r.data),
        onSuccess: set,
    });
}

/** DELETE payments/accounts/{id}: los enlaces pendientes quedan anulados. */
export function useDisconnectPayments(ws: string) {
    const set = useSetPayments(ws);
    return useMutation({
        mutationFn: (id: string) => api.delete<{ data: PaymentsData }>(`${wsPath(ws)}/payments/accounts/${id}`).then((r) => r.data),
        onSuccess: set,
    });
}

/** De dónde sale el cobro: el chat (se manda enseguida), o el lead o la persona (0.84.0), que lo mandan si hay un chat y se pidió. */
export type ChargeSource = { kind: 'chat' | 'lead' | 'contact'; id: string };

const CHARGE_PATHS = { chat: 'inbox/conversations', lead: 'leads', contact: 'contacts' } as const;
const chargePath = (ws: string, source: ChargeSource) => `${wsPath(ws)}/${CHARGE_PATHS[source.kind]}/${source.id}/payment-links`;

/** GET contacts/{id}/payment-links (0.84.0): con qué se le cobra a esta persona y si tiene un chat por dónde mandárselo. */
export const contactChargesQuery = (ws: string, contact: string) =>
    queryOptions({
        queryKey: ['ws', ws, 'payments', 'contact', contact],
        queryFn: ({ signal }) => api.get<Charges & { has_chat: boolean }>(chargePath(ws, { kind: 'contact', id: contact }), signal),
    });

/** `source` es null mientras no se elige a quién («Nuevo cobro»): ahí no se puede cobrar todavía. */
export function useCharge(ws: string, source: ChargeSource | null) {
    const qc = useQueryClient();
    const url = source ? chargePath(ws, source) : '';
    return useMutation({
        // Con el mismo identificador mientras no cambien los datos (0.84.0): si la respuesta se perdió, tocar otra vez es el mismo cobro.
        mutationFn: (body: ChargeInput & { send?: boolean }) => once(url, body, (data) => api.post<ChargeResult>(url, data)),
        onSettled: () => (source ? refresh(qc, ws, source) : undefined),
    });
}

export function useCancelCharge(ws: string, source: ChargeSource) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.post<ChargeResult>(`${wsPath(ws)}/payments/links/${id}/cancel`, {}),
        onSettled: () => refresh(qc, ws, source),
    });
}

/**
 * Lo que cambia con un pago anotado en un lead o deshecho (0.85.0): el lead gana o vuelve a su etapa, así que se piden de nuevo los leads, lo
 * que va al lado del chat, los destacados y «Cobros»; desde la 0.92.0, también las cotizaciones, que pueden ser lo que se pagó. Escritas aquí
 * por lo mismo que `refreshKeys`; payments.test.tsx revisa que coincidan.
 */
export function salesKeys(ws: string): (readonly string[])[] {
    return [['charges'], ['leads'], ['inbox', 'panel'], ['highlights'], ['payments', 'contact'], ['sales-quotes']].map((key) => ['ws', ws, ...key]);
}

/** POST payments/links/{id}/undo: deshace un pago que se anotó en un lead. */
export function useUndoRecorded(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.post<ChargeResult>(`${wsPath(ws)}/payments/links/${id}/undo`, {}),
        onSettled: () => salesKeys(ws).forEach((queryKey) => void qc.invalidateQueries({ queryKey })),
    });
}

/**
 * Lo que se vuelve a pedir después de cobrar o anular: «Cobros» (0.84.0) y el perfil y la historia del chat, el detalle del lead o
 * lo de la persona. Son las claves de `chargesKey`, `inboxKeys.panel`/`inboxKeys.detail` y `leadKeys.detail` escritas aquí para
 * que el chat y el lead no carguen todo el módulo del otro (los textos por pantalla de app/routeTexts.ts); payments.test.ts revisa
 * que coincidan.
 */
export function refreshKeys(ws: string, source: ChargeSource): (readonly string[])[] {
    const own = {
        chat: [
            ['ws', ws, 'inbox', 'panel', source.id],
            ['ws', ws, 'inbox', 'conversation', source.id],
        ],
        lead: [['ws', ws, 'leads', 'detail', source.id]],
        contact: [['ws', ws, 'payments', 'contact', source.id]],
    }[source.kind];
    return [['ws', ws, 'charges'], ...own];
}

function refresh(qc: ReturnType<typeof useQueryClient>, ws: string, source: ChargeSource) {
    for (const queryKey of refreshKeys(ws, source)) void qc.invalidateQueries({ queryKey });
}
