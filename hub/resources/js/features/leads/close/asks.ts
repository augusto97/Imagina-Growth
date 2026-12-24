import { addDays, localDate } from '@/features/agenda/model';
import { isApiError } from '@/lib/api';
import type { AskField, Asks, StageAsk, StageFill } from './types';

/* Lógica pura de los datos que pide cada etapa (0.92.0, probada en asks.test.ts). */

/** Lo que falta para llegar a la etapa, si el servidor lo pidió (422 con `asks`). */
export function asksFrom(e: unknown): Asks | null {
    if (!isApiError(e)) return null;
    const asks = (e.body as { asks?: Asks } | null | undefined)?.asks;
    return asks && Array.isArray(asks.fields) && asks.fields.length > 0 ? asks : null;
}

/** Lo que se está escribiendo: un texto por dato. El próximo paso lleva además su día en `next_step_at`. */
export type AskDraft = Record<string, string>;

const STEP_AT = 'next_step_at';

function textOf(field: AskField): string {
    if (field.value === null) return '';
    if (typeof field.value === 'boolean') return field.value ? 'yes' : 'no';
    return field.type === 'money' ? String(Number(field.value)) : String(field.value);
}

/** El formulario con lo que ya se sabe. El próximo paso propone mañana si nadie dijo cuándo. Lo que ya se había escrito manda. */
export function askDraft(fields: AskField[], tz: string, written: AskDraft = {}, now: Date = new Date()): AskDraft {
    const out: AskDraft = {};
    for (const f of fields) {
        out[f.key] = textOf(f);
        if (f.type === 'step') out[STEP_AT] = f.at !== null ? localDate(f.at, tz) : addDays(localDate(now.toISOString(), tz), 1);
    }
    return { ...out, ...written };
}

/** El primero que hay que escribir: uno obligatorio en blanco, o cualquiera en blanco. null si ya está todo. */
export function firstBlank(fields: AskField[], draft: AskDraft): string | null {
    const blank = fields.filter((f) => (draft[f.key] ?? '').trim() === '');
    return (blank.find((f) => f.must) ?? blank[0])?.key ?? null;
}

/** Los obligatorios que siguen en blanco. */
export function blankMusts(fields: AskField[], draft: AskDraft): string[] {
    return fields.filter((f) => f.must && (draft[f.key] ?? '').trim() === '').map((f) => f.key);
}

/**
 * Lo que se manda (`fill`). Un dato en blanco también va: quien lo borró dice que lo que se había leído no era. En `offered`, los que se confirman tal
 * como salieron: si otra persona ya escribió ese dato mientras tanto, manda lo suyo.
 */
export function fillOf(fields: AskField[], draft: AskDraft, before: AskDraft = {}): StageFill {
    const fill: StageFill = {};
    const custom: Record<string, string | boolean | null> = {};
    for (const f of fields) {
        const text = (draft[f.key] ?? '').trim();
        const own = customKey(f.key);
        if (own !== null) {
            custom[own] = text === '' ? null : f.type === 'bool' ? text === 'yes' : text;
        } else if (f.type === 'step') {
            fill[f.key] = text === '' ? null : text;
            if (text !== '') fill[STEP_AT] = draft[STEP_AT] || null;
        } else {
            fill[f.key] = text === '' ? null : text;
        }
    }
    const offered = fields.filter((f) => (before[f.key] ?? '').trim() !== '' && !changed(f, draft, before)).map((f) => f.key);
    return { ...fill, ...(Object.keys(custom).length > 0 ? { custom } : {}), ...(offered.length > 0 ? { offered } : {}) };
}

/** ¿La persona cambió este dato frente a como le salió? */
export function changed(field: AskField, draft: AskDraft, before: AskDraft): boolean {
    const keys = field.type === 'step' ? [field.key, STEP_AT] : [field.key];
    return keys.some((k) => (draft[k] ?? '') !== (before[k] ?? ''));
}

/** La clave de un campo propio («custom.<clave>»), o null si es de la app. */
export function customKey(field: string): string | null {
    return field.startsWith('custom.') ? field.slice('custom.'.length) : null;
}

/** Los campos que puede señalar el servidor al guardar. */
export function askErrorKeys(fields: AskField[]): string[] {
    return fields.flatMap((f) => [`fill.${f.key}`, ...(f.type === 'step' ? [`fill.${STEP_AT}`] : [])]);
}

/** Los tres estados de un dato en los ajustes: no se pide, si se sabe u obligatorio. */
export type AskState = 'off' | 'maybe' | 'must';

export function askState(asks: StageAsk[], field: string): AskState {
    const ask = asks.find((a) => a.field === field);
    return ask === undefined ? 'off' : ask.must ? 'must' : 'maybe';
}

/** Cambia un dato y conserva el orden de la lista de campos. */
export function withAsk(asks: StageAsk[], field: string, state: AskState, order: string[]): StageAsk[] {
    const next = state === 'off' ? asks.filter((a) => a.field !== field) : [...asks.filter((a) => a.field !== field), { field, must: state === 'must' }];
    return next.sort((a, b) => order.indexOf(a.field) - order.indexOf(b.field));
}

/** «Valor, Ciudad y Presupuesto». */
export function listOf(items: string[], locale: string): string {
    return new Intl.ListFormat(locale, { type: 'conjunction' }).format(items);
}
