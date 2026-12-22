import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { BillingGatewayInfo, GatewayKey, Subscription } from '@/features/billing/api';
import { api } from '@/lib/api';
import type { MoneyRow } from './summary';

/*
 * Plataforma → Cobros (0.74.0, modulos.md M21): los cobros automáticos de los clientes, los pagos en línea por revisar y
 * los últimos (`PlatformSubscriptionsController`).
 */

export interface PlatformSubscription extends Subscription {
    account_id: string | null;
    account: string | null;
    plan: string;
    /** La pasarela todavía no confirma que dejó de cobrar: la revisión de cada hora insiste. */
    stopping: boolean;
    /** Activa, pero la pasarela no trajo el cobro que tocaba en esa fecha. */
    missing_since: string | null;
    last_synced_at: string | null;
}

export type PaymentReview = 'duplicate' | 'unapplied' | 'after_cancel' | 'mismatch' | 'reversed' | 'partial';

export interface PlatformPayment {
    id: string;
    provider: GatewayKey;
    kind: 'checkout' | 'payment' | 'charge';
    status: 'pending' | 'approved' | 'rejected' | 'reversed';
    amount: string;
    /** Cuánto se ha devuelto. */
    refunded: string | null;
    currency: string;
    method: string | null;
    review: PaymentReview | null;
    test: boolean;
    reference: string;
    paid_at: string | null;
    created_at: string | null;
    account_id: string | null;
    account: string | null;
    invoice: string | null;
}

export interface CollectionsData {
    gateways: BillingGatewayInfo[];
    subscriptions: PlatformSubscription[];
    review: PlatformPayment[];
    payments: PlatformPayment[];
}

const base = '/api/platform';
const key = ['platform', 'subscriptions'] as const;

export function useCollections() {
    return useQuery({ queryKey: key, queryFn: ({ signal }) => api.get<CollectionsData>(`${base}/subscriptions`, signal) });
}

export function useSubscriptionAction() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (v: { id: string; action: 'sync' | 'cancel' }) => api.post<Subscription>(`${base}/subscriptions/${v.id}/${v.action}`),
        onSettled: () => void qc.invalidateQueries({ queryKey: ['platform'] }),
    });
}

export function useReviewPayment() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.post(`${base}/payments/${id}/reviewed`),
        onSuccess: () => void qc.invalidateQueries({ queryKey: key }),
    });
}

/** Lo que entra solo cada mes, por moneda: la cuota anual cuenta como su doceava parte. Sin las de prueba. */
export function monthlyRecurring(subscriptions: Pick<PlatformSubscription, 'status' | 'currency' | 'amount' | 'cycle' | 'test'>[]): MoneyRow[] {
    const totals = new Map<string, number>();
    for (const s of subscriptions) {
        if (s.test || (s.status !== 'active' && s.status !== 'past_due')) continue;
        totals.set(s.currency, (totals.get(s.currency) ?? 0) + Number(s.amount) / (s.cycle === 'annual' ? 12 : 1));
    }
    return [...totals].map(([currency, amount]) => ({ currency, amount: amount.toFixed(2) }));
}
