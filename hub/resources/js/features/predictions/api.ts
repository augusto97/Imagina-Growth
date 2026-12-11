import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import type { StrategyKey } from '@/features/strategies/types';
import { api } from '@/lib/api';

/* Predicciones (M17, inteligencia.md §4). Rutas en hub/routes/api/predictions.php. */

export const MODEL_KEYS = ['edno', 'churn', 'clv', 'propensity', 'affinity', 'next_product', 'price_band', 'best_hour', 'engagement'] as const;
export type ModelKey = (typeof MODEL_KEYS)[number];
export type RunStatus = 'completed' | 'heuristic' | 'insufficient_data' | 'failed' | 'never';
export type Reliability = 'high' | 'medium' | 'low' | null;

export interface Aggregate {
    predicted_total: number;
    actual_total: number;
    error_pct: number | null;
    mae: number | null;
    correlation: number | null;
}

export interface Decile {
    decile: number;
    customers: number;
    predicted: number;
    actual: number;
}

/**
 * Cuándo estará lista una predicción (PredictionSchedule::readiness, R12): al terminar la importación, en minutos, con
 * más datos, con el servicio de predicciones o en la próxima corrida. null = ya está.
 */
export interface Readiness {
    when: 'after_import' | 'soon' | 'more_data' | 'service' | 'at';
    at?: string;
    need?: number;
    have?: number;
    need_months?: number;
    have_months?: number;
}

/** La estrategia que pone a trabajar una predicción o un atajo de grupo (PredictionsOverview::STRATEGIES). */
export interface PredictionStrategy {
    key: StrategyKey;
    name: string;
    status: string;
    on: boolean;
}

export interface ModelRun {
    key: ModelKey;
    status: RunStatus;
    trained_at: string | null;
    reason: string | null;
    reliability: Reliability;
    ready?: Readiness | null;
    params: { channels?: Record<string, number> } | null;
    metrics: {
        customers?: number;
        holdout_days?: number;
        auc?: number | null;
        active_in_holdout_pct?: number | null;
        purchases?: Aggregate | null;
        purchases_by_decile?: Decile[];
        revenue?: Aggregate | { error: string } | null;
        due_in_holdout?: number;
        due_and_bought?: number;
        precision_pct?: number | null;
        median_error_days?: number | null;
        within_15_days_pct?: number | null;
        contacts?: number;
        transitions?: number;
        contacts_with_hour?: number;
        contacts_with_channel?: number;
        bands?: Record<string, number>;
        [key: string]: unknown;
    };
}

export interface PredictionsOverview {
    models: ModelRun[];
    ml_configured: boolean;
    coverage: { contacts: number; customers: number; with_clv: number; with_churn: number; with_next_order: number; with_affinity: number };
    distributions: {
        churn: Record<string, number>;
        p_alive: { from: number; to: number; n: number }[];
        next_order: { overdue: number; next_7: number; next_30: number; later: number };
        clv_total: string;
    };
    holdout_days: number;
    schedule?: { importing: boolean; imported_at: string | null; next_nightly_at: string; next_training_at: string };
    /** Por predicción (`churn`, `edno`, `next_product`) o atajo (`high_value_at_risk`, `buying_soon`). */
    strategies?: Partial<Record<ModelKey | Preset, PredictionStrategy>>;
}

export const PRESETS = ['high_value_at_risk', 'buying_soon', 'disengaged'] as const;
export type Preset = (typeof PRESETS)[number];

const base = (ws: string) => `${wsPath(ws)}/predictions`;

export const predictionsKey = (ws: string) => ['ws', ws, 'predictions'] as const;

export function usePredictions(ws: string) {
    return useQuery({
        queryKey: predictionsKey(ws),
        queryFn: ({ signal }) => api.get<PredictionsOverview>(base(ws), signal),
        // Mientras se importa la historia o se calcula después, la pantalla se pone al día sola.
        refetchInterval: (q) => (q.state.data && pendingNotice(q.state.data) !== null ? 60_000 : false),
    });
}

export function useRunPredictions(ws: string) {
    return useMutation({ mutationFn: (train: boolean) => api.post<{ queued: boolean }>(`${base(ws)}/run`, { train }) });
}

export function useCreatePresetSegment(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (preset: Preset) => api.post<{ id: string; name: string }>(`${base(ws)}/segments`, { preset }),
        onSuccess: () => qc.invalidateQueries({ queryKey: ['ws', ws, 'segments'] }),
    });
}

/**
 * Cifras de «qué tan confiable es» de un modelo, en palabras (las arma la pantalla con t()).
 * null si el modelo no tiene validación contra la reserva.
 */
export function reliabilityFacts(run: ModelRun): { key: string; values: Record<string, number> } | null {
    const m = run.metrics;
    if (run.status !== 'completed') return null;
    if (run.key === 'clv' && m.purchases && m.purchases.error_pct !== null) {
        return { key: 'clv', values: { days: m.holdout_days ?? 90, predicted: Math.round(m.purchases.predicted_total), actual: Math.round(m.purchases.actual_total), error: Math.abs(m.purchases.error_pct) } };
    }
    if (run.key === 'churn' && typeof m.auc === 'number') {
        return { key: 'churn', values: { days: m.holdout_days ?? 90, auc: Math.round(m.auc * 100) } };
    }
    if (run.key === 'edno' && typeof m.within_15_days_pct === 'number') {
        return { key: 'edno', values: { days: m.holdout_days ?? 90, within: m.within_15_days_pct, median: m.median_error_days ?? 0, precision: m.precision_pct ?? 0 } };
    }
    return null;
}

/** Las tres de arriba: las que dicen quién vuelve, quién se va y cuánto vale. */
export const MAIN_MODELS: ModelKey[] = ['edno', 'churn', 'clv'];

/** El aviso de arriba (R12): importando la historia o calculando después de importar; null si no hace falta. */
export function pendingNotice(data: PredictionsOverview): 'importing' | 'soon' | null {
    if (data.schedule?.importing) return 'importing';
    return data.models.some((m) => MAIN_MODELS.includes(m.key) && m.ready?.when === 'soon') ? 'soon' : null;
}

/**
 * Cuándo estará lista, en palabras: la clave del texto y sus valores (la fecha de `at` la formatea la pantalla con la
 * zona del negocio). null si ya está o si lo mejor es mostrar el motivo que dejó la corrida.
 */
export function readinessText(ready: Readiness | null | undefined): { key: string; values: Record<string, number | string> } | null {
    if (!ready) return null;
    switch (ready.when) {
        case 'after_import':
            return { key: 'predictions.ready.afterImport', values: {} };
        case 'soon':
            return { key: 'predictions.ready.soon', values: {} };
        case 'service':
            return { key: 'predictions.needsServiceHelp', values: {} };
        case 'at':
            return ready.at ? { key: 'predictions.ready.at', values: { date: ready.at } } : null;
        case 'more_data':
            if (ready.need_months !== undefined && ready.need !== undefined) {
                return { key: 'predictions.ready.moreDataMonths', values: { need: ready.need, have: ready.have ?? 0, needMonths: ready.need_months, haveMonths: ready.have_months ?? 0 } };
            }
            if (ready.need !== undefined) {
                return { key: 'predictions.ready.moreData', values: { need: ready.need, have: ready.have ?? 0, missing: Math.max(0, ready.need - (ready.have ?? 0)) } };
            }
            return null;
    }
}

/**
 * Qué ofrecer con la estrategia de una predicción: prenderla con un clic, prepararla en su pantalla (le falta algo),
 * verla (ya está prendida o quien mira no puede cambiarla) o nada.
 */
export function strategyAction(strategy: PredictionStrategy | undefined, canManage: boolean): 'activate' | 'setup' | 'view' | null {
    if (!strategy) return null;
    if (strategy.on || !canManage) return 'view';
    return strategy.status === 'needs_setup' ? 'setup' : 'activate';
}
