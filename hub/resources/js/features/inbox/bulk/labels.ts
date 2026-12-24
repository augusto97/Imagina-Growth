import type { ConversationSummary } from '../types';

/*
 * Etiquetar varios chats (0.88.0): cada etiqueta la tienen todos, algunos o ninguno, y se cambian varias antes de guardar. Lógica pura, con
 * pruebas en `labels.test.ts`.
 */

export type LabelChange = 'add' | 'remove';

/** Cuántos de los elegidos tienen cada etiqueta, en el orden en que salen. */
export function labelCounts(chosen: readonly Pick<ConversationSummary, 'labels'>[]): Map<string, number> {
    const counts = new Map<string, number>();
    for (const c of chosen) for (const label of c.labels) counts.set(label, (counts.get(label) ?? 0) + 1);
    return counts;
}

/** Cómo se ve la casilla: lo que ya hay y lo que se va a guardar. */
export function labelState(count: number, total: number, change: LabelChange | undefined): boolean | 'mixed' {
    if (change !== undefined) return change === 'add';
    return count === 0 ? false : count >= total ? true : 'mixed';
}

/** Un toque: la que tienen algunos se le pone a todos, después se les quita a todos y al tercero queda como estaba. */
export function nextChange(count: number, total: number, change: LabelChange | undefined): LabelChange | undefined {
    if (count === 0) return change === undefined ? 'add' : undefined;
    if (count >= total) return change === undefined ? 'remove' : undefined;
    return change === undefined ? 'add' : change === 'add' ? 'remove' : undefined;
}

export function labelsBody(changes: ReadonlyMap<string, LabelChange>): { labels_add: string[]; labels_remove: string[] } {
    const of = (kind: LabelChange) => [...changes].filter(([, change]) => change === kind).map(([label]) => label);
    return { labels_add: of('add'), labels_remove: of('remove') };
}
