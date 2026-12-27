import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { numberFormat } from '@/lib/intlCache';

/*
 * «Cómo pagar menos» en Consumo (0.94.0, modulos.md M21): lo que pasó en los últimos días, cuánto se ahorraría al mes, de dónde sale y un botón
 * que lo hace. Las cifras las calcula el hub (`SavingsReport`): solo llega lo que aplica y vale la pena.
 */

interface Money {
    usd: number;
    /** En la moneda del negocio; null si falta la tasa de cambio. */
    local: number | null;
}

/** Lo que cobra Meta por cada mensaje en un país (en dólares) y lo que costaría de la otra forma (0: no se manda). */
export interface SavingRate {
    country: string;
    messages: number;
    from: number;
    to: number;
    /** Desde cuándo, si es una tarifa que todavía no empieza. */
    since: string | null;
}

interface TipBase {
    messages: number;
    /** Lo que costaron esos mensajes. */
    cost: Money;
    /** Lo que se ahorraría al mes, ya redondeado hacia abajo. */
    saving: Money;
    rates: SavingRate[];
}

export interface OpenChatTip extends TipBase {
    key: 'open_chat';
    /** `draft`: tiene cambios sin publicar, así que se prende ahí con lo demás. */
    flows: { id: string; name: string; messages: number; draft: boolean }[];
}

export interface GroupTip extends TipBase {
    key: 'never_read' | 'email_readers';
    people: number;
    /** El grupo ya guardado, si existe. */
    group: { id: string; name: string } | null;
}

export interface SplitTip extends TipBase {
    key: 'split_replies';
    /** Cuántas personas del equipo contestan así. */
    people: number;
    /** De los mensajes de más, los del agente con IA. */
    agent: number;
    /** Cuándo se le contó al equipo, si fue hace poco. */
    told_at: string | null;
}

export type SavingTip = OpenChatTip | GroupTip | SplitTip;

export interface Savings {
    days: number;
    currency: string;
    /** Meta cobró menos de lo estimado en ese mes (`AAAA-MM`): la cifra ya lo tiene en cuenta. */
    meta_check: { month: string; pct: number } | null;
    tips: SavingTip[];
}

const savingsKey = (ws: string) => ['consumption', ws, 'savings'] as const;

export function useSavings(ws: string, enabled = true) {
    return useQuery({ queryKey: savingsKey(ws), queryFn: ({ signal }) => api.get<Savings>(`${wsPath(ws)}/consumption/savings`, signal), staleTime: 60_000, enabled });
}

export interface SavingDone {
    open_chat: { changed: { id: string; name: string }[]; skipped: { id: string; name: string; reason: string }[] };
    group: { group: { id: string; name: string } };
    split_replies: { told: number };
}

/** El botón de un consejo: hace lo que dice y la lista se pide de nuevo. */
export function useSavingTip<K extends keyof SavingDone>(ws: string, tip: SavingTip['key']) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (body: { flows?: string[] }) => api.post<SavingDone[K]>(`${wsPath(ws)}/consumption/savings/${tip}`, body),
        onSuccess: () => {
            // La campaña nueva lee los grupos al abrir (`campaignKeys.options`): con los de antes no vería el que se acaba de guardar y saldría con él.
            qc.removeQueries({ queryKey: ['ws', ws, 'campaigns', 'options'] });
            // Lo demás que cambió es una automatización o un grupo.
            for (const queryKey of [savingsKey(ws), ['ws', ws, 'flows'], ['ws', ws, 'segments']]) void qc.invalidateQueries({ queryKey });
        },
    });
}

/** Una tarifa de Meta en dólares, con los decimales que tenga («US$0,0125», «US$0,002»). */
export function formatRate(usd: number, locale: string): string {
    return `US$${numberFormat(locale, { minimumFractionDigits: 2, maximumFractionDigits: 4 }).format(usd)}`;
}
