import type { AgencyClient, AgencyKit, CopyableStrategy, KitBusiness, StrategyCopyResult } from './api';

/*
 * Lógica pura de «Copiar esta estrategia a…» y de los kits de la agencia (0.31.0, A3), con pruebas en kits.test.ts.
 * Las reglas de verdad están en el hub (PortableStrategy y AgencyKits): aquí solo lo que la pantalla necesita para
 * no ofrecer lo que el hub va a rechazar.
 */

/** Igual que `AgencyKits::MAX_STRATEGIES`. */
export const MAX_KIT_STRATEGIES = 12;
export const KIT_BUSINESS: KitBusiness[] = ['store', 'services', 'both'];

type Client = Pick<AgencyClient, 'id' | 'name' | 'account'>;

/** Los clientes a los que se puede copiar desde `source`: de la misma agencia y sin el de origen. */
export function copyTargets<T extends Client>(clients: T[], source: string): T[] {
    const account = clients.find((c) => c.id === source)?.account?.id;
    if (source === '' || account === undefined) {
        return [];
    }
    return clients.filter((c) => c.id !== source && c.account?.id === account);
}

/** Los kits que sirven para una agencia: solo los suyos. */
export function kitsForAccount(kits: AgencyKit[], accountId: string): AgencyKit[] {
    return kits.filter((k) => k.account_id === accountId);
}

/** Agrega o quita un elemento sin repetirlo. */
export function toggle(list: string[], id: string): string[] {
    return list.includes(id) ? list.filter((x) => x !== id) : [...list, id];
}

/**
 * Para qué negocio parece el kit según sus estrategias: si todas son de tienda, `store`; si todas de servicios,
 * `services`; si no, `both`. La persona lo puede cambiar.
 */
export function suggestBusiness(strategies: Pick<CopyableStrategy, 'audience'>[]): KitBusiness {
    const kinds = new Set(strategies.map((s) => s.audience).filter((a) => a !== 'both'));
    if (kinds.size === 1) {
        return [...kinds][0] as KitBusiness;
    }
    return 'both';
}

export type KitProblem = 'source' | 'name' | 'empty' | 'too_many';

/** Por qué todavía no se puede guardar el kit (null si ya se puede). Mismas reglas que `POST agency/kits`. */
export function kitProblem(form: { source: string; name: string; agent: boolean; strategies: string[] }): KitProblem | null {
    if (form.source === '') {
        return 'source';
    }
    if (form.name.trim().length < 2) {
        return 'name';
    }
    if (!form.agent && form.strategies.length === 0) {
        return 'empty';
    }
    if (form.strategies.length > MAX_KIT_STRATEGIES) {
        return 'too_many';
    }
    return null;
}

/** Cuántos clientes la recibieron y en cuántos no se pudo. */
export function copyCounts(results: Pick<StrategyCopyResult, 'ok'>[]): { ok: number; failed: number } {
    const ok = results.filter((r) => r.ok).length;
    return { ok, failed: results.length - ok };
}

/** Lo que lleva un kit en piezas para la tarjeta: el agente (si va) y cada estrategia. */
export function kitParts(kit: Pick<AgencyKit, 'agent' | 'strategies'>): { agent: boolean; strategies: number } {
    return { agent: kit.agent, strategies: kit.strategies.length };
}

/** Las piezas de una estrategia en una línea: «Bienvenida · Popup de bienvenida». */
export function piecesLine(strategy: Pick<CopyableStrategy, 'pieces'>): string {
    return strategy.pieces.map((p) => p.name).join(' · ');
}
