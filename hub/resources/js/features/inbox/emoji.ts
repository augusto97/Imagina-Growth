/** Mete el emoji donde está el cursor (o al final) y devuelve el texto y la nueva posición del cursor. */
export function insertAt(text: string, insert: string, start: number | null, end: number | null): { text: string; cursor: number } {
    const from = start === null ? text.length : Math.max(0, Math.min(start, text.length));
    const to = end === null ? from : Math.max(from, Math.min(end, text.length));
    return { text: text.slice(0, from) + insert + text.slice(to), cursor: from + insert.length };
}
