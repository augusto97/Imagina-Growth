/**
 * Cómo busca ⌘K (0.59.0). Antes usaba la coincidencia difusa de cmdk, que deja pasar cualquier entrada que tenga las
 * letras en orden («factur» encontraba «Páginas de captura») y ponía «Preguntar a la IA» primero porque su valor llevaba
 * lo escrito. Ahora cada entrada tiene un nombre (lo que se ve) y palabras de apoyo (la sección, el grupo, los nombres de
 * antes, el «para qué sirve»), y se ordena por la calidad de la coincidencia, sin tildes ni mayúsculas:
 *
 * 1. el nombre es lo escrito; 2. el nombre empieza con eso; 3. una palabra del nombre empieza con eso; 4. cada palabra
 * escrita empieza una palabra del nombre; 5. el nombre lo contiene (desde 3 letras); 6. cada palabra escrita empieza una
 * palabra del nombre o de las de apoyo. Lo demás no sale.
 *
 * Los contactos ya los filtró el servidor (van con su puntaje fijo) y «Preguntar a la IA» sale siempre: al final, salvo
 * que lo escrito sea su nombre.
 */

/** Prefijo del valor de lo que encontró el servidor (los contactos): no se vuelve a filtrar. */
export const SERVER_HIT = 'srv:';
/** Prefijo del valor de «Preguntar a la IA»: siempre sale, y con algo escrito, de último. */
export const FALLBACK_HIT = 'ia:';

export const SCORES = {
    exact: 1,
    prefix: 0.9,
    word: 0.8,
    server: 0.75,
    words: 0.7,
    inside: 0.6,
    support: 0.4,
    fallback: 0.01,
} as const;

/** Sin tildes, en minúsculas y con un espacio entre palabras. */
export function fold(text: string): string {
    return text
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .toLowerCase()
        .replace(/\s+/g, ' ')
        .trim();
}

function words(folded: string): string[] {
    return folded.split(/[^a-z0-9]+/).filter((w) => w !== '');
}

function everyTokenStartsAWord(tokens: readonly string[], pool: readonly string[]): boolean {
    return tokens.length > 0 && tokens.every((token) => pool.some((w) => w.startsWith(token)));
}

/** Qué tan bien coincide lo escrito con una entrada: de 0 (no sale) a 1 (es su nombre). */
export function matchScore(search: string, label: string, support = ''): number {
    const q = fold(search);
    if (q === '') {
        return 1;
    }
    const name = fold(label);
    if (name === q) {
        return SCORES.exact;
    }
    if (name.startsWith(q)) {
        return SCORES.prefix;
    }
    const nameWords = words(name);
    const tokens = words(q);
    if (tokens.length === 1 && nameWords.some((w) => w.startsWith(tokens[0] ?? ''))) {
        return SCORES.word;
    }
    if (tokens.length > 1 && everyTokenStartsAWord(tokens, nameWords)) {
        return SCORES.words;
    }
    if (q.length >= 3 && name.includes(q)) {
        return SCORES.inside;
    }
    if (everyTokenStartsAWord(tokens, [...nameWords, ...words(fold(support))])) {
        return SCORES.support;
    }
    return 0;
}

/**
 * El `filter` de cmdk: `keywords[0]` es el nombre de la entrada y el resto, las palabras de apoyo. El valor solo la
 * identifica (único), salvo los prefijos de `SERVER_HIT` y `FALLBACK_HIT`.
 */
export function commandFilter(value: string, search: string, keywords: readonly string[] = []): number {
    if (value.startsWith(FALLBACK_HIT)) {
        // Si lo escrito es su nombre («IA», «pregunta…»), cuenta como cualquier entrada; si no, sale igual, de último.
        const [label = '', ...support] = keywords;
        return fold(search) === '' ? 1 : Math.max(SCORES.fallback, matchScore(search, label, support.join(' ')));
    }
    if (value.startsWith(SERVER_HIT)) {
        return SCORES.server;
    }
    const [label = value, ...support] = keywords;
    return matchScore(search, label, support.join(' '));
}
