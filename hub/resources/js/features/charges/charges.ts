import { useInfiniteQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { formatMoney } from '@/lib/format';
import type { PaymentLink } from '@/features/payments/api';

/*
 * La pantalla «Cobros» (0.81.0, modulos.md M11): `GET payments/links` con sus filtros y totales por moneda, «Recordar»,
 * «Ya lo revisé» y anular. Cada quien recibe del servidor solo los que puede ver.
 */

export const CHARGE_STATES = ['pending', 'review', 'paid', 'expired', 'refunded', 'cancelled', 'all'] as const;
export type ChargeState = (typeof CHARGE_STATES)[number];
/** Los días hacia atrás; 0 es todo. Lo pendiente y lo que hay que revisar sale siempre completo. */
export const CHARGE_PERIODS = [30, 90, 365, 0] as const;
export type ChargePeriod = (typeof CHARGE_PERIODS)[number];
export const DEFAULT_PERIOD: ChargePeriod = 90;

export interface ChargeFilters {
    state: ChargeState;
    days: ChargePeriod;
    q: string;
}

/** Por qué no se puede recordar ahora (`RemindPaymentLink`). */
export type RemindBlock = 'not_pending' | 'already_today' | 'in_process' | 'paid_part' | 'no_chat';

export interface Charge extends PaymentLink {
    review: 'short' | 'duplicate' | null;
    received_amount: string | null;
    missing_amount: string | null;
    /** Lo que llegó de más por el saldo de una cita (0.82.0) y hay que devolver. */
    extra_amount?: string | null;
    processing: boolean;
    payment_id: string | null;
    contact: { id: string; name: string | null; phone: string | null; can_open: boolean } | null;
    sent_by: { kind: 'user' | 'ai' | 'api' | 'booking' | 'chat_booking' | 'team'; name: string | null };
    origin: 'inbox' | 'lead' | 'booking' | 'api' | 'ai';
    /** Se pagó en el negocio y lo registró una persona (0.82.0): no pasó por una pasarela. */
    manual?: boolean;
    booking: { appointment_id: string | null; starts_at: string; date: string } | null;
    /** El paquete de sesiones que se pagó con este enlace (0.83.0). */
    package?: { purchase_id: string } | null;
    lead_id: string | null;
    conversation_id: string | null;
    reminded_at: string | null;
    remind_blocked: RemindBlock | null;
    can_cancel: boolean;
}

export interface ChargeTotal {
    count: number;
    amounts: { currency: string; amount: string }[];
}

export interface ChargesPageData {
    data: Charge[];
    next_page: number | null;
    totals: Record<ChargeState, ChargeTotal>;
}

export function parseState(raw: string | null): ChargeState {
    return CHARGE_STATES.find((s) => s === raw) ?? 'pending';
}

export function parsePeriod(raw: string | null): ChargePeriod {
    return raw === null ? DEFAULT_PERIOD : (CHARGE_PERIODS.find((d) => String(d) === raw) ?? DEFAULT_PERIOD);
}

/** Los estados que se muestran arriba: los anulados solo cuando hay (o si es lo que se está mirando). */
export function visibleStates(totals: ChargesPageData['totals'] | undefined, current: ChargeState): ChargeState[] {
    return CHARGE_STATES.filter((s) => s !== 'cancelled' || s === current || (totals?.cancelled.count ?? 0) > 0);
}

/** Lo que suma un estado, cada moneda aparte: «$ 250.000 · USD 40». */
export function totalText(total: ChargeTotal | undefined, currency: string, locale: string): string {
    const amounts = total?.amounts ?? [];
    return amounts.length === 0 ? formatMoney('0', currency, locale) : amounts.map((a) => formatMoney(a.amount, a.currency, locale)).join(' · ');
}

/** El enlace todavía se puede pagar: pendiente y sin vencer. */
export function payable(c: Pick<Charge, 'status' | 'url' | 'expires_at'>, now: number): boolean {
    return c.status === 'pending' && c.url !== null && (c.expires_at === null || Date.parse(c.expires_at) > now);
}

function query(filters: ChargeFilters): URLSearchParams {
    const p = new URLSearchParams({ state: filters.state, days: String(filters.days) });
    if (filters.q.trim() !== '') p.set('q', filters.q.trim());
    return p;
}

/** GET payments/links/export: el archivo con los mismos filtros. */
export function chargesExportUrl(ws: string, filters: ChargeFilters): string {
    return `${wsPath(ws)}/payments/links/export?${query(filters).toString()}`;
}

export const chargesKey = (ws: string) => ['ws', ws, 'charges'] as const;

export function useCharges(ws: string, filters: ChargeFilters, enabled: boolean) {
    return useInfiniteQuery({
        queryKey: [...chargesKey(ws), filters],
        enabled,
        initialPageParam: 1,
        queryFn: ({ pageParam, signal }) => {
            const p = query(filters);
            if (pageParam > 1) p.set('page', String(pageParam));
            return api.get<ChargesPageData>(`${wsPath(ws)}/payments/links?${p.toString()}`, signal);
        },
        getNextPageParam: (last) => last.next_page,
    });
}

/** Recordar, marcar como revisado o anular: la lista y sus totales se vuelven a pedir. */
export function useChargeAction(ws: string, action: 'remind' | 'reviewed' | 'cancel') {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.post(`${wsPath(ws)}/payments/links/${id}/${action}`, {}),
        onSettled: () => void qc.invalidateQueries({ queryKey: chargesKey(ws) }),
    });
}
