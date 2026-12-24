import { fold } from '@/components/layout/commandSearch';
import type { BusinessType, Vertical } from '@/features/strategies/types';
import type { KitApplyInput, KitBlank, KitOption, KitPart, KitPartKey } from './types';

/* Lógica pura de «Negocio listo por oficio» (0.89.0), probada con Vitest. */

/** El que más se parece primero; si dos se parecen igual, antes el de lo que hace que el de lo que además vende. */
export const closest = (a: KitOption, b: KitOption) => b.score - a.score || Number(a.vertical === 'store') - Number(b.vertical === 'store');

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

/** Lo que se escribe sin decir a qué se dedica el negocio. */
const FILLER = new Set(['de', 'del', 'la', 'las', 'el', 'los', 'en', 'para', 'con', 'mi', 'mis', 'un', 'una', 'soy', 'tengo', 'negocio', 'empresa', 'otro', 'otra']);

/** Lo que dicen muchos: cuenta si no se escribió nada más («tienda de mascotas» busca «mascotas»; «tienda», las tiendas). */
const COMMON = new Set(['tienda', 'tiendas', 'servicio', 'servicios', 'centro', 'venta', 'ventas', 'vendo']);

const wordsOf = (text: string) =>
    fold(text)
        .split(/[^a-z0-9]+/)
        .filter((w) => w.length > 1 && !FILLER.has(w));

/** Qué tan suya es cada palabra escrita: 3 si lo delata o es su nombre, 2 si sale en sus ejemplos o en una frase suya, 1 si es de su tipo de negocio, y medio punto más si es tal cual. */
function weigh(kit: KitOption, asked: readonly string[]): number[] {
    const words = kit.words.map(fold);
    const stems = words.filter((w) => !w.includes(' '));
    const tiers = [[...stems, ...wordsOf(kit.name)], wordsOf([kit.examples, ...words.filter((w) => w.includes(' '))].join(' ')), wordsOf(kit.type)];
    return asked.map((word) => {
        // Lo escrito puede ser el comienzo de una palabra suya («plo») o tener el suyo («odontólogo» por «odonto»); los cortos, enteros: «pet» no es «petróleo».
        const at = stems.some((s) => s.length > 3 && word.startsWith(s)) ? 0 : tiers.findIndex((own) => own.some((w) => w.startsWith(word)));
        return at < 0 ? 0 : 3 - at + (tiers[at]?.includes(word) ? 0.5 : 0);
    });
}

/** Las frases suyas que se escribieron completas: «clínica estética» es más de una estética que de una clínica dental. */
const phrases = (kit: KitOption, query: string) => kit.words.map(fold).filter((w) => w.includes(' ') && fold(query).includes(w)).length;

/**
 * Los oficios que tienen lo escrito, primero el que lo tiene más suyo. Si alguno tiene todo, los que solo tienen un pedazo no salen: «salón de
 * belleza» no es una tienda de belleza. Null: todavía no hay nada por buscar.
 */
export function searchKits(kits: readonly KitOption[], query: string): KitOption[] | null {
    const all = wordsOf(query);
    if (all.length === 0) return null;
    const says = all.filter((w) => !COMMON.has(w));
    const asked = says.length > 0 ? says : all;
    const found = kits
        .map((kit) => ({ kit, points: weigh(kit, asked) }))
        .map((f) => ({ ...f, whole: f.points.every((p) => p > 0), sum: f.points.reduce((a, b) => a + b, phrases(f.kit, query)) }))
        .filter((f) => f.sum > 0);
    const whole = found.filter((f) => f.whole);
    return (whole.length > 0 ? whole : found).sort((a, b) => b.sum - a.sum || closest(a.kit, b.kit)).map((f) => f.kit);
}

/**
 * El tipo de negocio que va con un oficio que se buscó fuera de los suyos; null si no hay que cambiar nada. A quien vende en línea se le
 * suma el servicio. Un oficio de tienda no le pone tienda en línea a quien dijo que presta servicios: puede vender en un local.
 */
export function businessFor(kit: Pick<KitOption, 'vertical'>, type: BusinessType, vertical: Vertical | null): { type: BusinessType; vertical: Vertical } | null {
    if (kit.vertical === 'store' || (type !== 'store' && kit.vertical === vertical)) return null;
    return { type: type === 'store' ? 'both' : type, vertical: kit.vertical };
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
