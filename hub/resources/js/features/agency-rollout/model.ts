import type { TFunction } from 'i18next';
import type { ClientUnit, Rollout, RolloutAction, RolloutClient, RolloutHead, RolloutRow, RowStatus, UnitState } from './types';

/* Qué se le hace a cada cliente antes de llevar una mejora (0.94.0): lo que viene elegido, lo que la persona cambió y lo que sale de ahí. */

/** Lo que se decide de una pieza en un cliente: una de las cuatro o no tocarla esta vez. */
export type Choice = RolloutAction | 'leave';

/** Lo que la persona cambió de lo que venía elegido. */
export type Decisions = Record<string, { on?: boolean; units?: Record<string, Choice> }>;

export interface Chosen {
    id: string;
    unit: string;
    action: RolloutAction;
}

/** En el orden en que piden atención: el del filtro y el de la tabla. */
export const STATES: UnitState[] = ['changed', 'update', 'lookalike', 'missing', 'running', 'draft', 'waiting', 'checking', 'blocked', 'detached', 'current'];

export const canPick = (u: ClientUnit): boolean => u.state === 'update' || u.state === 'changed' || u.state === 'missing';
export const canTake = (c: RolloutClient): boolean => c.units.some(canPick);

/** Lo que viene elegido para una pieza. En un kit, la que ese cliente borró o una que se parece a otra suya espera a que alguien lo diga. */
export function defaultChoice(u: ClientUnit, inKit: boolean): Choice {
    if (u.state === 'update') return 'update';
    if (u.state === 'changed') return 'merge';
    if (u.state !== 'missing') return 'leave';
    return inKit && (u.deleted || u.maybe !== null) ? 'leave' : 'add';
}

/** Las que se pueden elegir. Ponerla al día vale solo donde nadie la cambió; sumar o poner la nueva, donde sí. */
export function choicesFor(u: ClientUnit): Choice[] {
    if (u.state === 'update') return ['update', 'leave'];
    if (u.state === 'changed') return ['merge', 'replace', 'leave'];
    return u.state === 'missing' ? ['add', 'leave'] : [];
}

/** Qué se haría con cada pieza si se le lleva. Lo que eligió la persona vale mientras siga siendo posible (la tabla se vuelve a leer). */
export function planOf(c: RolloutClient, decisions: Decisions): { unit: ClientUnit; choice: Choice }[] {
    return c.units.filter(canPick).map((unit) => {
        const chosen = decisions[c.id]?.units?.[unit.unit];
        return { unit, choice: chosen !== undefined && choicesFor(unit).includes(chosen) ? chosen : defaultChoice(unit, c.units.length > 1) };
    });
}

/** Vienen elegidos quienes ya la tienen y les falta la última. A quien no la tiene se le agrega solo si alguien lo pide. */
export const isOn = (c: RolloutClient, decisions: Decisions): boolean =>
    canTake(c) && (decisions[c.id]?.on ?? (c.state === 'update' || c.state === 'changed')) && planOf(c, decisions).some((p) => p.choice !== 'leave');

export function toggle(decisions: Decisions, c: RolloutClient, on: boolean): Decisions {
    const now = decisions[c.id] ?? {};
    // Marcarlo cuando todo lo suyo estaba en «no tocarla» vuelve a lo que venía elegido.
    const units = on && planOf(c, decisions).every((p) => p.choice === 'leave') ? Object.fromEntries(c.units.filter(canPick).map((u) => [u.unit, defaultChoice(u, false)])) : now.units;
    return { ...decisions, [c.id]: { on, ...(units ? { units } : {}) } };
}

/** Lo que se eligió en la ficha de un cliente. Si no queda nada por llevarle, sale de la lista. */
export function decide(decisions: Decisions, c: RolloutClient, choices: Record<string, Choice>): Decisions {
    const next: Decisions = { ...decisions, [c.id]: { on: true, units: { ...decisions[c.id]?.units, ...choices } } };
    return planOf(c, next).some((p) => p.choice !== 'leave') ? next : { ...next, [c.id]: { ...next[c.id], on: false } };
}

export function picksOf(clients: RolloutClient[], decisions: Decisions): Chosen[] {
    return clients
        .filter((c) => isOn(c, decisions))
        .flatMap((c) => planOf(c, decisions).flatMap((p) => (p.choice === 'leave' ? [] : [{ id: c.id, unit: p.unit.unit, action: p.choice }])));
}

const WEIGHT: RolloutAction[] = ['replace', 'merge', 'update', 'add'];

/** En cuántos clientes pasa cada cosa. Uno con varias piezas cuenta una vez, por la que más lo cambia. */
export function tally(picks: Chosen[]): { clients: number; by: Record<RolloutAction, number> } {
    const strongest = new Map<string, RolloutAction>();
    for (const p of picks) {
        const was = strongest.get(p.id);
        if (was === undefined || WEIGHT.indexOf(p.action) < WEIGHT.indexOf(was)) strongest.set(p.id, p.action);
    }
    const by: Record<RolloutAction, number> = { update: 0, merge: 0, replace: 0, add: 0 };
    for (const action of strongest.values()) by[action] += 1;
    return { clients: strongest.size, by };
}

/** Los elegidos que se publicarían de una vez: donde nadie cambió nada. */
export const publishableNow = (picks: Chosen[]): number => new Set(picks.filter((p) => p.action === 'update').map((p) => p.id)).size;

export interface GroupInUse {
    id: string;
    name: string;
    unit: string;
    uses: string;
}

/** De esos, los que tienen un grupo que otras cosas usan: publicarlo les cambia a quién le llegan. */
export function inUse(clients: RolloutClient[], picks: Chosen[]): GroupInUse[] {
    const updated = new Set(picks.filter((p) => p.action === 'update').map((p) => `${p.id}|${p.unit}`));
    return clients.flatMap((c) => c.units.flatMap((u) => (u.uses !== null && updated.has(`${c.id}|${u.unit}`) ? [{ id: c.id, name: c.name, unit: u.unit, uses: u.uses }] : [])));
}

/** Los que la cambiaron y van en el envío: los que se miran uno por uno. */
export const toReview = (clients: RolloutClient[]): RolloutClient[] => clients.filter((c) => c.units.some((u) => u.state === 'changed'));

/** Las copias de antes que son iguales a la plantilla. */
export const lookalikes = (clients: RolloutClient[]): { id: string; name: string; unit: string; piece: string; pieceName: string; version: number | null }[] =>
    clients.flatMap((c) => c.units.flatMap((u) => (u.state === 'lookalike' && u.maybe !== null ? [{ id: c.id, name: c.name, unit: u.unit, piece: u.maybe.id, pieceName: u.maybe.name || u.name, version: u.version }] : [])));

/** Con más clientes que estos hace falta buscar. */
export const MANY = 8;

export type StateFilter = UnitState | 'all';

/** Cuántos hay de cada uno, en su orden y sin los vacíos. */
export function stateCounts(clients: RolloutClient[]): { state: UnitState; count: number }[] {
    return STATES.map((state) => ({ state, count: clients.filter((c) => c.state === state).length })).filter((s) => s.count > 0);
}

const plain = (s: string): string => s.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();

export function shown(clients: RolloutClient[], filter: StateFilter, search: string): RolloutClient[] {
    const q = plain(search.trim());
    return clients
        .filter((c) => (filter === 'all' || c.state === filter) && (q === '' || plain(c.name).includes(q)))
        .sort((a, b) => STATES.indexOf(a.state) - STATES.indexOf(b.state) || a.name.localeCompare(b.name));
}

export type Tone = 'success' | 'warning' | 'destructive' | 'info' | 'secondary' | 'outline';

export const STATE_TONE: Record<UnitState, Tone> = {
    changed: 'warning',
    update: 'info',
    lookalike: 'info',
    missing: 'outline',
    running: 'secondary',
    draft: 'info',
    waiting: 'info',
    checking: 'secondary',
    blocked: 'secondary',
    detached: 'outline',
    current: 'success',
};

export const ROW_TONE: Record<RolloutRow['status'], Tone> = { pending: 'secondary', draft: 'info', waiting: 'info', live: 'success', failed: 'destructive', skipped: 'outline', undone: 'outline' };

/** Cuánto va: los clientes que ya no están en la cola. */
export const progress = (r: { counts: Rollout['counts'] }): number => (r.counts.total === 0 ? 1 : (r.counts.total - r.counts.doing) / r.counts.total);

/** Un cliente que pide que alguien lo mire: falló, no se pudo publicar o hay que decir si se deshace. */
export const urgent = (c: Rollout['clients'][number]): boolean => c.pieces.some((p) => p.doing === null && (p.status === 'failed' || p.error !== null || p.ask !== null));

/** Lo que falta se hace en la cuenta del cliente: completar algo suyo, prenderla o publicar lo que dejó a medias. */
export const elsewhere = (p: RolloutRow): boolean => p.doing === null && !['skipped', 'undone'].includes(p.status) && (p.status === 'draft' || p.error !== null || p.ask !== null || p.notes.length > 0);

/** En cuántos clientes se puede deshacer sin preguntar. Donde ya se preguntó, se decide uno por uno. */
export const undoable = (r: Pick<Rollout, 'clients'>): number => r.clients.filter((c) => c.pieces.some((p) => p.can_undo && p.ask === null)).length;

const COUNTED: Exclude<RowStatus, 'pending'>[] = ['live', 'draft', 'waiting', 'failed', 'skipped', 'undone'];

/** En qué quedó: «5 publicadas · 2 por publicar · 1 falló». */
export function countsText(t: TFunction, r: Pick<RolloutHead, 'counts'>): string {
    return COUNTED.flatMap((status) => {
        const count = r.counts[status] ?? 0;
        return count > 0 ? [t(`agencyRollout.counts.${status}`, { count })] : [];
    }).join(' · ');
}

/** El envío que se muestra al entrar: el que corre, o el último si dejó algo pendiente. */
export function pending(rollouts: RolloutHead[]): RolloutHead | undefined {
    return rollouts.find((r) => r.busy) ?? rollouts.slice(0, 1).find((r) => (r.counts.failed ?? 0) + (r.counts.draft ?? 0) + (r.counts.waiting ?? 0) > 0);
}
