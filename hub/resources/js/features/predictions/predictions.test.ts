import { describe, expect, it } from 'vitest';
import texts from '@/locales/es-CO/predictions.json';
import { type ActionItem, predictionActions } from './actions';
import { daysSince, hasModelCharts, MAIN_MODELS, MODEL_KEYS, type ModelRun, nothingYet, type PredictionStrategy, PRESETS, reliabilityFacts } from './api';

type Tree = { [key: string]: string | Tree };

function has(tree: Tree, path: string): boolean {
    let node: string | Tree = tree;
    for (const part of path.split('.')) {
        if (typeof node !== 'object' || !(part in node)) return false;
        node = node[part] as string | Tree;
    }
    return typeof node === 'string';
}

const run = (over: Partial<ModelRun>): ModelRun => ({ key: 'clv', status: 'completed', trained_at: null, reason: null, reliability: null, params: null, metrics: {}, ...over });

describe('Predicciones', () => {
    it('tiene textos para cada modelo, estado y atajo de segmento', () => {
        const missing: string[] = [];
        // Las tres principales dicen qué tan confiables son; las demás, qué salió (`done`).
        for (const k of MODEL_KEYS) for (const f of ['title', 'meaning', ...(MAIN_MODELS.includes(k) ? [] : ['done'])]) if (!has(texts, `predictions.models.${k}.${f}`)) missing.push(`${k}.${f}`);
        for (const s of ['completed', 'heuristic', 'insufficient_data', 'failed', 'never']) if (!has(texts, `predictions.status.${s}`)) missing.push(s);
        for (const p of PRESETS) for (const f of ['title', 'help']) if (!has(texts, `predictions.presets.${p}.${f}`)) missing.push(`${p}.${f}`);
        expect(missing).toEqual([]);
    });

    it('arma las cifras de confiabilidad desde la validación con la reserva', () => {
        const clv = run({ metrics: { holdout_days: 90, purchases: { predicted_total: 412.4, actual_total: 398, error_pct: 3.62, mae: 0.4, correlation: 0.6 } } });
        expect(reliabilityFacts(clv)).toEqual({ key: 'clv', values: { days: 90, predicted: 412, actual: 398, error: 3.62 } });
        expect(reliabilityFacts(run({ key: 'churn', metrics: { auc: 0.784, holdout_days: 90 } }))?.values.auc).toBe(78);
        expect(reliabilityFacts(run({ key: 'edno', metrics: { within_15_days_pct: 41.2, median_error_days: 18, precision_pct: 55 } }))?.key).toBe('edno');
        expect(reliabilityFacts(run({ status: 'insufficient_data' }))).toBeNull();
    });

    it('sin ninguna predicción calculada muestra el ejemplo en vez de ceros (0.61.0)', () => {
        const coverage = { contacts: 2000, customers: 1193, with_clv: 0, with_churn: 0, with_next_order: 0, with_affinity: 0 };
        const distributions = { churn: {}, p_alive: [], next_order: { overdue: 0, next_7: 0, next_30: 0, later: 0 }, clv_total: '0' };
        expect(nothingYet({ coverage, distributions })).toBe(true);
        expect(nothingYet({ coverage: { ...coverage, with_churn: 900 }, distributions })).toBe(false);
        expect(nothingYet({ coverage, distributions: { ...distributions, clv_total: '1200.00' } })).toBe(false);
    });

    it('solo muestra las gráficas del modelo cuando hay algo que dibujar (0.61.0)', () => {
        const distributions = { churn: {}, p_alive: [{ from: 0, to: 0.1, n: 0 }], next_order: { overdue: 0, next_7: 0, next_30: 0, later: 0 }, clv_total: '0' };
        // El riesgo estimado por días y el valor futuro sin servicio: nada que dibujar.
        expect(hasModelCharts({ models: [run({ status: 'failed' })], distributions })).toBe(false);
        expect(hasModelCharts({ models: [run({ metrics: { purchases_by_decile: [{ decile: 1, customers: 10, predicted: 10, actual: 9 }] } })], distributions })).toBe(true);
        expect(hasModelCharts({ models: [], distributions: { ...distributions, p_alive: [{ from: 0.9, to: 1, n: 12 }] } })).toBe(true);
    });

    it('cuenta los días desde la última compra', () => {
        expect(daysSince('2026-12-01T12:00:00Z', new Date('2026-12-16T13:00:00Z'))).toBe(15);
        expect(daysSince(null)).toBeNull();
        expect(daysSince('nada')).toBeNull();
    });
});

describe('qué hacer con cada predicción (0.84.0)', () => {
    const strategy = (key: PredictionStrategy['key'], over: Partial<PredictionStrategy> = {}): PredictionStrategy => ({ key, name: key, promise: 'Qué hace.', status: 'available', on: false, ...over });
    const winback = strategy('winback');
    const replenishment = strategy('replenishment');
    const data = {
        // Como llega del hub: la misma estrategia por predicción y por atajo.
        strategies: { churn: winback, high_value_at_risk: winback, edno: replenishment, buying_soon: replenishment, next_product: strategy('cross_sell') },
        presets: { high_value_at_risk: { ready: true, segment: null }, buying_soon: { ready: true, segment: 'sg_1' }, disengaged: { ready: false, segment: null } },
        at_risk: { count: 4, revenue: '100', top: [] },
        distributions: { churn: { high: 4 }, p_alive: [], next_order: { overdue: 3, next_7: 1, next_30: 2, later: 5 }, clv_total: '0' },
    };
    const names = (items: ActionItem[]) => items.map((i) => (i.kind === 'write' ? `write:${i.list}` : i.kind === 'strategy' ? `strategy:${i.strategy.key}` : `group:${i.preset}`));

    it('cada estrategia y cada grupo salen una sola vez, donde sirven', () => {
        const { risk, soon, more } = predictionActions(data, { manage: true, write: true });
        expect(names(risk)).toEqual(['write:vip_risk', 'strategy:winback', 'group:high_value_at_risk']);
        expect(names(soon)).toEqual(['write:next_purchase', 'strategy:replenishment', 'group:buying_soon']);
        expect(names(more)).toEqual(['strategy:cross_sell', 'group:disengaged']);
    });

    it('sin nadie a quien escribirle o sin permiso, no se ofrece la lista', () => {
        const nobody = { ...data, at_risk: { count: 0, revenue: '0', top: [] }, distributions: { ...data.distributions, next_order: { overdue: 0, next_7: 0, next_30: 0, later: 0 } } };
        expect([...predictionActions(nobody, { manage: true, write: true }).risk, ...predictionActions(nobody, { manage: true, write: true }).soon].some((i) => i.kind === 'write')).toBe(false);
        expect(predictionActions(data, { manage: true, write: false }).risk.some((i) => i.kind === 'write')).toBe(false);
    });

    it('quien no puede crear grupos solo ve los que ya existen', () => {
        const { risk, soon, more } = predictionActions(data, { manage: false, write: false });
        expect(names([...risk, ...soon, ...more].filter((i) => i.kind === 'group'))).toEqual(['group:buying_soon']);
    });

    it('una respuesta de una versión anterior, sin estrategias ni grupos, no ofrece nada', () => {
        expect(predictionActions({ distributions: data.distributions }, { manage: true, write: false })).toEqual({ risk: [], soon: [], more: [] });
    });
});
