import { BOARD_COLORS } from '@/features/boards/logic';
import type { BoardColor } from '@/features/boards/types';
import type { OutcomesBody } from './api';
import type { CloseMode, OutcomeSettings } from './types';

/*
 * El borrador de los ajustes «Al cerrar un chat» (0.88.0, docs/diseno/equipo-en-orden.md §4). Las reglas (nombres repetidos, cuántos caben)
 * las tiene el hub (`CloseOutcomes::normalize`); aquí solo se arma lo que se manda. Con pruebas en `settings.ui.test.tsx`.
 */

export interface DraftRow {
    uid: string;
    /** null: nuevo, todavía sin clave. */
    key: string | null;
    name: string;
    color: BoardColor;
    archived: boolean;
    factoryName: string | null;
    /** Algún chat terminó así: al quitarlo se archiva y sus cifras quedan. */
    used: boolean;
}

export interface OutcomesDraft {
    mode: CloseMode;
    rows: DraftRow[];
}

export function draftOf(saved: OutcomeSettings): OutcomesDraft {
    return { mode: saved.mode, rows: saved.outcomes.map((o) => ({ uid: o.key, key: o.key, name: o.name, color: o.color, archived: o.archived, factoryName: o.factory_name, used: o.used })) };
}

/** Los que se ofrecen, en su orden, y después los archivados: así los manda y así vuelven los errores (`outcomes.2.name`). */
export function orderedRows(draft: OutcomesDraft): DraftRow[] {
    return [...draft.rows.filter((r) => !r.archived), ...draft.rows.filter((r) => r.archived)];
}

export function bodyOf(draft: OutcomesDraft): OutcomesBody {
    return { mode: draft.mode, outcomes: orderedRows(draft).map(({ key, name, color, archived }) => ({ ...(key === null ? {} : { key }), name, color, archived })) };
}

export function draftChanged(draft: OutcomesDraft, saved: OutcomeSettings): boolean {
    return JSON.stringify(bodyOf(draft)) !== JSON.stringify(bodyOf(draftOf(saved)));
}

export function addRow(draft: OutcomesDraft, uid: string): OutcomesDraft {
    const used = new Set(draft.rows.filter((r) => !r.archived).map((r) => r.color));
    const color = BOARD_COLORS.find((c) => !used.has(c)) ?? 'gray';
    return { ...draft, rows: [...orderedRows(draft).filter((r) => !r.archived), { uid, key: null, name: '', color, archived: false, factoryName: null, used: false }, ...draft.rows.filter((r) => r.archived)] };
}

export function patchRow(draft: OutcomesDraft, uid: string, patch: Partial<Pick<DraftRow, 'name' | 'color'>>): OutcomesDraft {
    return { ...draft, rows: draft.rows.map((r) => (r.uid === uid ? { ...r, ...patch } : r)) };
}

/** Sube (-1) o baja (+1) uno de los que se ofrecen; en los bordes no hace nada. */
export function moveRow(draft: OutcomesDraft, uid: string, step: -1 | 1): OutcomesDraft {
    const active = draft.rows.filter((r) => !r.archived);
    const from = active.findIndex((r) => r.uid === uid);
    const [row, other] = [active[from], active[from + step]];
    if (!row || !other) return draft;
    active[from] = other;
    active[from + step] = row;
    return { ...draft, rows: [...active, ...draft.rows.filter((r) => r.archived)] };
}

/** ¿Al quitarlo queda en «Archivados»? Los de fábrica y los que ya se usaron; uno propio que nadie usó se va. */
export const isKept = (row: DraftRow): boolean => row.factoryName !== null || row.used;

export function removeRow(draft: OutcomesDraft, uid: string): OutcomesDraft {
    return { ...draft, rows: draft.rows.flatMap((r) => (r.uid !== uid ? [r] : isKept(r) ? [{ ...r, archived: true }] : [])) };
}

/** «Volver a usar»: queda de último entre los que se ofrecen. */
export function restoreRow(draft: OutcomesDraft, uid: string): OutcomesDraft {
    const row = draft.rows.find((r) => r.uid === uid);
    if (!row) return draft;
    const rest = { ...draft, rows: draft.rows.filter((r) => r.uid !== uid) };
    return { ...draft, rows: [...rest.rows.filter((r) => !r.archived), { ...row, archived: false }, ...rest.rows.filter((r) => r.archived)] };
}
