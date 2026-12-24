import type { LostGroups, LostHint, LostReasonList } from './types';

/* Por qué se pierde una venta (0.92.0): lo que se elige y lo que se manda (probado en lost.test.tsx). */

/** El motivo de la lista y el detalle que se escribe debajo. Con la lista apagada, solo el texto. */
export interface LostAnswer {
    key: string | null;
    detail: string;
}

export const DETAIL_MAX = 120;

/** El motivo que ya viene marcado: el que se leyó en la conversación, si la lista lo tiene. */
export function lostStart(hint: LostHint | null | undefined): LostAnswer {
    return { key: hint?.key ?? null, detail: '' };
}

/** Lo que se manda. Con la lista apagada va solo el texto, como siempre. */
export function lostBody(answer: LostAnswer, list: Pick<LostReasonList, 'on'> | undefined): { lost_reason: string | null; lost_reason_key?: string | null } {
    const lost_reason = answer.detail.trim() || null;
    return list?.on ? { lost_reason_key: answer.key, lost_reason } : { lost_reason };
}

/** Los motivos que se pueden elegir; uno que se quitó solo sale si es el que ya tiene. */
export function pickable(list: LostReasonList | undefined, current: string | null = null) {
    return (list?.reasons ?? []).filter((r) => !r.off || r.key === current);
}

/** El motivo y su detalle en una línea («Es caro: pidió descuento»), o null si no se anotó ninguno. */
export function lostLine(lead: { lost_label?: string | null; lost_reason?: string | null }): string | null {
    return [lead.lost_label, lead.lost_reason].filter(Boolean).join(': ') || null;
}

/** De un periodo al anterior: cuántos más o menos. Null si antes no se perdió ninguno: no hay con qué comparar. */
export function lostChange(now: number, before: number, comparable: boolean): { key: 'more' | 'less' | 'same'; count: number } | null {
    if (!comparable) return null;
    const diff = now - before;
    return { key: diff > 0 ? 'more' : diff < 0 ? 'less' : 'same', count: Math.abs(diff) };
}

/** A qué motivo va cada texto: lo propuesto, hasta que alguien lo cambia. Vacío es «Dejarlo como está». */
export type LostTargets = Record<string, string>;

export function lostTargets(groups: LostGroups): LostTargets {
    return Object.fromEntries(groups.groups.flatMap((g) => g.texts.map((x) => [x.text, g.key])));
}

/** Lo que se manda al aceptar: cada motivo con sus textos. */
export function lostAccepted(groups: LostGroups, to: LostTargets): { groups: { key: string; texts: string[] }[]; count: number } {
    const out = new Map<string, string[]>();
    let count = 0;
    for (const x of [...groups.groups.flatMap((g) => g.texts), ...groups.rest]) {
        const key = to[x.text] ?? '';
        if (key === '') continue;
        out.set(key, [...(out.get(key) ?? []), x.text]);
        count += x.count;
    }
    return { groups: [...out].map(([key, texts]) => ({ key, texts })), count };
}
