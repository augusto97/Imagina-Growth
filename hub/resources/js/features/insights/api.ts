import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import type { Discount } from '@/features/discount/types';
import { api } from '@/lib/api';

/* Hallazgos (M17, inteligencia.md §5). Rutas en hub/routes/api/insights.php. */

export type InsightStatus = 'new' | 'seen' | 'snoozed' | 'dismissed' | 'actioned' | 'expired';
export type InsightListStatus = 'open' | 'snoozed' | 'actioned' | 'dismissed' | 'expired';
export const LIST_STATUSES: InsightListStatus[] = ['open', 'snoozed', 'actioned', 'dismissed', 'expired'];
/** Días para posponer una recomendación (Insight::SNOOZE_DAYS en el hub). */
export const SNOOZE_DAYS = [1, 3, 7, 30] as const;

/** Categorías de App\Domain\Intelligence\Insights\DetectorCatalog::CATEGORIES. */
export const CATEGORIES = ['conversations', 'sales', 'customers', 'messaging', 'measurement', 'services'] as const;
export type InsightCategory = (typeof CATEGORIES)[number];

export type TermUnit = 'count' | 'rate' | 'money' | 'days' | 'number';

export interface ImpactTerm {
    label: string;
    value: number;
    unit: TermUnit;
    /** Clave del supuesto editable (config/igr-insights.php), si el factor es un supuesto. */
    assumption: string | null;
}

/**
 * «Hacer ahora» que todavía no dejó nada funcionando (RunInsightAction::PENDING en el hub): falta un paso o un canal, la
 * automatización quedó en borrador o ya existía apagada. La recomendación sigue abierta y se cierra sola cuando se prende.
 */
export const PENDING_RESULTS: readonly string[] = ['strategy_needs_setup', 'flow_draft', 'flow_off', 'channel_missing'];

/** Las acciones que se hacen con 1 clic (InsightActions::ONE_CLICK en el hub). */
export const ONE_CLICK_KINDS = ['activate_flow', 'create_campaign', 'calendar_campaign', 'activate_strategy', 'create_segment', 'limit_frequency'] as const;
export type OneClickKind = (typeof ONE_CLICK_KINDS)[number];

export interface InsightAction {
    label: string;
    to?: string;
    /** Solo en `url`: la página de afuera (el admin de la tienda, PageSpeed); abre en otra pestaña. */
    url?: string;
    /**
     * link (por defecto), open_leads y url son enlaces; los de ONE_CLICK_KINDS se hacen con 1 clic: activar el flujo,
     * crear la campaña, prender la estrategia, crear el grupo o bajar el límite de mensajes (0.33.0, R11).
     */
    kind?: 'link' | 'open_leads' | 'url' | OneClickKind;
    /** Un segundo enlace al lado del botón («Ver el embudo»), para revisar antes de hacer. */
    also?: { label: string; to: string } | null;
    /** El cupón que daría el botón a cada persona y el nombre de lo que prende (0.84.0): se dice antes. */
    discount?: (Discount & { name: string }) | null;
}

/** Lo que vendió una recomendación atendida desde que se atendió (ActionedSales en el hub). */
export interface InsightOutcome {
    revenue: string;
    orders: number;
    since: string;
}

export interface Insight {
    id: string;
    detector: string;
    number: number | null;
    category: InsightCategory;
    severity: string;
    title: string;
    facts: Record<string, unknown>;
    impact: string | null;
    formula: { terms: ImpactTerm[]; total: number; text: string } | null;
    assumptions: string[];
    action: InsightAction | null;
    /** El resultado de «Hacer ahora» y cuándo, o null si se marcó a mano o no se ha hecho. */
    done?: { result: string; at: string | null } | null;
    /** Solo en las atendidas: lo que vendió desde que se atendió; null si su acción no se mide en ventas. */
    outcome?: InsightOutcome | null;
    status: InsightStatus;
    period_start: string | null;
    period_end: string | null;
    valid_until: string | null;
    snoozed_until?: string | null;
    created_at: string | null;
    updated_at: string | null;
}

export interface InsightsSummary {
    open: number;
    impact_open: number;
    actioned_month: number;
    impact_actioned_month: number;
    /** Lo que vendieron las atendidas este mes desde que se atendieron, sin contar dos veces una misma automatización. */
    actioned_sales?: { revenue: string; orders: number; measured: number };
    snoozed?: number;
    by_category: Record<InsightCategory, number>;
    /** Cuándo terminó bien la última revisión (0.84.0); null si nunca se han revisado. */
    checked_at?: string | null;
}

export interface Assumption {
    key: string;
    value: number;
    default: number;
    unit: 'rate';
    min: number;
    max: number;
    edited: boolean;
}

export interface DetectorInfo {
    number: number;
    key: string;
    category: InsightCategory;
    cadence: 'nightly' | 'weekly';
    phase: number;
    enabled: boolean;
    last_run: { status: 'ok' | 'skipped' | 'failed' | 'disabled'; found?: number; reason?: string; at?: string | null } | null;
}

export interface InsightFilters {
    status: InsightListStatus;
    category?: InsightCategory | '';
    severity?: string;
}

const keys = {
    all: (ws: string) => ['ws', ws, 'insights'] as const,
    list: (ws: string, f: InsightFilters) => ['ws', ws, 'insights', 'list', f.status, f.category ?? '', f.severity ?? ''] as const,
    one: (ws: string, id: string) => ['ws', ws, 'insights', 'one', id] as const,
    settings: (ws: string) => ['ws', ws, 'insights', 'settings'] as const,
};

export function useInsights(ws: string, filters: InsightFilters) {
    return useQuery({
        queryKey: keys.list(ws, filters),
        queryFn: async ({ signal }) => {
            const q = new URLSearchParams({ status: filters.status });
            if (filters.category) q.set('category', filters.category);
            if (filters.severity) q.set('severity', filters.severity);
            return api.get<{ data: Insight[]; meta: InsightsSummary }>(`${wsPath(ws)}/insights?${q.toString()}`, signal);
        },
    });
}

export function useInsight(ws: string, id: string) {
    const qc = useQueryClient();
    return useQuery({
        queryKey: keys.one(ws, id),
        queryFn: async ({ signal }) => {
            const insight = await api.get<Insight>(`${wsPath(ws)}/insights/${encodeURIComponent(id)}`, signal);
            // Abrirlo lo marca «visto»: la lista y el Inicio deben reflejarlo.
            void qc.invalidateQueries({ queryKey: [...keys.all(ws), 'list'] });
            return insight;
        },
    });
}

export function useUpdateInsight(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, status, days }: { id: string; status: 'dismissed' | 'actioned' | 'seen' | 'snoozed'; days?: number }) =>
            api.patch<Insight>(`${wsPath(ws)}/insights/${encodeURIComponent(id)}`, status === 'snoozed' ? { status, days } : { status }),
        onSuccess: (insight) => {
            qc.setQueryData(keys.one(ws, insight.id), insight);
            void qc.invalidateQueries({ queryKey: keys.all(ws) });
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'analytics', 'overview'] });
        },
    });
}

/**
 * «Hacer ahora» con 1 clic: activa el flujo, crea la campaña o el grupo, prende la estrategia o baja el límite y devuelve
 * a dónde ir. Si todavía no quedó prendido (PENDING_RESULTS), la recomendación sigue abierta y lleva a terminarlo.
 */
export function useRunInsightAction(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        /** `discount`: el porcentaje del cupón que se eligió dar; 0, ninguno; sin el dato, el recomendado. */
        mutationFn: ({ id, discount = null }: { id: string; discount?: number | null }) =>
            api.post<{ to: string; result: string; insight: Insight }>(`${wsPath(ws)}/insights/${encodeURIComponent(id)}/act`, discount === null ? {} : { discount }),
        onSuccess: (res) => {
            qc.setQueryData(keys.one(ws, res.insight.id), res.insight);
            void qc.invalidateQueries({ queryKey: keys.all(ws) });
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'flows'] });
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'campaigns'] });
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'strategies'] });
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'segments'] });
        },
    });
}

export function useInsightSettings(ws: string) {
    return useQuery({
        queryKey: keys.settings(ws),
        queryFn: async ({ signal }) => api.get<{ assumptions: Assumption[]; detectors: DetectorInfo[] }>(`${wsPath(ws)}/insights/settings`, signal),
    });
}

/** Cambia un supuesto (o lo devuelve a su valor por defecto con null) y recalcula los hallazgos abiertos. */
export function useUpdateAssumption(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ key, value }: { key: string; value: number | null }) =>
            api.put<{ assumptions: Assumption[]; updated: number }>(`${wsPath(ws)}/insights/assumptions/${encodeURIComponent(key)}`, { value }),
        onSuccess: () => void qc.invalidateQueries({ queryKey: keys.all(ws) }),
    });
}
