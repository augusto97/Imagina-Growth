import type { LibraryFile } from './types';

/*
 * «@» en el editor (0.87.0, docs/diseno/agente-pregunta-equipo.md §4): lógica pura. Qué archivos se pueden mandar y cómo sale
 * cada uno por el canal del chat lo decide el hub.
 */

/** Lo más que se busca: un párrafo que empezó con «@» ya no busca un archivo. */
const MAX_QUERY = 60;

const words = (text: string) =>
    text
        .normalize('NFD')
        .replace(/\p{Mn}/gu, '')
        .toLowerCase()
        .split(/[^\p{L}\p{N}]+/u)
        .filter((w) => w !== '');

/**
 * Lo escrito después de un «@» al final del texto, y dónde empieza. Solo cuenta al comienzo o después de un espacio: un correo
 * (`ana@tienda.com`) nunca abre la lista. Puede llevar espacios («@lista de pre»).
 */
export function libraryQuery(text: string): { at: number; query: string } | null {
    const at = text.lastIndexOf('@');
    if (at < 0 || (at > 0 && !/\s/.test(text.charAt(at - 1)))) return null;
    const query = text.slice(at + 1);
    return query.length > MAX_QUERY || /^\s|\n/.test(query) ? null : { at, query };
}

/**
 * Los que coinciden: cada palabra escrita empieza una del nombre o, desde tres letras, del «Cuándo» que puso el negocio. Sin
 * coincidencias la lista se cierra: un «@usuario» dentro de una frase se escribe como siempre.
 */
export function matchLibraryFiles(files: readonly LibraryFile[], query: string): LibraryFile[] {
    const typed = words(query);
    if (typed.length === 0) return query === '' ? [...files] : [];
    const has = (text: string) => {
        const all = words(text);
        return typed.every((w) => all.some((x) => x.startsWith(w)));
    };
    const byName = files.filter((f) => has(f.label));
    if (typed.join('').length < 3) return byName;
    return [...byName, ...files.filter((f) => !byName.includes(f) && has(`${f.label} ${f.when ?? ''}`))];
}

/** El texto sin el «@…» que abrió la lista; lo demás queda como estaba. */
export function withoutLibraryQuery(text: string): string {
    const found = libraryQuery(text);
    return found ? text.slice(0, found.at) : text;
}

/** Suma el nombre y el enlace del archivo a lo escrito: en la misma frase si terminaba en espacio; si no, en otro renglón. */
export function withLibraryLink(text: string, added: string): string {
    return text === '' || /\s$/.test(text) ? `${text}${added}` : `${text}\n${added}`;
}
