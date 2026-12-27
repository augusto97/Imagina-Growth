/*
 * El formato de un correo que escribe el equipo (0.96.0, docs/diseno/correo-que-entra.md §4), sin React. Se guarda como texto con marcas
 * (`*negrita*`, `_cursiva_`, renglones con «- » y `[palabras](https://…)`) y el hub arma la página: lo que cambie aquí cambia en `MailLetter`.
 */

export interface Edit {
    text: string;
    start: number;
    end: number;
}

export type Mark = '*' | '_';

/**
 * Pone la marca en lo elegido o la quita si ya la tiene, renglón por renglón: una marca no pasa de un renglón a otro. Sin nada elegido, el
 * cursor queda entre las dos.
 */
export function toggleMark({ text, start, end }: Edit, mark: Mark): Edit {
    if (start === end) return { text: `${text.slice(0, start)}${mark}${mark}${text.slice(end)}`, start: start + 1, end: start + 1 };
    const chosen = text.slice(start, end);
    if (text[start - 1] === mark && text[end] === mark && !chosen.includes('\n')) {
        return { text: `${text.slice(0, start - 1)}${chosen}${text.slice(end + 1)}`, start: start - 1, end: end - 1 };
    }
    // Cada renglón: lo de adelante (sangría, «- » o «1. »), las palabras y los espacios del final.
    const lines = chosen.split('\n').map((line) => /^(\s*(?:(?:[-•]|\d{1,3}[.)])\s+)?)(.*?)(\s*)$/su.exec(line)?.slice(1) ?? ['', line, '']);
    const marked = (words: string) => words.length > 2 && words.startsWith(mark) && words.endsWith(mark);
    const remove = lines.every(([, words = '']) => words === '' || marked(words));
    const next = lines
        .map(([before = '', words = '', after = '']) => before + (words === '' ? '' : remove ? words.slice(1, -1) : `${mark}${words}${mark}`) + after)
        .join('\n');
    return { text: text.slice(0, start) + next + text.slice(end), start, end: start + next.length };
}

/** Los renglones elegidos como lista, o de vuelta a renglones. */
export function toggleList({ text, start, end }: Edit): Edit {
    const from = text.lastIndexOf('\n', start - 1) + 1;
    const next = text.indexOf('\n', end);
    const to = next < 0 ? text.length : next;
    const lines = text.slice(from, to).split('\n');
    const item = /^\s*[-•]\s+/u;
    const remove = lines.some((l) => l.trim() !== '') && lines.every((l) => l.trim() === '' || item.test(l));
    const block = lines.map((l) => (remove ? l.replace(item, '') : l.trim() === '' && lines.length > 1 ? l : `- ${l.replace(item, '')}`)).join('\n');
    const at = from + block.length;
    return { text: text.slice(0, from) + block + text.slice(to), start: start === end ? at : from, end: at };
}

/** La dirección lista para el enlace, con https si no lo trae; null si no es una página. */
export function linkUrl(raw: string): string | null {
    const typed = raw.trim();
    const url = /^https?:\/\//iu.test(typed) ? typed : `https://${typed}`;
    return typed !== '' && /^https?:\/\/[^\s/?#()<>[\]"]+\.[^\s/?#()<>[\]"]{2,}(?:[/?#][^\s<>"]*)?$/iu.test(url) ? url.replace(/\(/g, '%28').replace(/\)/g, '%29') : null;
}

/** El enlace en lugar de lo elegido: con palabras, `[palabras](https://…)`; sin ellas, la dirección. */
export function addLink({ text, start, end }: Edit, words: string, url: string): Edit {
    const label = words.replace(/[[\]\n]/g, ' ').trim();
    const link = label === '' || label === url ? url : `[${label}](${url})`;
    const at = start + link.length;
    return { text: text.slice(0, start) + link + text.slice(end), start: at, end: at };
}
