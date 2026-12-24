import { isApiError } from '@/lib/api';
import type { ListFilters } from '../api';
import type { InboxChannel } from '../types';
import { NO_RESULT } from './closedFilter';
import type { CloseSettings, Outcome, OutcomeStats } from './types';

/*
 * Cerrar un chat con un resultado (0.88.0, docs/diseno/equipo-en-orden.md §4). Lógica pura, con pruebas en `outcomes.test.ts`.
 */

/** «Cerrar sin resultado» entre los demás: no es la clave de ninguno (el hub las hace con letras y números). */
export const NO_OUTCOME = '-';

/** El hub no lo cerró porque falta decir cómo terminó, o el que se eligió ya no está en la lista. */
export function lacksOutcome(error: unknown): boolean {
    return isApiError(error) && error.status === 422 && error.fieldErrors.outcome !== undefined;
}

/** Uno de la lista del negocio por su clave, también si ya lo archivó. */
export function outcomeOf(close: CloseSettings | undefined, key: string | null | undefined): Outcome | null {
    if (!close || !key) return null;
    return [...close.outcomes, ...close.archived].find((o) => o.key === key) ?? null;
}

export type StatsBy = 'all' | 'people' | 'channels';

export interface OutcomeBar {
    /** La clave, o null los que se cerraron sin decir cómo terminaron. */
    outcome: string | null;
    chats: number;
    /** De 0 a 1, de los de su fila. */
    share: number;
}

export interface OutcomeStatRow {
    /** `''` en «Todos», `ai`, `system` o `usr_…` por persona, o el canal. */
    id: string;
    chats: number;
    bars: OutcomeBar[];
}

/**
 * Las filas de «Cómo terminaron los chats»: todos juntos, por quién los cerró o por canal. Cada barra va en el orden de la lista del
 * negocio, con los que no tienen resultado al final, y solo las que tienen algún chat. Suman lo mismo que `total`.
 */
export function statRows(stats: OutcomeStats, by: StatsBy): OutcomeStatRow[] {
    const order: (string | null)[] = [...stats.outcomes.map((o) => o.key), null];
    const ids = by === 'all' ? [''] : by === 'people' ? stats.people.map((p) => p.id) : stats.channels;
    return ids.map((id) => {
        const cells = stats.cells.filter((c) => by === 'all' || (by === 'people' ? c.by : c.channel) === id);
        const chats = cells.reduce((n, c) => n + c.chats, 0);
        const bars = order
            .map((outcome) => ({ outcome, chats: cells.filter((c) => c.outcome === outcome).reduce((n, c) => n + c.chats, 0) }))
            .filter((b) => b.chats > 0)
            .map((b) => ({ ...b, share: b.chats / chats }));
        return { id, chats, bars };
    });
}

/** Los filtros de la lista que abren los chats de una cifra: por resultado, por la fila (quién los cerró o el canal) y por días. */
export function statFilters(stats: OutcomeStats, by: StatsBy, id: string, outcome?: string | null): Partial<ListFilters> {
    const person = by === 'people' ? stats.people.find((p) => p.id === id) : undefined;
    return {
        // «Todas», y al quitar los filtros vuelve a las abiertas (`widened`).
        status: 'all',
        widened: true,
        ...(outcome === undefined ? {} : outcome === null ? { outcome: NO_RESULT } : { outcome, outcomeName: stats.outcomes.find((o) => o.key === outcome)?.name }),
        ...(by === 'people' ? { closed_by: id, ...(person?.name ? { closedByName: person.name } : {}) } : {}),
        ...(by === 'channels' ? { channel: id as InboxChannel } : {}),
        closed_from: stats.from,
        closed_to: stats.to,
    };
}
