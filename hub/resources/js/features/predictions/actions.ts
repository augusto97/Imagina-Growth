import { strategyAction, type PredictionStrategy, type PredictionsOverview, type Preset } from './api';

/*
 * Qué se puede hacer con cada predicción (0.84.0): escribirles hoy uno por uno, dejar prendida la estrategia que la usa sola
 * o juntarlos en un grupo para una campaña. Cada cosa sale una sola vez en la pantalla; antes la misma estrategia se ofrecía
 * hasta tres veces con botones largos.
 */

/** Las listas de «Hoy» de la tienda a las que lleva «Escríbeles uno por uno» (`STORE_LISTS` de `features/today/store.ts`). */
export type WriteList = 'vip_risk' | 'next_purchase';

export type ActionItem =
    | { kind: 'write'; list: WriteList }
    | { kind: 'strategy'; strategy: PredictionStrategy }
    | { kind: 'group'; preset: Preset; ready: boolean; segment: string | null };

export interface PredictionActions {
    risk: ActionItem[];
    soon: ActionItem[];
    more: ActionItem[];
}

export function predictionActions(
    data: Pick<PredictionsOverview, 'strategies' | 'presets' | 'at_risk' | 'distributions'>,
    can: { manage: boolean; write: boolean },
): PredictionActions {
    const seen = new Set<string>();
    const strategy = (found: PredictionStrategy | undefined): ActionItem[] => {
        if (!found || seen.has(found.key) || strategyAction(found, can.manage) === null) return [];
        seen.add(found.key);
        return [{ kind: 'strategy', strategy: found }];
    };
    // Quien no puede crear grupos solo ve los que ya existen: un botón apagado en cada fila no le sirve.
    const group = (preset: Preset): ActionItem[] => {
        const state = data.presets?.[preset];
        return state === undefined || (state.segment === null && !can.manage) ? [] : [{ kind: 'group', preset, ready: state.ready, segment: state.segment }];
    };
    const write = (list: WriteList, someone: boolean): ActionItem[] => (can.write && someone ? [{ kind: 'write', list }] : []);
    const by = data.strategies ?? {};
    return {
        risk: [...write('vip_risk', (data.at_risk?.count ?? 0) > 0), ...strategy(by.high_value_at_risk ?? by.churn), ...group('high_value_at_risk')],
        soon: [...write('next_purchase', data.distributions.next_order.overdue > 0), ...strategy(by.buying_soon ?? by.edno), ...group('buying_soon')],
        more: [...strategy(by.next_product), ...group('disengaged')],
    };
}
