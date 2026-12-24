import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import type { FxMeta } from '@/components/ui/fx-note';
import { api } from '@/lib/api';

/*
 * Cuánto gana la agencia con cada cliente (0.94.0, `AgencyEarnings` en el hub). Solo se pide si `overview` dice que quien mira es dueño de la
 * agencia (`accounts[].earnings`): a los demás el hub les responde 403.
 */

export type Every = 'month' | 'quarter' | 'year';

/** Un valor y su moneda. Nunca se suman dos con monedas distintas. */
export interface Amount {
    currency: string;
    amount: string;
}

export interface ClientPrice extends Amount {
    every: Every;
    day: number;
    /** El mes de un cobro, si es por trimestre o por año. */
    month: number | null;
    /** La parte de un mes. */
    monthly: string;
    from: string;
    until: string | null;
    next_charge: string | null;
    saved_today: boolean;
}

export interface ClientEarnings {
    id: string;
    name: string;
    /** La moneda de su negocio. */
    currency: string;
    /** `paused`: le cobraba y ya no; `none`: nadie ha puesto cuánto. */
    state: 'priced' | 'paused' | 'none';
    /** El que vale hoy o, en pausa, el último. */
    price: ClientPrice | null;
    /** ¿Cuenta este mes? */
    counts: boolean;
    /** Este mes cuenta con el precio de antes: su cobro ya había pasado cuando cambió. */
    counted: (Amount & { every: Every }) | null;
    cost: { currency: string; plan: string; ai: string; total: string };
    /** Al mes, en la moneda de su precio; null sin precio o sin tasa de cambio. */
    left: (Amount & { fx: FxMeta | null }) | null;
}

/** Un cobro que ya llegó y nadie ha marcado. */
export interface DueCharge extends Amount {
    id: string;
    name: string;
    on: string;
}

export interface AgencyEarningsAccount {
    id: string;
    name: string;
    /** El negocio propio de la agencia: no es un cliente. */
    own: string | null;
    /** Hoy y este mes en el calendario de la agencia (AAAA-MM-DD y AAAA-MM). */
    today: string;
    month: string;
    currency: string;
    income: (Amount & { clients: number })[];
    last_month: Amount[];
    cost: { clients: number; currency: string; name: string | null; plan: string; ai: string; ai_month: string; ai_unknown: boolean; total: string };
    left: Amount[];
    /** Todo pasado a la moneda de la agencia, si hay más de una y se sabe la tasa. */
    total: { currency: string; income: string; cost: string; left: string; fx: FxMeta | null } | null;
    /** Cuánto vale uno de la moneda del plan en las demás. */
    rates: Record<string, number>;
    /** Cuántos no tienen precio puesto. */
    missing: number;
    /** Los que se fueron o están en pausa y todavía cuentan este mes. */
    gone: (Amount & { name: string; on: string; why: 'left' | 'paused'; charge_on: string })[];
    due: DueCharge[];
    clients: ClientEarnings[];
}

export interface AgencyEarnings {
    accounts: AgencyEarningsAccount[];
}

export interface PriceTerms {
    amount: string;
    currency: string;
    every: Every;
    day: number;
    month: number | null;
}

const base = (ws: string) => `${wsPath(ws)}/agency`;
export const earningsKey = (ws: string) => ['ws', ws, 'agency', 'earnings'] as const;

export function useAgencyEarnings(ws: string, enabled: boolean) {
    return useQuery({ queryKey: earningsKey(ws), enabled, queryFn: ({ signal }) => api.get<AgencyEarnings>(`${base(ws)}/earnings`, signal) });
}

/** Cada cambio responde con la cuenta completa: la pantalla queda al día sin volver a preguntar. */
function useKeep(ws: string) {
    const qc = useQueryClient();
    return (data: AgencyEarnings) => qc.setQueryData(earningsKey(ws), data);
}

const pricePath = (ws: string, client: string) => `${base(ws)}/clients/${encodeURIComponent(client)}/price`;

export function useSavePrice(ws: string) {
    const keep = useKeep(ws);
    return useMutation({ mutationFn: ({ client, ...terms }: PriceTerms & { client: string; this_month: boolean }) => api.put<AgencyEarnings>(pricePath(ws, client), terms), onSuccess: keep });
}

/** «Dejar de cobrarle»: deja de contar desde hoy. */
export function useStopPrice(ws: string) {
    const keep = useKeep(ws);
    return useMutation({ mutationFn: (client: string) => api.delete<AgencyEarnings>(pricePath(ws, client)), onSuccess: keep });
}

/** «Ya le cobré», de uno o de varios, y deshacerlo. No cambia ninguna cuenta. */
export function useMarkCharged(ws: string) {
    const keep = useKeep(ws);
    return useMutation({ mutationFn: (body: { clients: { id: string; on: string }[]; charged: boolean }) => api.post<AgencyEarnings>(`${base(ws)}/earnings/charged`, body), onSuccess: keep });
}
