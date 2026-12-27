import type { ConversationAccount, InboxUpload } from './types';

/*
 * En cuántos mensajes sale un texto que no cabe en uno (0.85.0), para decirlo antes de enviarlo. Es la misma cuenta del hub
 * (`LongText::parts` y `SendTextParts::cut` y `over`): lo que cambie aquí cambia allá, y los casos de los dos están en
 * `tests/fixtures/inbox/long-text.json`.
 */

/** Los mensajes seguidos de un envío, contando el archivo cuyo texto sale aparte (`SendTextParts::MAX`). */
export const MAX_PARTS = 5;

/** Lo que cabe en el canal del chat. */
export type TextLimits = Pick<ConversationAccount, 'max_text' | 'text_bytes' | 'max_caption'> | null | undefined;

/** Los espacios de PHP: los de JavaScript no tienen dos de estos y suman una marca invisible (U+FEFF). */
const SPACE = '[\\t-\\r \\u0085\\u00a0\\u1680\\u180e\\u2000-\\u200a\\u2028\\u2029\\u202f\\u205f\\u3000]';
const A_SPACE = new RegExp(SPACE);

/** De mejor a peor sitio para cortar: el espacio donde termina un párrafo, un renglón, una frase (va después de su punto) o una palabra. */
const PLACES: { at: RegExp; after: number }[] = [
    { at: new RegExp(`\\n${SPACE}*\\n`, 'g'), after: 0 },
    { at: /\n/g, after: 0 },
    { at: new RegExp(`[.!?…](?=${SPACE})`, 'g'), after: 1 },
    { at: new RegExp(SPACE, 'g'), after: 0 },
];

/** Los bytes de una letra (o un emoji) en UTF-8. */
function utf8Bytes(letter: string): number {
    const code = letter.codePointAt(0) ?? 0;
    return code < 0x80 ? 1 : code < 0x800 ? 2 : code < 0x10000 ? 3 : 4;
}

function weight(text: string, bytes: boolean): number {
    let total = 0;
    for (const letter of text) total += bytes ? utf8Bytes(letter) : 1;
    return total;
}

/** Hasta dónde del texto caben `max` letras (o bytes), sin partir un emoji. */
function fitting(text: string, max: number, bytes: boolean): number {
    let used = 0;
    let end = 0;
    for (const letter of text) {
        used += bytes ? utf8Bytes(letter) : 1;
        if (used > max) break;
        end += letter.length;
    }
    return end;
}

function trimmed(text: string): string {
    let from = 0;
    let to = text.length;
    while (from < to && A_SPACE.test(text.charAt(from))) from += 1;
    while (to > from && A_SPACE.test(text.charAt(to - 1))) to -= 1;
    return text.slice(from, to);
}

/** Dónde cortar: el mejor sitio de la segunda mitad (en bytes, como el hub), para no dejar un primer mensaje muy corto. */
function cutAt(head: string, next: string): number {
    const half = weight(head, true) / 2;
    let space = 0;
    for (const place of PLACES) {
        let at = 0;
        for (const found of (head + next).matchAll(place.at)) at = found.index + place.after;
        if (at === 0) continue;
        if (weight(head.slice(0, at), true) >= half) return at;
        space = Math.max(space, at);
    }
    return space > 0 ? space : head.length;
}

/** El texto en mensajes que sí caben. Con `limit`, cuántos como mucho: lo que falta queda entero en uno último. */
export function textParts(text: string, max: number, bytes = false, limit = Number.POSITIVE_INFINITY): string[] {
    const parts: string[] = [];
    let rest = trimmed(text);
    while (parts.length < limit) {
        const end = fitting(rest, max, bytes);
        if (end === rest.length) break;
        const cut = cutAt(rest.slice(0, end), String.fromCodePoint(rest.codePointAt(end) ?? 0));
        parts.push(trimmed(rest.slice(0, cut)));
        rest = trimmed(rest.slice(cut));
    }
    return [...parts, rest];
}

export interface TextPlan {
    /** Cuántos mensajes salen, con el archivo. */
    messages: number;
    /** Las letras que hay que quitar del final para que salga: son más de `MAX_PARTS`. */
    over: number;
    /** El texto de cada mensaje. */
    parts: string[];
}

/** Cómo sale un texto, solo o con un archivo: si no cabe en su pie, el archivo sale solo y el texto después. */
export function textPlan(text: string, limits: TextLimits, file: InboxUpload['kind'] | null = null): TextPlan {
    const max = limits?.max_text ?? 0;
    if (max <= 0) return { messages: 1, over: 0, parts: [trimmed(text)] };
    const bytes = limits?.text_bytes === true;
    const allowed = MAX_PARTS - (file === null ? 0 : 1);
    const parts = textParts(text, max, bytes, allowed - 1);
    const last = parts.length === allowed ? (parts[allowed - 1] ?? '') : '';
    const caption = file === 'audio' ? 0 : (limits?.max_caption ?? max);
    const apart = file !== null && parts[0] !== '' && (parts.length > 1 || weight(parts[0] ?? '', false) > caption);
    return { messages: parts.length + (apart ? 1 : 0), over: weight(last.slice(fitting(last, max, bytes)), false), parts };
}

export interface SendPlan {
    /** Cuántos mensajes salen en total. */
    messages: number;
    /** Las letras que sobran: así no sale. */
    over: number;
    /** El texto no va en un solo mensaje ni en el pie de su archivo: se dice antes de enviarlo. */
    split: boolean;
    /** Un correo (0.96.0) sale en uno solo: si no cabe, no sale. */
    mail?: boolean;
}

/**
 * En cuántos mensajes sale lo escrito con sus archivos, que van de a uno: el texto va con el primero que lleva pie o, si son
 * audios, después.
 */
export function sendPlan(text: string, limits: TextLimits, files: InboxUpload['kind'][] = []): SendPlan {
    const own = textPlan(text, limits, files.find((kind) => kind !== 'audio') ?? files[0] ?? null);
    return { messages: own.messages + Math.max(0, files.length - 1), over: own.over, split: own.over > 0 || own.messages > 1 };
}
