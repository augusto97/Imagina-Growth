import { recall, remember } from '@/lib/tabMemory';
import type { SheetDraft, SheetUse, WizardStep } from './types';

/*
 * Una acción de hojas a medias (0.90.0): quien va a conectar Google Sheets, recarga o se sale sin querer la encuentra como la dejó, en esa misma
 * pestaña. Las de otra app no se recuerdan: llevan claves, y una clave no se guarda en el navegador.
 */
export interface PendingSheet {
    draft: SheetDraft;
    step: WizardStep;
    /** La que se estaba cambiando; `null`, una nueva. */
    action: string | null;
}

const place = (ws: string) => `agent.sheet-action:${ws}`;

const isObject = (value: unknown): value is Record<string, unknown> => typeof value === 'object' && value !== null && !Array.isArray(value);

export function recallSheet(ws: string): PendingSheet | null {
    const kept = recall(place(ws));
    if (!isObject(kept) || !isObject(kept.draft)) return null;
    const { draft } = kept;
    // De otra versión: como si no hubiera nada.
    const whole = (draft.type === 'sheet_lookup' || draft.type === 'sheet_append') && Array.isArray(draft.said) && Array.isArray(draft.filled) && [draft.name, draft.when, draft.confirm, draft.done].every((x) => typeof x === 'string');
    if (!whole) return null;
    return { draft: draft as unknown as SheetDraft, step: kept.step === 1 || kept.step === 2 ? kept.step : 0, action: typeof kept.action === 'string' ? kept.action : null };
}

export const rememberSheet = (ws: string, pending: PendingSheet): void => remember(place(ws), pending);

export const forgetSheet = (ws: string): void => remember(place(ws), null);

/** Lo que quedó a medias de esa misma acción. Abrir otra no lo trae ni lo borra. */
export function recallSame(ws: string, type: SheetUse, action: string | null): PendingSheet | null {
    const kept = recallSheet(ws);
    return kept?.draft.type === type && kept.action === action ? kept : null;
}
