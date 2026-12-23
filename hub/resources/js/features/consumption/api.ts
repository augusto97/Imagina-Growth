import { useQuery } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';

/*
 * «Consumo» (0.40.0, modulos.md M21): lo que gastó la IA en el mes (tokens y costo por función, modelo y persona,
 * frente al tope del plan) y lo que cobran los proveedores de los mensajes (WhatsApp por tipo y por número, llamadas,
 * SMS y correo), con la proyección al cierre. `GET consumption?month=AAAA-MM`; las cifras las calcula
 * `ConsumptionReport` en el hub y aquí solo se ordenan para mostrarlas.
 */

/** Desde qué día del mes se proyecta (el mismo `ConsumptionReport::PROJECT_FROM_DAY`). */
export const PROJECT_FROM_DAY = 3;

export interface AiPart {
    requests: number;
    tokens_in: number;
    tokens_out: number;
    cache_read: number;
    cache_write: number;
    cost_usd: number;
}

/** Un modelo usado con la clave del negocio y el precio con que se calculó (null: sin precio, o OpenRouter, que dice el costo). */
export interface OwnModelUsage extends AiPart {
    model: string;
    price: { input: number; output: number; cache_read: number | null; source: 'yours' | 'platform' | 'list' } | null;
}

export interface OwnProviderUsage extends AiPart {
    provider: 'anthropic' | 'openai' | 'gemini' | 'openrouter';
    label: string;
    /** OpenAI y Gemini no dicen cuánto costó: se estima con la lista o con el precio del negocio. */
    estimated: boolean;
    models: OwnModelUsage[];
}

/** Lo de la clave del negocio por proveedor y modelo (0.71.0, `ConsumptionReport::own`). */
export interface OwnAiUsage {
    usd: number;
    estimated: boolean;
    /** Modelos usados sin precio conocido: su costo quedó en 0. */
    unpriced: { provider: OwnProviderUsage['provider']; model: string }[];
    providers: OwnProviderUsage[];
    /** Al cierre al ritmo que va (null: mes cerrado o muy al comienzo). */
    projected_usd: number | null;
}

export interface AiConsumption {
    /** Todo lo del mes, con lo de la clave propia del negocio. */
    spent_usd: number;
    /** Lo de la clave propia del negocio (0.70.0): lo cobra su proveedor y no cuenta para el tope del plan. */
    own_usd?: number;
    /** Lo de la plataforma (0.71.0): `spent_usd` sin lo de la clave. */
    platform_usd?: number;
    own?: OwnAiUsage;
    spent_local: number | null;
    budget_usd: number;
    pct: number | null;
    configured: boolean;
    available: boolean;
    /** Por qué la IA no responde ahora (`AiAvailability`, 0.81.0); null si responde. */
    reason?: string | null;
    projected_usd: number | null;
    projected_local: number | null;
    budget_day: number | null;
    requests: number;
    tokens_in: number;
    tokens_out: number;
    cache_read: number;
    cache_write: number;
    features: (AiPart & { feature: string })[];
    models: (AiPart & { model: string })[];
    by_day: { date: string; cost_usd: number }[];
    you: (AiPart & { features: (AiPart & { feature: string })[] }) | null;
    /** Lo de las demás personas junto (solo sin el permiso de ver a cada una). */
    others: AiPart | null;
    automatic: AiPart;
    /** Cada persona (solo con `manageMembers`). */
    people: (AiPart & { id: string; name: string | null; you: boolean })[] | null;
}

export interface CostRow {
    messages: number;
    cost: number | null;
    cost_usd: number;
}

export interface WhatsAppNumber extends CostRow {
    id: string;
    name: string;
    identity: string | null;
    provider: string;
    official: boolean;
    status: string;
    /** Lo que dice Meta de este número (0.80.0); null si no se ha traído o no es oficial. */
    meta?: { cost: number | null; messages: number } | null;
}

/** Lo que Meta dice que cobra por los mensajes del mes (0.80.0), en la moneda del negocio. Se trae cada noche. */
export interface MetaFigure {
    cost: number | null;
    messages: number;
    /** Por qué no hay cifra: Meta no la muestra (`cost`) o falta la tasa de cambio (`rate`). */
    missing: 'cost' | 'rate' | null;
    synced_at: string;
}

export interface Consumption {
    month: string;
    months: string[];
    current: boolean;
    /** `elapsed`: qué día va; `ran`: los días que ya pasaron con la parte de hoy (el día 3 a las 8:00 son 2,33). */
    days: { elapsed: number; ran?: number; total: number };
    currency: string;
    ai: AiConsumption;
    whatsapp: {
        connected: boolean;
        official: boolean;
        unofficial: boolean;
        /** Respuestas de servicio gratis por número al mes (`WaRateCard::FREE_SERVICE_PER_NUMBER`). */
        free_service: number;
        by_kind: (CostRow & { kind: string })[];
        numbers: WhatsAppNumber[];
        /** null si todavía no se ha traído de Meta. */
        by_meta?: MetaFigure | null;
    };
    channels: (CostRow & { channel: string; projected: number | null })[];
    calls: { made: number; answered: number; talk_seconds: number; cost: number | null; currency: string; estimated: boolean } | null;
    history: { month: string; ai_usd: number; ai_own_usd?: number; messages: number | null; messages_usd: number }[];
    meta: {
        currency: string;
        estimated: true;
        fx: { rate: number | null; date: string | null; source: string | null; manual: boolean; stale: boolean };
        attribution_url: string | null;
    };
}

export const consumptionKey = (ws: string, month: string | null) => ['consumption', ws, month ?? 'current'] as const;

export function useConsumption(ws: string, month: string | null) {
    return useQuery({
        queryKey: consumptionKey(ws, month),
        queryFn: ({ signal }) => api.get<Consumption>(`${wsPath(ws)}/consumption${month === null ? '' : `?month=${encodeURIComponent(month)}`}`, signal),
        placeholderData: (prev) => prev,
    });
}

/* ── Lógica pura ─────────────────────────────────────────────────────────────── */

/** Tokens de una parte: lo que entra (con lo leído y escrito en la caché) y lo que sale. */
export function tokensOf(part: Pick<AiPart, 'tokens_in' | 'tokens_out' | 'cache_read' | 'cache_write'>): number {
    return part.tokens_in + part.tokens_out + part.cache_read + part.cache_write;
}

/** El tono del tope: bien hasta el 80 %, cuidado hasta el 100 %, pasado después. */
export function budgetTone(pct: number | null): 'ok' | 'warning' | 'critical' {
    if (pct === null || pct < 80) {
        return 'ok';
    }
    return pct >= 100 ? 'critical' : 'warning';
}

/** La parte de un total (0 a 1). */
export function shareOf(value: number, total: number): number {
    return total > 0 ? Math.max(0, Math.min(1, value / total)) : 0;
}

/**
 * Cuánto se multiplica lo que va para llegar al cierre, o null si no se proyecta (mes cerrado o muy al comienzo). De hoy
 * cuenta solo la parte que ya pasó, igual que en el hub (0.84.0).
 */
export function projectFactor(data: Pick<Consumption, 'current' | 'days'>): number | null {
    const { elapsed, total } = data.days;
    const ran = data.days.ran ?? elapsed;
    if (!data.current || elapsed < PROJECT_FROM_DAY || elapsed >= total || ran <= 0) {
        return null;
    }
    return total / ran;
}

/**
 * Qué se dice del cierre del mes (0.59.0): el mes ya cerró, aún es pronto, nada que proyectar (en cero no se dice
 * «unos $0») o la cifra al ritmo que va.
 */
export function closingState(projected: number | null, current: boolean): 'closed' | 'early' | 'none' | 'pace' {
    if (!current) return 'closed';
    if (projected === null) return 'early';
    return projected > 0 ? 'pace' : 'none';
}

/** Lo que va del canal (`whatsapp`, `sms`, `email`), o la fila vacía. */
export function channelRow(data: Pick<Consumption, 'channels'>, channel: string): Consumption['channels'][number] {
    return data.channels.find((c) => c.channel === channel) ?? { channel, messages: 0, cost: 0, cost_usd: 0, projected: null };
}

/**
 * Lo que va del mes en Meta (WhatsApp y llamadas que hizo el negocio) en la moneda del negocio, y a cuánto llegaría al
 * cierre. `null` si falta una tasa de cambio.
 */
export function metaBill(data: Consumption): { spent: number | null; projected: number | null } {
    const wa = channelRow(data, 'whatsapp');
    const calls = data.calls?.cost ?? 0;
    const callsKnown = data.calls === null || data.calls.cost !== null;
    const spent = wa.cost === null || !callsKnown ? null : wa.cost + calls;
    const factor = projectFactor(data);
    const projected = spent === null || factor === null ? null : Math.round(spent * factor * 100) / 100;
    return { spent, projected };
}

/** Los otros canales con algo que mostrar (SMS y correo). */
export function otherChannels(data: Pick<Consumption, 'channels'>): Consumption['channels'] {
    return data.channels.filter((c) => c.channel !== 'whatsapp' && (c.messages > 0 || c.cost_usd > 0));
}

/** ¿Hay algo de IA este mes? */
export function hasAi(ai: AiConsumption): boolean {
    return ai.requests > 0 || ai.spent_usd > 0;
}

/**
 * Quién paga la IA (0.84.0), una sola respuesta para toda la pantalla: el plan hasta su tope (`plan`), el negocio con su
 * clave (`own`) o nadie, porque todavía no hay IA (`none`). Antes, sin clave, arriba decía «falta conectar una clave» y
 * abajo «la IA está incluida en tu plan».
 */
export function aiPaidBy(ai: Pick<AiConsumption, 'configured' | 'available' | 'reason'>): 'plan' | 'own' | 'none' {
    if (ai.reason === 'plan') return 'none';
    if (ai.configured) return 'plan';
    return ai.available ? 'own' : 'none';
}

/** Sin IA y sin nada gastado en el mes: no hay cifra que mostrar, sino cómo encenderla. */
export function aiOff(ai: Pick<AiConsumption, 'configured' | 'available' | 'reason' | 'spent_usd'>): boolean {
    return aiPaidBy(ai) === 'none' && ai.spent_usd <= 0;
}

/** Se usó este mes y ahora no responde (0.84.0): por el tope, por un cambio de plan o porque su clave dejó de servir. */
export function aiStopped(data: { current: boolean; ai: Pick<AiConsumption, 'available' | 'requests' | 'spent_usd'> }): boolean {
    return data.current && !data.ai.available && (data.ai.requests > 0 || data.ai.spent_usd > 0);
}

/**
 * ¿Hay algo de Meta que detallar? Con un número no oficial Meta no cobra nunca: basta el resumen (0.84.0). Se mira lo que pasó en
 * el mes y no si el número sigue conectado: antes, un mes que ya cerró decía «todavía no tienes un número».
 */
export function hasMetaDetail(data: Pick<Consumption, 'channels' | 'calls' | 'whatsapp'>): boolean {
    const wa = data.whatsapp;
    return channelRow(data, 'whatsapp').cost_usd > 0 || (data.calls?.made ?? 0) > 0 || Boolean(wa.by_meta) || (wa.official && wa.by_kind.length > 0);
}

/** ¿Hay en la pantalla algún valor estimado o pasado de una moneda a otra? Sin ninguno, la nota del pie sobra. */
export function usesEstimates(data: Pick<Consumption, 'channels' | 'calls' | 'history' | 'ai'>): boolean {
    return data.channels.some((c) => c.cost_usd > 0) || (data.calls?.cost ?? 0) > 0 || data.history.some((h) => h.messages_usd > 0) || (data.ai.spent_local ?? 0) > 0;
}

/** Quién usó la IA, de más a menos, con lo automático al final (solo lo que tiene algo). */
export function whoUsedAi(ai: AiConsumption): { key: string; name: string | null; kind: 'person' | 'you' | 'others' | 'automatic'; part: AiPart }[] {
    const rows: { key: string; name: string | null; kind: 'person' | 'you' | 'others' | 'automatic'; part: AiPart }[] = [];
    if (ai.people !== null) {
        for (const p of ai.people) {
            rows.push({ key: p.id, name: p.name, kind: p.you ? 'you' : 'person', part: p });
        }
    } else {
        if (ai.you !== null) {
            rows.push({ key: 'you', name: null, kind: 'you', part: ai.you });
        }
        if (ai.others !== null) {
            rows.push({ key: 'others', name: null, kind: 'others', part: ai.others });
        }
    }
    rows.push({ key: 'automatic', name: null, kind: 'automatic', part: ai.automatic });
    return rows.filter((r) => r.part.requests > 0 || r.part.cost_usd > 0);
}

/** El gasto de IA de cada día del mes hasta hoy (o el mes entero si ya cerró), con los días sin uso en cero (0.61.0). */
export function dailySeries(data: Pick<Consumption, 'month' | 'current' | 'days'> & { ai: Pick<AiConsumption, 'by_day'> }): { day: string; date: string; cost: number }[] {
    const last = Math.max(0, data.current ? data.days.elapsed : data.days.total);
    const costs = new Map(data.ai.by_day.map((d) => [d.date, d.cost_usd]));
    return Array.from({ length: last }, (_, i) => {
        const date = `${data.month}-${String(i + 1).padStart(2, '0')}`;
        return { day: String(i + 1), date, cost: costs.get(date) ?? 0 };
    });
}

/** Los meses de la historia, del más nuevo al más viejo, con la parte de cada uno frente al mes que más gastó (en dólares). */
export function historyRows(history: Consumption['history']): (Consumption['history'][number] & { share: number; aiShare: number })[] {
    const max = Math.max(0, ...history.map((r) => r.ai_usd + r.messages_usd));
    return [...history].reverse().map((r) => {
        const total = r.ai_usd + r.messages_usd;
        return { ...r, share: shareOf(total, max), aiShare: shareOf(r.ai_usd, total) };
    });
}
