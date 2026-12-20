import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api } from '@/lib/api';

/*
 * Plataforma → IA (0.71.0, modulos.md M21, solo superadmin): lo que se le paga al proveedor de IA en el mes, lo de cada
 * cliente y lo de las claves propias. Las cifras las calcula el hub (`Billing\Platform\PlatformAiUsage`); aquí los
 * tipos, las consultas y la lógica pura de la pantalla, con pruebas.
 */

export interface AiUsagePart {
    requests: number;
    tokens_in: number;
    tokens_out: number;
    cache_read: number;
    cache_write: number;
    cost_usd: number;
}

export interface PlatformAiClient {
    id: string;
    name: string;
    account: { id: string; name: string } | null;
    plan: { name: string; price_usd: number | null } | null;
    platform_usd: number;
    platform_requests: number;
    projected_usd: number | null;
    budget_usd: number;
    /** Lo de la plataforma frente a su tope (null sin tope). */
    pct: number | null;
    /** Lo de la plataforma frente al precio de su plan (null sin plan con precio). */
    plan_pct: number | null;
    own_usd: number;
    own_requests: number;
    own_providers: string[];
}

export interface PlatformAiUsage {
    month: string;
    months: string[];
    current: boolean;
    days: { elapsed: number; total: number };
    access: { enabled: boolean; billing: 'mixed' | 'platform' | 'own'; platform_pays: boolean; key_configured: boolean };
    bill: AiUsagePart & {
        provider: string;
        spent_usd: number;
        projected_usd: number | null;
        previous_usd: number;
        cop: number | null;
        projected_cop: number | null;
    };
    models: (AiUsagePart & { model: string })[];
    features: (AiUsagePart & { feature: string })[];
    by_day: { date: string; cost_usd: number }[];
    clients: { list: PlatformAiClient[]; total: number };
    own: { usd: number; workspaces: number; providers: { provider: string; label: string; keys: number; errors: number; usd: number; requests: number }[] };
    history: { month: string; platform_usd: number; own_usd: number }[];
    prices: {
        claude: { model: string; input: number; output: number; cache_read: number; cache_write: number; cache_write_1h: number }[];
        list: { count: number; synced_at: string | null; ok: boolean | null; error: string | null };
    };
}

/** `POST /api/platform/ai-prices/sync`. */
export interface PriceSyncStatus {
    ok: boolean;
    count: number;
    error: string | null;
    at: string;
}

export const platformAiUsageKey = (month: string | null) => ['platform', 'ai-usage', month ?? 'current'] as const;

export function usePlatformAiUsage(month: string | null) {
    return useQuery({
        queryKey: platformAiUsageKey(month),
        queryFn: ({ signal }) => api.get<PlatformAiUsage>(`/api/platform/ai-usage${month === null ? '' : `?month=${encodeURIComponent(month)}`}`, signal),
    });
}

export function useSyncAiPrices() {
    const client = useQueryClient();
    return useMutation({
        mutationFn: () => api.post<PriceSyncStatus>('/api/platform/ai-prices/sync'),
        onSettled: () => void client.invalidateQueries({ queryKey: ['platform', 'ai-usage'] }),
    });
}

/* ── Lógica pura ────────────────────────────────────────────────────────────── */

/** Qué avisar arriba: la IA de la plataforma apagada, sin clave, o que la plataforma no paga nada. */
export function accessNotice(access: PlatformAiUsage['access']): 'off' | 'no_key' | 'own_only' | null {
    if (!access.enabled) return 'off';
    if (access.billing === 'own') return 'own_only';
    if (!access.key_configured) return 'no_key';
    return null;
}

/** Cuánto cambió frente al mes pasado (en %, redondeado), o null si el mes pasado fue cero. */
export function changeVsPrevious(value: number, previous: number): number | null {
    if (previous <= 0) return null;
    return Math.round(((value - previous) / previous) * 100);
}

/** El tono del tope de un cliente: bien hasta el 80 %, cuidado hasta el 100 %, pasado después. */
export function budgetState(pct: number | null): 'ok' | 'warning' | 'critical' {
    if (pct === null || pct < 80) return 'ok';
    return pct >= 100 ? 'critical' : 'warning';
}

/** Lo que cuesta su IA frente a lo que paga por el plan: bien hasta el 25 %, cuidado hasta el 50 %, alto después. */
export function marginState(planPct: number | null): 'ok' | 'warning' | 'critical' {
    if (planPct === null || planPct < 25) return 'ok';
    return planPct >= 50 ? 'critical' : 'warning';
}

export type ClientFilter = 'all' | 'budget' | 'margin' | 'own';

const fold = (s: string) =>
    s
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .trim();

/**
 * Los clientes que se ven: la búsqueda (nombre del negocio o de la cuenta, sin tildes ni mayúsculas) y el filtro
 * (cerca del tope, la IA cuesta mucho frente al plan, o con su propia clave).
 */
export function filterClients(list: PlatformAiClient[], query: string, filter: ClientFilter): PlatformAiClient[] {
    const q = fold(query);
    return list.filter((c) => {
        if (q !== '' && !fold(c.name).includes(q) && !fold(c.account?.name ?? '').includes(q)) return false;
        if (filter === 'budget') return budgetState(c.pct) !== 'ok';
        if (filter === 'margin') return marginState(c.plan_pct) !== 'ok';
        if (filter === 'own') return c.own_usd > 0 || c.own_providers.length > 0;
        return true;
    });
}

/** Cuántos clientes hay en cada filtro (para los números de los botones). */
export function clientCounts(list: PlatformAiClient[]): Record<ClientFilter, number> {
    return {
        all: list.length,
        budget: filterClients(list, '', 'budget').length,
        margin: filterClients(list, '', 'margin').length,
        own: filterClients(list, '', 'own').length,
    };
}

/** Las filas con su parte frente al total (0 a 1), para las barras. */
export function withShare<T extends { cost_usd: number }>(rows: T[]): (T & { share: number })[] {
    const total = rows.reduce((s, r) => s + r.cost_usd, 0);
    return rows.map((r) => ({ ...r, share: total > 0 ? Math.max(0, Math.min(1, r.cost_usd / total)) : 0 }));
}

/** Los meses de la historia del más nuevo al más viejo, con su parte frente al que más sumó. */
export function historyBars(history: PlatformAiUsage['history']): (PlatformAiUsage['history'][number] & { share: number; platformShare: number })[] {
    const max = Math.max(0, ...history.map((h) => h.platform_usd + h.own_usd));
    return [...history].reverse().map((h) => {
        const total = h.platform_usd + h.own_usd;
        return { ...h, share: max > 0 ? total / max : 0, platformShare: total > 0 ? h.platform_usd / total : 0 };
    });
}

/** ¿La lista pública de precios está vieja? (más de `days` días sin traerse, o nunca). */
export function pricesStale(syncedAt: string | null, now: Date, days = 3): boolean {
    if (syncedAt === null) return true;
    return now.getTime() - new Date(syncedAt).getTime() > days * 86_400_000;
}
