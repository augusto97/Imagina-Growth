import { fold } from './commandSearch';

/**
 * «¿Buscabas esto?» en la página 404 (0.59.0): las pantallas cuyo nombre, dirección o palabras de antes se parecen a lo
 * que quedó en la dirección («facturas» → «Plan y facturación», «conversacion» → «Conversaciones»). Puro: la página le
 * pasa las entradas del menú que la persona puede abrir.
 */
export interface PageCandidate {
    key: string;
    label: string;
    /** La dirección dentro del espacio de trabajo (`paginas-de-captura`, `en-el-sitio/cotizador`). */
    to: string;
    /** Los nombres de antes y otras palabras con que se encuentra en ⌘K. */
    keywords?: string;
}

/** La parte de la dirección que se buscaba: lo que va después de /w/{espacio}/, sin la consulta. */
export function missingPath(pathname: string): string {
    return pathname
        .replace(/[?#].*$/, '')
        .replace(/^\/w\/[^/]+/, '')
        .replace(/^\/+|\/+$/g, '');
}

function tokens(text: string): string[] {
    return fold(text)
        .split(/[^a-z0-9]+/)
        .filter((w) => w.length >= 3);
}

function commonPrefix(a: string, b: string): number {
    let i = 0;
    while (i < a.length && i < b.length && a[i] === b[i]) i++;
    return i;
}

/** Qué tan parecida es una palabra escrita a una de la pantalla: 0 si nada, 1 si es igual. */
function wordLikeness(typed: string, word: string): number {
    if (typed === word) return 1;
    const shared = commonPrefix(typed, word);
    // Una empieza con la otra («contacto» y «contactos») o comparten la raíz («facturas» y «facturacion»).
    if (shared >= Math.min(typed.length, word.length) && shared >= 4) return 0.9;
    // Casi toda la palabra más corta: «facturas» y «facturacion» sí; «conversacion» y «conversiones», no.
    if (shared >= 4 && shared >= Math.min(typed.length, word.length) - 2) return 0.6;
    return 0;
}

/** Hasta `limit` pantallas parecidas, de la más a la menos parecida. */
export function suggestPages(pathname: string, candidates: readonly PageCandidate[], limit = 3): PageCandidate[] {
    const typed = tokens(missingPath(pathname).split('/').pop() ?? '');
    if (typed.length === 0) return [];
    const scored = candidates.map((c) => {
        const own = [...tokens(c.label), ...tokens(c.to.replace(/[/-]/g, ' '))];
        const extra = tokens(c.keywords ?? '');
        let score = 0;
        for (const t of typed) {
            const best = Math.max(0, ...own.map((w) => wordLikeness(t, w)), ...extra.map((w) => wordLikeness(t, w) * 0.8));
            score += best;
        }
        return { c, score: score / typed.length };
    });
    return scored
        .filter((s) => s.score >= 0.6)
        .sort((a, b) => b.score - a.score)
        .slice(0, limit)
        .map((s) => s.c);
}
