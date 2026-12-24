/*
 * Qué palabras cambian entre el «antes» y el «después» (0.87.0). La IA devuelve la parte entera (toda la sección de envíos) aunque
 * cambie una palabra: sin resaltarla, la persona tenía que comparar dos párrafos.
 */

export interface DiffPart {
    text: string;
    changed: boolean;
}

/** Con textos más largos que esto (palabras que quedan por comparar, de un lado por las del otro) no se compara. */
const MAX_CELLS = 250_000;
/** Con menos de esto en común es otro texto: resaltarlo casi todo no dice nada. */
const MIN_SHARED = 0.3;

/** Palabras y cifras («$12.000» es una sola), espacios y signos por aparte: que se corra un punto no es otra palabra. */
const words = (text: string): string[] => text.match(/\s+|[\p{L}\p{N}$%#@]+(?:[.,:/'’-][\p{L}\p{N}%]+)*|[^\s\p{L}\p{N}$%#@]/gu) ?? [];
const letters = (tokens: string[]): number => tokens.reduce((n, w) => n + w.trim().length, 0);

/** Junta las palabras seguidas; un espacio entre dos palabras que cambian también es parte del cambio. */
function merge(tokens: string[], changed: boolean[]): DiffPart[] {
    const parts: DiffPart[] = [];
    tokens.forEach((text, i) => {
        const space = text.trim() === '';
        const on = space ? Boolean(changed[i - 1] && changed[i + 1]) : Boolean(changed[i]);
        const last = parts[parts.length - 1];
        if (last && last.changed === on) last.text += text;
        else parts.push({ text, changed: on });
    });
    return parts;
}

/** Las partes de cada lado, con lo que cambia; null si no ayuda (son textos distintos o demasiado largos). */
export function wordDiff(before: string, after: string): { before: DiffPart[]; after: DiffPart[] } | null {
    const a = words(before);
    const b = words(after);
    if (a.length === 0 || b.length === 0 || before === after) return null;
    // Lo igual del comienzo y del final no se compara.
    let start = 0;
    while (start < a.length && start < b.length && a[start] === b[start]) start += 1;
    let end = 0;
    while (end < a.length - start && end < b.length - start && a[a.length - 1 - end] === b[b.length - 1 - end]) end += 1;
    const rows = a.length - start - end;
    const cols = b.length - start - end;
    if (rows * cols > MAX_CELLS) return null;
    // La subsecuencia común más larga de lo que queda.
    const width = cols + 1;
    const best = new Uint32Array((rows + 1) * width);
    const at = (i: number, j: number): number => best[i * width + j] ?? 0;
    for (let i = rows - 1; i >= 0; i -= 1) {
        for (let j = cols - 1; j >= 0; j -= 1) {
            best[i * width + j] = a[start + i] === b[start + j] ? at(i + 1, j + 1) + 1 : Math.max(at(i + 1, j), at(i, j + 1));
        }
    }
    const goneFrom = a.map((_, i) => i >= start && i < a.length - end);
    const newIn = b.map((_, j) => j >= start && j < b.length - end);
    for (let i = 0, j = 0; i < rows && j < cols; ) {
        if (a[start + i] === b[start + j]) {
            goneFrom[start + i] = false;
            newIn[start + j] = false;
            i += 1;
            j += 1;
        } else if (at(i + 1, j) >= at(i, j + 1)) i += 1;
        else j += 1;
    }
    const shared = letters(a.filter((_, i) => !goneFrom[i]));
    if (shared < MIN_SHARED * Math.min(letters(a), letters(b))) return null;
    return { before: merge(a, goneFrom), after: merge(b, newIn) };
}
