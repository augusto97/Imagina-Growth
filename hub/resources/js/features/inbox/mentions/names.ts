/*
 * Nombrar a un compañero con «@» en una nota (0.88.0, docs/diseno/equipo-en-orden.md §3): lógica pura. El nombre va escrito en el texto,
 * sin códigos, y lo reconoce el hub al guardar la nota (`Support\NoteMentions`); aquí se reconoce igual para decir a quién le llegará y
 * para que un nombre no salga en un mensaje para el cliente.
 */

import type { NoteMention } from './types';

/** A quién se puede nombrar: quien atiende la bandeja (`usr_…`) o un equipo (`itm_…`). */
export interface Mate {
    id: string;
    name: string;
    kind: 'user' | 'team';
}

/** Un nombre en un texto: `text.slice(at, end)` es «@Laura Gómez». Con más de un `ids`, hay dos que se llaman igual. */
export interface FoundName {
    at: number;
    end: number;
    label: string;
    ids: string[];
}

/** A cuántos se nombra en una nota, como mucho: los que acepta el hub. */
const MAX_NAMED = 20;
/** Un párrafo que empezó con «@» ya no busca a nadie. */
const MAX_QUERY = 40;

const LETTER = /[\p{L}\p{N}]/u;
/** Lo que va pegado antes de la arroba de un correo («ventas@tienda.com»). */
const GLUED = /[\p{L}\p{N}._%+\-@]/u;
/** El nombre sigue («@Anabel» no es «@Ana») o es el usuario de una red («@laura_gomez», «@laura.gomez»). */
const GOES_ON = /^(?:[\p{L}\p{N}_]|[.-][\p{Ll}\p{N}])/u;

const plain = (text: string) => text.normalize('NFD').replace(/\p{Mn}/gu, '').toLowerCase();
const words = (text: string) => plain(text).split(/[^\p{L}\p{N}]+/u).filter((w) => w !== '');

const startsWith = (rest: string, name: string) => name !== '' && plain(rest.slice(0, name.length)) === plain(name) && !GOES_ON.test(rest.slice(name.length));

/** Cuánto del nombre hay, por palabras: «@Juan Pablo» de «Juan Pablo Ríos». No termina en una corta: en «@Ventas y @Ana», la «y» es de la nota. */
function begins(rest: string, name: string): number {
    const parts = name.split(' ').slice(0, -1);
    for (; parts.length > 0; parts.pop()) {
        const part = parts.join(' ');
        if ((parts.at(-1) ?? '').length >= (parts.length === 1 ? 2 : 3) && startsWith(rest, part)) return part.length;
    }
    return 0;
}

/** ¿Hay un nombre en esa arroba? El completo, el más largo que calce; si no, sus primeras palabras cuando alguien empieza así. */
function nameAt(text: string, at: number, mates: readonly Mate[]): FoundName | null {
    if (text.charAt(at) !== '@' || (at > 0 && GLUED.test(text.charAt(at - 1)))) return null;
    const rest = text.slice(at + 1);
    const longest = (of: (m: Mate) => number): FoundName | null => {
        const said = mates.map((m) => ({ id: m.id, length: of(m) }));
        const length = Math.max(0, ...said.map((s) => s.length));
        return length > 0 ? { at, end: at + 1 + length, label: rest.slice(0, length), ids: said.filter((s) => s.length === length).map((s) => s.id) } : null;
    };
    return longest((m) => (startsWith(rest, m.name) ? m.name.length : 0)) ?? longest((m) => begins(rest, m.name));
}

/** Los nombres del equipo que hay en un texto, en orden. */
export function namesIn(text: string, mates: readonly Mate[]): FoundName[] {
    const out: FoundName[] = [];
    if (mates.length === 0) return out;
    for (let at = text.indexOf('@'); at >= 0; at = text.indexOf('@', at + 1)) {
        const found = nameAt(text, at, mates);
        if (found) out.push(found);
    }
    return out;
}

/** Lo escrito entre una «@» y el cursor, si ahí se está buscando a alguien. */
export function nameQuery(text: string, cursor: number, mates: readonly Mate[]): { at: number; query: string } | null {
    const before = text.slice(0, cursor);
    const at = before.lastIndexOf('@');
    if (at < 0 || (at > 0 && GLUED.test(before.charAt(at - 1)))) return null;
    const query = before.slice(at + 1);
    if (query.length > MAX_QUERY || /^\s|\n/.test(query)) return null;
    // «@Laura Gómez » ya está dicho: lo que sigue es la nota.
    const done = /\s$/.test(query) && mates.some((m) => plain(m.name) === plain(query.trim()));
    return done ? null : { at, query };
}

/** Los que coinciden: cada palabra escrita empieza una del nombre; primero, los que empiezan así. */
export function matchMates<T extends Mate>(mates: readonly T[], query: string): T[] {
    const typed = words(query);
    if (typed.length === 0) return query === '' ? [...mates] : [];
    const found = mates.filter((m) => typed.every((w) => words(m.name).some((x) => x.startsWith(w))));
    const starts = (m: T) => plain(m.name).startsWith(typed[0] ?? '');
    return [...found.filter(starts), ...found.filter((m) => !starts(m))];
}

/** El texto con el nombre en lugar de lo que se estaba buscando, y dónde queda el cursor. */
export function withName(text: string, cursor: number, at: number, name: string): { text: string; cursor: number } {
    // Con el cursor en la mitad de lo escrito («@Lau|ra»), lo que falta del nombre también se cambia; otra palabra se queda.
    const tail = /^[\p{L}\p{N}]*/u.exec(text.slice(cursor))?.[0] ?? '';
    const typing = words(text.slice(at + 1, cursor)).at(-1) ?? '';
    const same = typing !== '' && words(name).some((w) => w.startsWith(plain(typing + tail)));
    const rest = text.slice(cursor + (same ? tail.length : 0));
    const gap = /^[\s,.;:!?)]/.test(rest) ? '' : ' ';
    const said = `${text.slice(0, at)}@${name}${gap}`;
    return { text: `${said}${rest}`, cursor: said.length };
}

/** Una «@» donde va el cursor, para el botón «Nombrar»: separada de lo que haya antes. */
export function withAt(text: string, start: number, end: number): { text: string; cursor: number } {
    const before = text.slice(0, start);
    const rest = text.slice(end);
    const said = `${before}${before === '' || /\s$/.test(before) ? '' : ' '}@`;
    return { text: `${said}${LETTER.test(rest.charAt(0)) ? ' ' : ''}${rest}`, cursor: said.length };
}

/** El texto sin los nombres del equipo, como se le escribiría al cliente: «@Laura, ¿le damos el 10 %?» → «¿le damos el 10 %?». */
export function withoutNames(text: string, mates: readonly Mate[]): string {
    const found = namesIn(text, mates);
    if (found.length === 0) return text;
    // «@Laura y @Pedro» se van juntos: la «y» sola no dice nada.
    const runs: { at: number; end: number }[] = [];
    for (const { at, end } of found) {
        const last = runs.at(-1);
        if (last && /^[ \t]*(?:,?[ \t]*[ye]|,)?[ \t]*$/i.test(text.slice(last.end, at))) last.end = end;
        else runs.push({ at, end });
    }
    let out = '';
    let from = 0;
    for (const { at, end } of runs) {
        const before = `${out}${text.slice(from, at)}`;
        const starts = /(?:^|\n)[ \t]*$/.test(before);
        const rest = text.slice(end);
        // Al comienzo del renglón se van también la coma o los dos puntos del saludo; un renglón que solo tenía nombres se va entero.
        const eaten = (starts ? /^[ \t]*[,:]?[ \t]*\n?/ : /^[ \t]*/).exec(rest)?.[0] ?? '';
        const ends = /^(?:$|[\n,.;:!?)])/.test(rest.slice(eaten.length));
        out = !starts && ends ? before.replace(/[ \t]+$/, '') : before;
        from = end + eaten.length;
    }
    return `${out}${text.slice(from)}`.trim();
}

/** Una nota en pedazos, con los nombres que el hub reconoció al guardarla (`mentions`) aparte, para resaltarlos. */
export function markNames(text: string, mentions: readonly NoteMention[] | undefined): { text: string; mention?: NoteMention }[] {
    const labels = [...(mentions ?? [])].sort((a, b) => b.label.length - a.label.length);
    const out: { text: string; mention?: NoteMention }[] = [];
    let from = 0;
    for (let at = text.indexOf('@'); at >= 0 && labels.length > 0; at = text.indexOf('@', at + 1)) {
        if (at < from || (at > 0 && GLUED.test(text.charAt(at - 1)))) continue;
        const rest = text.slice(at + 1);
        const mention = labels.find((m) => rest.startsWith(m.label) && !GOES_ON.test(rest.slice(m.label.length)));
        if (!mention) continue;
        if (at > from) out.push({ text: text.slice(from, at) });
        from = at + 1 + mention.label.length;
        out.push({ text: text.slice(at, from), mention });
    }
    if (from < text.length) out.push({ text: text.slice(from) });
    return out;
}

/** De los que se eligieron en la lista, los que siguen en la nota: con eso el hub sabe cuál de dos que se llaman igual. */
export function pickedIn(text: string, picked: readonly string[], mates: readonly Mate[]): string[] {
    const named = new Set(namesIn(text, mates).flatMap((f) => f.ids));
    return [...new Set(picked)].filter((id) => named.has(id)).slice(0, MAX_NAMED);
}
