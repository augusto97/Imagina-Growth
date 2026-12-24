/*
 * Buscar en un chat (0.88.0, docs/diseno/equipo-en-orden.md §8.3). El hub dice qué mensajes son (`Inbox\Search\SearchTerm`) y aquí se resaltan
 * las palabras con la misma regla: sin importar tildes, mayúsculas ni cómo se escriben los números («45000» y «$ 45.000»). Los ejemplos de
 * `tests/fixtures/inbox/chat-search.json` se comprueban en los dos lados.
 */

/** Un texto como se compara, y de qué parte del original sale cada letra. */
interface Folded {
    text: string;
    at: number[];
}

/** Con menos, casi todo el chat lo tiene (`SearchTerm::MIN_BYTES`). */
const MIN = 2;
/** Una palabra así de corta cuenta solo al empezar otra: «la» no sale en «hola». */
const SHORT = 2;

const isDigit = (c: string | undefined): boolean => c !== undefined && c >= '0' && c <= '9';
const isWord = (c: string | undefined): boolean => c !== undefined && /[\p{L}\p{N}]/u.test(c);

function without(f: Folded, skip: (text: string, i: number) => boolean): Folded {
    const out: Folded = { text: '', at: [] };
    for (let i = 0; i < f.text.length; i++) {
        if (skip(f.text, i)) continue;
        out.text += f.text[i] ?? '';
        out.at.push(f.at[i] ?? 0);
    }
    return out;
}

function foldAt(text: string): Folded {
    const out: Folded = { text: '', at: [] };
    let i = 0;
    for (const letter of text) {
        for (const c of letter.normalize('NFKD').replace(/\p{M}+/gu, '').toLowerCase().split('')) {
            const space = /\s/.test(c);
            if (space && out.text.endsWith(' ')) continue;
            out.text += space ? ' ' : c;
            out.at.push(i);
        }
        i += letter.length;
    }
    // «$ 45.000» = «$45.000» = «45000»; «300 123 4567» = «3001234567».
    const plain = without(out, (s, k) => (s[k] === '$' && (isDigit(s[k + 1]) || (s[k + 1] === ' ' && isDigit(s[k + 2])))) || (s[k] === ' ' && s[k - 1] === '$' && isDigit(s[k + 1])));
    return without(plain, (s, k) => ' .,-'.includes(s[k] ?? '?') && isDigit(s[k - 1]) && isDigit(s[k + 1]));
}

export const fold = (text: string): string => foldAt(text).text;

/** Las palabras que se buscan; vacío, si es muy corto para buscar. */
export function searchWords(typed: string): string[] {
    const words = fold(typed)
        .split(' ')
        .map((w) => w.replace(/^[^\p{L}\p{N}\p{S}]+|[^\p{L}\p{N}\p{S}]+$/gu, ''))
        .filter((w) => w !== '');
    const unique = [...new Set(words)];
    return unique.join('').length >= MIN ? unique : [];
}

function places(f: Folded, needle: string, short: boolean): [number, number][] {
    const out: [number, number][] = [];
    for (let i = f.text.indexOf(needle); i !== -1; i = f.text.indexOf(needle, i + 1)) {
        if (!short || !isWord(f.text[i - 1])) out.push([i, i + needle.length]);
    }
    return out;
}

function isShort(word: string): boolean {
    const letters = Array.from(word);
    return letters.length <= SHORT && letters.every(isWord);
}

/** Qué partes de un texto se resaltan (inicio y fin, sin montarse): la frase si está completa y, si no, cada palabra. */
export function marksIn(text: string, words: readonly string[]): [number, number][] {
    const [first] = words;
    if (first === undefined || text === '') return [];
    const f = foldAt(text);
    const phrase = words.length > 1 ? places(f, words.join(' '), isShort(first)) : [];
    const found = phrase.length > 0 ? phrase : words.flatMap((w) => places(f, w, isShort(w)));
    const out: [number, number][] = [];
    for (const [from, to] of found.sort((a, b) => a[0] - b[0])) {
        const start = f.at[from] ?? 0;
        // Hasta donde empieza la letra que sigue en el original: con su tilde, si va aparte.
        const lastAt = f.at[to - 1] ?? start;
        let end = lastAt + String.fromCodePoint(text.codePointAt(lastAt) ?? 0).length;
        while (/^\p{M}/u.test(text.slice(end, end + 2))) end += String.fromCodePoint(text.codePointAt(end) ?? 0).length;
        const prev = out[out.length - 1];
        if (prev && start <= prev[1]) prev[1] = Math.max(prev[1], end);
        else out.push([start, end]);
    }
    return out;
}

/** Lo mismo en un texto que va en pedazos: qué se resalta en cada uno. */
export function marksAcross(texts: readonly string[], words: readonly string[]): [number, number][][] {
    const marks = marksIn(texts.join(''), words);
    let next = 0;
    return texts.map((text) => {
        const start = next;
        next += text.length;
        const end = next;
        return marks.filter(([from, to]) => to > start && from < end).map(([from, to]) => [Math.max(from, start) - start, Math.min(to, end) - start]);
    });
}
