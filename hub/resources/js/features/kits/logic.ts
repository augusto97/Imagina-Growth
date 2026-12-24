import type { BusinessType, Vertical } from '@/features/strategies/types';
import type { KitApplyInput, KitBlank, KitOption, KitPart, KitPartKey } from './types';

/* Lógica pura de «Negocio listo por oficio» (0.89.0), probada con Vitest. */

/** El que más se parece primero; si dos se parecen igual, antes el de lo que hace que el de lo que además vende. */
const closest = (a: KitOption, b: KitOption) => b.score - a.score || Number(a.vertical === 'store') - Number(b.vertical === 'store');

/** Los oficios de ese tipo de negocio, el que más se le parece primero. El tipo se elige en la misma pantalla: no se vuelve a preguntar. */
export function kitsFor(kits: readonly KitOption[], type: BusinessType, vertical: Vertical | null): KitOption[] {
    const fits = (kit: KitOption) => (type === 'store' ? kit.vertical === 'store' : kit.vertical === vertical || (type === 'both' && kit.vertical === 'store'));
    return kits.filter(fits).sort(closest);
}

/** El que más se parece, si se parece en algo y es uno solo: entre dos iguales escoge la persona. */
export function suggestedKit(kits: readonly KitOption[]): string | null {
    const [best, next] = [...kits].sort(closest);
    return best !== undefined && best.score > 0 && (next === undefined || closest(best, next) < 0) ? best.key : null;
}

export interface PartCount {
    total: number;
    /** Se agregan. */
    adds: number;
    /** Se ponen al día con un dato nuevo. */
    updates: number;
    /** Ya las tiene. */
    has: number;
    /** Esperan un dato. */
    waiting: number;
    /** Las responde el dueño. */
    asks: number;
    /** Ya lo esperan en «Por revisar». */
    asked: number;
    /** No caben, no aplican o alguien las quitó. */
    out: number;
}

export function countPart(part: KitPart): PartCount {
    const n = (...states: string[]) => part.items.filter((i) => states.includes(i.state)).length;
    return { total: part.items.length, adds: n('new'), updates: n('update'), has: n('have'), waiting: n('waiting'), asks: n('ask'), asked: n('asked'), out: n('gone', 'skip', 'full') };
}

/** Una parte se elige (`choose`), ya está completa (`done`), el plan no la trae (`blocked`) o no hay nada para este negocio (`none`). */
export function partMode(part: KitPart): 'choose' | 'done' | 'blocked' | 'none' {
    if (part.blocked !== null) return 'blocked';
    const c = countPart(part);
    if (c.adds + c.updates + c.asks + c.waiting > 0) return 'choose';
    return c.has + c.asked > 0 ? 'done' : 'none';
}

/** Las partes que la persona marcó o quitó. */
export type PickedParts = Readonly<Partial<Record<KitPartKey, boolean>>>;

/** ¿Está elegida? Sin tocarla, sí, salvo la que cambia algo que el equipo ya usa. */
export function partOn(part: KitPart, picked: PickedParts): boolean {
    return picked[part.key] ?? !part.optional;
}

/** Las partes que se mandan: nada si van todas las de siempre; si no, cada una por su nombre. */
export function partsInput(parts: readonly KitPart[], picked: PickedParts): Pick<KitApplyInput, 'parts'> {
    return parts.every((p) => partOn(p, picked) && !p.optional) ? {} : { parts: parts.filter((p) => partOn(p, picked)).map((p) => p.key) };
}

/** Cada dato con su valor de ahora: lo que se escribe manda sobre lo que ya se sabía. */
export function currentValues(blanks: readonly KitBlank[], typed: Readonly<Record<string, string>> = {}): Record<string, string> {
    return Object.fromEntries(blanks.map((b) => [b.key, typed[b.key] ?? b.value]));
}

export function missingBlanks(blanks: readonly KitBlank[], typed: Readonly<Record<string, string>> = {}): KitBlank[] {
    const values = currentValues(blanks, typed);
    return blanks.filter((b) => (values[b.key] ?? '').trim() === '');
}

const joined = (list: readonly string[], locale: string) => new Intl.ListFormat(locale, { type: 'conjunction' }).format(list);

/** Las respuestas de un toque que ya están en el texto. */
export function chipsOn(text: string, chips: readonly string[]): string[] {
    const now = text.toLocaleLowerCase();
    return chips.filter((c) => now.includes(c.toLocaleLowerCase()));
}

/** ¿Lo escribió con sus palabras? Si son solo toques, se pueden poner y quitar. */
export function freeText(text: string, chips: readonly string[], locale: string): boolean {
    return text.trim() !== '' && text.trim() !== joined(chipsOn(text, chips), locale);
}

/** El texto después de un toque: «efectivo, tarjeta y transferencia». A lo que la persona escribió solo se le suma al final. */
export function tapChip(text: string, chip: string, chips: readonly string[], locale: string): string {
    const on = chipsOn(text, chips);
    if (freeText(text, chips, locale)) return on.includes(chip) ? text : `${text.trim().replace(/[\s.,;]+$/, '')}, ${chip}`;
    return joined(
        chips.filter((c) => (c === chip ? !on.includes(c) : on.includes(c))),
        locale,
    );
}

/** Lo que se manda al aplicar: solo lo que la persona cambió y lo que decía cuando lo cambió. */
export function answersInput(blanks: readonly KitBlank[], typed: Readonly<Record<string, string>>): Pick<KitApplyInput, 'answers' | 'shown'> {
    const changed = blanks.filter((b) => typed[b.key] !== undefined && (typed[b.key] ?? '').trim() !== b.value.trim());
    if (changed.length === 0) return {};
    return { answers: Object.fromEntries(changed.map((b) => [b.key, (typed[b.key] ?? '').trim()])), shown: Object.fromEntries(changed.map((b) => [b.key, b.value])) };
}

/** Un texto partido en sus espacios: los llenos llevan el dato; los demás, cómo se llama. */
export interface Segment {
    text: string;
    blank?: string;
    filled?: boolean;
}

/** El dato entra en medio de una frase: en una línea y sin el punto final, que ya pone el texto (`KitText::fill`). */
function inline(value: string): string {
    return value
        .split(/\r?\n/)
        .map((line) => line.replace(/^[\s.;,]+|[\s.;,]+$/g, ''))
        .filter((line) => line !== '')
        .join('; ');
}

export const capital = (text: string): string => text.charAt(0).toLocaleUpperCase() + text.slice(1);

/** El nombre de un dato en medio de una lista: sin la mayúscula del principio, salvo que sea una sigla («EPS, seguros y convenios»). */
export const inList = (label: string): string => (/^\p{Lu}{2}/u.test(label) ? label : label.charAt(0).toLocaleLowerCase() + label.slice(1));

/** Los espacios de un texto con sus datos. El que empieza una frase va con mayúscula, como en el servidor. */
export function segments(text: string, values: Readonly<Record<string, string>>, labels: Readonly<Record<string, string>>): Segment[] {
    const out: Segment[] = [];
    let at = 0;
    for (const m of text.matchAll(/\[([a-z][a-z0-9_]{1,39})\]/g)) {
        const key = m[1] ?? '';
        if (m.index > at) out.push({ text: text.slice(at, m.index) });
        const value = inline(values[key] ?? '');
        out.push({ text: value === '' ? (labels[key] ?? key) : /(^|[.!?])\s*$/.test(text.slice(0, m.index)) ? capital(value) : value, blank: key, filled: value !== '' });
        at = m.index + m[0].length;
    }
    if (at < text.length) out.push({ text: text.slice(at) });
    return out;
}

export function fillText(text: string, values: Readonly<Record<string, string>>, labels: Readonly<Record<string, string>>): string {
    return segments(text, values, labels)
        .map((s) => s.text)
        .join('');
}

/** Dónde se usa un dato, para mostrarlo mientras se escribe: la primera pregunta de un cliente que lo necesita, o la primera respuesta rápida. */
export function replyWith(parts: readonly KitPart[], key: string): { question: string | null; text: string } | null {
    for (const wanted of ['faqs', 'quick_replies'] as const) {
        for (const item of parts.find((p) => p.key === wanted)?.items ?? []) {
            const text = item.detail.find((d) => d.text.includes(`[${key}]`))?.text;
            if (text !== undefined) return { question: wanted === 'faqs' ? item.title : null, text };
        }
    }
    return null;
}
