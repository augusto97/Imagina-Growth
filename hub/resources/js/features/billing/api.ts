import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';

/* Plan y facturación (modulos.md M21). Rutas en hub/routes/api/billing.php. */

export type MeterState = 'ok' | 'warning' | 'critical';
export type BillingStatus = 'trial' | 'active' | 'grace' | 'suspended';
/** Por qué está en gracia o suspendido (0.81.0). `overage` es solo de este negocio; los demás, de toda la cuenta. */
export type BillingReason = 'overdue' | 'trial' | 'overage' | 'manual';
export type InvoiceStatus = 'draft' | 'sent' | 'paid' | 'overdue' | 'void' | 'refunded';

export interface Meter {
    metric: string;
    value: number;
    limit: number | null;
    pct: number | null;
    state: MeterState;
}

export interface Usage {
    period: string;
    computed_at: string | null;
    meters: Meter[];
}

export interface PlanInfo {
    id: string;
    name: string;
    metric: 'orders' | 'contacts';
    included: number;
    modules: string[];
    limits: Record<string, number>;
    price_usd: string;
    price_cop: string | null;
    /** Sirve para cualquier negocio: `metric` e `included` ya vienen con lo que se le mide a este (0.72.0). */
    either?: boolean;
    /** Plan de agencia: clientes incluidos en el precio y lo que paga cada uno más. */
    clients_included?: number | null;
    extra_client_usd?: string | null;
    extra_client_cop?: string | null;
    /** La IA se cobra aparte, por lo que se usó en el mes. */
    ai_by_consumption?: boolean;
    /** Sus precios se muestran con «+ IVA» (0.98.0); se cobra lo que dicen. */
    plus_tax?: boolean;
}

export type BillingCycle = 'monthly' | 'annual';

export interface InvoiceLine {
    concept: string;
    quantity: number;
    unit_price: string;
    total: string;
}

export interface Invoice {
    id: string;
    number: string;
    period: string;
    /** 12: paga el año completo del plan; `period_end` es el último mes que cubre. */
    months?: number;
    period_end?: string;
    lines: InvoiceLine[];
    total: string;
    currency: string;
    status: InvoiceStatus;
    payment_url: string | null;
    due_at: string | null;
    paid_at: string | null;
    sent_at: string | null;
    has_pdf: boolean;
    notes: string | null;
}

export interface BillingOverview {
    account: {
        name: string;
        billing_status: BillingStatus;
        billing_reason?: BillingReason | null;
        billing_cycle?: BillingCycle;
        /** El último mes que cubre una factura anual (Y-m). */
        paid_until?: string | null;
        grace_ends_at: string | null;
        trial_ends_at: string | null;
    };
    plan: PlanInfo | null;
    /** Descuento por pagar el año, en %; 0: no se ofrece. */
    annual_discount_pct?: number;
    plan_source: 'assigned' | 'default' | 'unrestricted';
    /** La cuenta no paga ningún plan (0.98.0): se dice «Sin plan», nunca «$0 al mes». */
    no_plan?: boolean;
    usage: Usage;
    modules: { key: string; enabled: boolean; in_plan: boolean }[];
    plans: PlanInfo[];
    pending_request: {
        id: string;
        to_plan: string;
        billing_cycle?: BillingCycle | null;
        created_at: string | null;
    } | null;
    invoices: Invoice[] | null;
    can_manage_billing: boolean;
    /** Con qué se puede pagar en línea (0.74.0); vacío: se paga como diga cada factura. */
    gateways?: BillingGatewayInfo[];
    /** El cobro automático de la cuenta: el que cobra, el que falta autorizar o el que terminó hace poco. */
    subscription?: Subscription | null;
    /** Al cancelar puede dejar el plan (la cuenta queda sin plan). */
    can_end_plan?: boolean;
    /** «Lo que te devolvió la plataforma» (0.29.0, `PlatformReturn`). Opcional por si el hub es anterior. */
    return?: PlatformReturn;
}

/* ── Cobro automático (0.74.0, `SubscriptionController`) ─────────────────────────────────────────────────────────── */

export type GatewayKey = 'mercadopago' | 'paypal';

export interface BillingGatewayInfo {
    key: GatewayKey;
    label: string;
    test: boolean;
}

export type SubscriptionStatus = 'pending' | 'active' | 'past_due' | 'cancelled' | 'expired';
/** `invoices`: sigue con el plan y paga cada factura; `plan`: deja el plan al terminar lo pagado. */
export type CancelMode = 'invoices' | 'plan';

export interface Subscription {
    id: string;
    provider: GatewayKey;
    test: boolean;
    status: SubscriptionStatus;
    plan_id: string;
    cycle: BillingCycle;
    currency: string;
    amount: string;
    businesses: number;
    /** Primer cobro, si no fue al autorizar. */
    start_at: string | null;
    /** Desde cuándo rige el plan, si no fue al autorizar. */
    apply_at: string | null;
    next_charge_at: string | null;
    last_charge_at: string | null;
    failed_at: string | null;
    /** La pasarela vuelve a intentar sola el cobro que falló. */
    retrying: boolean;
    /** Por qué lo rechazó el banco, si la pasarela lo dice. */
    failed_reason: string | null;
    cancel_mode: CancelMode | null;
    cancel_reason: string | null;
    cancelled_at: string | null;
    ends_at: string | null;
    created_at: string | null;
}

export interface SubscriptionOption {
    plan_id: string;
    plan: string;
    cycle: BillingCycle;
    provider: GatewayKey;
    label: string;
    test: boolean;
    currency: string;
    /** Lo que cobra la pasarela cada vez. */
    amount: string;
    months: number;
    businesses: number;
    extras: number;
    lines: { concept: string; quantity: number; unit_price: string }[];
    /** null: se cobra al autorizar. */
    start_at: string | null;
    /** null: el plan rige al autorizar. */
    apply_at: string | null;
    paid_by: 'invoice' | 'subscription' | 'trial' | null;
    /** Al subir de plan, la diferencia de los días que quedan (va en una factura aparte). */
    adjustment: string | null;
    replaces: boolean;
}

export type ReturnReason = 'no_plan' | 'free' | 'no_rate';

export interface ReturnSource {
    /** Módulo de `MoneyGenerated::MODULES` (flows, campaigns, ai_agent…). */
    key: string;
    revenue: number;
    orders: number;
}

/** Lo que generó la plataforma frente a lo que cuesta el plan, en la moneda del espacio de trabajo. */
export interface PlatformReturn {
    currency: string;
    plan: { id: string; name: string } | null;
    /** Precio del plan en la moneda del espacio de trabajo; null sin precio (`reason`). */
    price: number | null;
    price_source: { amount: number; currency: string } | null;
    reason: ReturnReason | null;
    current: { from: string; to: string; generated: number; orders: number; ratio: number | null; sources: ReturnSource[] };
    previous: { from: string; to: string; generated: number; orders: number; ratio: number | null };
    change_pct: number | null;
    /** El mes aún no termina (lo de este mes es hasta hoy). */
    in_progress: boolean;
}

const key = (ws: string) => ['ws', ws, 'billing'] as const;

export function useBilling(ws: string) {
    return useQuery({
        queryKey: key(ws),
        queryFn: ({ signal }) => api.get<BillingOverview>(`${wsPath(ws)}/billing`, signal),
    });
}

export function useRefreshUsage(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: () => api.post<{ usage: Usage }>(`${wsPath(ws)}/billing/usage/refresh`),
        onSuccess: (data) => qc.setQueryData<BillingOverview>(key(ws), (old) => (old ? { ...old, usage: data.usage } : old)),
    });
}

export function useRequestPlan(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (body: { plan_id: string; billing_cycle: BillingCycle; note?: string }) => api.post<{ id: string; to_plan: string }>(`${wsPath(ws)}/billing/plan-request`, body),
        onSuccess: () => void qc.invalidateQueries({ queryKey: key(ws) }),
    });
}

/** Lo que cobraría cada medio de pago por ese plan, y desde cuándo. */
export function useSubscriptionQuote(ws: string, planId: string | null, cycle: BillingCycle) {
    return useQuery({
        queryKey: [...key(ws), 'quote', planId, cycle],
        queryFn: () => api.post<{ options: SubscriptionOption[] }>(`${wsPath(ws)}/billing/subscription/quote`, { plan_id: planId, cycle }),
        enabled: planId !== null,
        staleTime: 0,
        gcTime: 0,
    });
}

export function useStartSubscription(ws: string) {
    return useMutation({
        mutationFn: (body: { plan_id: string; cycle: BillingCycle; provider: GatewayKey; amount: string; payer_email?: string }) =>
            api.post<{ id: string; url: string }>(`${wsPath(ws)}/billing/subscription`, body),
    });
}

/** Consulta la pasarela al volver de ella; el resumen se vuelve a pedir porque pudo cambiar el plan y las facturas. */
export function useRefreshSubscription(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: () => api.post<{ subscription: Subscription | null }>(`${wsPath(ws)}/billing/subscription/refresh`),
        onSuccess: () => qc.invalidateQueries({ queryKey: key(ws), exact: true }),
    });
}

export function useCancelSubscription(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (mode: CancelMode) => api.post<{ subscription: Subscription | null }>(`${wsPath(ws)}/billing/subscription/cancel`, { mode }),
        onSuccess: () => qc.invalidateQueries({ queryKey: key(ws), exact: true }),
    });
}

export const invoicePdfUrl = (ws: string, invoice: string) => `${wsPath(ws)}/billing/invoices/${encodeURIComponent(invoice)}/pdf`;
