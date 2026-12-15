/*
 * El nombre de los puntos según la cantidad (0.59.0): «1 punto» y no «1 Puntos». Es la misma regla de
 * `App\Domain\Loyalty\Support\PointsName` en el hub y las dos leen `tests/fixtures/loyalty/singular.json`:
 * un cambio en una sin la otra rompe las pruebas.
 */

export const POINTS_NAME_MAX = 60;

/** Artículos y posesivos que no siguen la regla. */
const WORDS: Record<string, string> = { mis: 'mi', tus: 'tu', sus: 'su', los: 'el', unos: 'un', vales: 'vale' };

/** Desde aquí el resto del nombre queda igual («Puntos de Oro» → «Punto de Oro»). */
const STOP = new Set(['de', 'del', 'para', 'con', 'en', 'por', 'a', 'al', 'sin']);

const VOWELS = 'aeiouáéíóú';

/** El singular sugerido de un nombre en plural («Mis Estrellas» → «Mi Estrella», «Corazones» → «Corazón»). */
export function suggestSingular(name: string): string {
    const out: string[] = [];
    let stopped = false;
    for (const word of name.trim().split(/\s+/u)) {
        if (word === '') continue;
        if (!stopped && STOP.has(word.toLowerCase())) stopped = true;
        out.push(stopped ? word : singularWord(word));
    }
    return out.join(' ');
}

/** El singular de un programa: el que guardó el negocio o, si no, el sugerido. */
export function singularOf(program: { currency_name: string; currency_singular?: string | null }): string {
    const own = (program.currency_singular ?? '').trim();
    return own !== '' ? own : suggestSingular(program.currency_name);
}

/** El nombre que va con una cantidad: el singular con 1 (o −1) y el plural con cualquier otra. */
export function pointsUnit(points: number, plural: string, singular: string): string {
    return Math.abs(points) === 1 && singular !== '' ? singular : plural;
}

/** Lo mismo con un programa. */
export function unitOf(program: { currency_name: string; currency_singular?: string | null }, points: number): string {
    return pointsUnit(points, program.currency_name, singularOf(program));
}

/** Por letras, no por unidades de UTF-16 (las tildes del español caben en una, pero así no depende de eso). */
const chars = (s: string): string[] => Array.from(s);

function singularWord(word: string): string {
    const lower = word.toLowerCase();
    const fixed = WORDS[lower];
    if (fixed !== undefined) return like(fixed, word);
    const l = chars(lower);
    const w = chars(word);
    const n = l.length;
    const at = (i: number): string => l[i] ?? '';
    if (n < 3 || at(n - 1) !== 's') return word;
    const before = at(n - 2);
    // «-us», «-is» y «-ss» (Plus, Bonus, Gratis, Express) y las vocales con tilde (Más, Inglés) ya son singulares.
    if (['u', 'i', 's', 'á', 'é', 'í', 'ó', 'ú'].includes(before)) return word;
    if (before === 'a' || before === 'o') return w.slice(0, -1).join('');
    if (before === 'e') {
        const upper = word.toUpperCase() === word;
        if (lower.endsWith('ones') && n > 4) return w.slice(0, -4).join('') + (upper ? 'ÓN' : 'ón');
        const prev = at(n - 3);
        const prev2 = n >= 4 ? at(n - 4) : '';
        const vowel = prev2 !== '' && VOWELS.includes(prev2);
        // «Felices» → «Feliz», pero «Dulces» → «Dulce».
        if (prev === 'c' && vowel) return w.slice(0, -3).join('') + (upper ? 'Z' : 'z');
        // Después de vocal, «-les», «-res», «-nes», «-des» y «-yes» pierden «es» (Flores, Tréboles, Dólares, Reyes);
        // «Detalles», «Verdes» o «Viajes» solo pierden la «s». Y «Rubíes» → «Rubí».
        if ((['l', 'r', 'n', 'd', 'y'].includes(prev) && vowel && n > 4) || prev === 'í' || prev === 'ú') {
            return w.slice(0, -2).join('');
        }
        return w.slice(0, -1).join('');
    }
    // Palabras en inglés terminadas en consonante y «s» (Coins, Points, Bucks).
    return w.slice(0, -1).join('');
}

/** Una palabra que reemplaza a `likeWord` con sus mayúsculas (toda en mayúsculas o con la primera). */
function like(text: string, likeWord: string): string {
    if (chars(likeWord).length > 1 && likeWord.toUpperCase() === likeWord) return text.toUpperCase();
    const first = chars(likeWord)[0] ?? '';
    return first.toUpperCase() === first ? text.charAt(0).toUpperCase() + text.slice(1) : text;
}
