import type { GoogleFeedOptions, ProductQuestion } from './types';

/* Preguntas de la ficha y feed para Google (0.56.0): lógica pura (se prueba con Vitest). */

/** Los límites del comando `product.qa.set` (los mismos que valida el hub). */
export const QA_LIMITS = { items: 30, question: 300, answer: 1000 } as const;

export type QaProblem = 'product' | 'question' | 'questionLong' | 'answerLong' | 'answerMissing';

/** Lo que falta para guardar (claves de i18n en reviews.questions.problems); publicar pide además la respuesta. */
export function qaProblems(d: { productId: string | null; question: string; answer: string }, publish: boolean): QaProblem[] {
    const out: QaProblem[] = [];
    if (!d.productId) out.push('product');
    const q = d.question.trim();
    if (q === '') out.push('question');
    else if (q.length > QA_LIMITS.question) out.push('questionLong');
    const a = d.answer.trim();
    if (a.length > QA_LIMITS.answer) out.push('answerLong');
    if (publish && a === '') out.push('answerMissing');
    return out;
}

/**
 * La respuesta que se propone para una pregunta del chat: el texto del primer mensaje que el negocio mandó después de
 * ese mensaje del cliente (una persona o la IA), si lo hay. Vacío si no.
 */
export function nextAnswer(messages: readonly { id: string; direction: 'in' | 'out'; text: string | null }[], messageId: string): string {
    const at = messages.findIndex((m) => m.id === messageId);
    if (at < 0) return '';
    for (let i = at + 1; i < messages.length; i++) {
        const m = messages[i];
        if (m && m.direction === 'out' && m.text && m.text.trim() !== '') return m.text.trim();
    }
    return '';
}

/** Mueve una pregunta un lugar arriba o abajo; devuelve los ids en el orden nuevo. */
export function moveQuestion(list: readonly ProductQuestion[], index: number, delta: -1 | 1): string[] {
    const ids = list.map((q) => q.id);
    const target = index + delta;
    if (target < 0 || target >= ids.length) return ids;
    const a = ids[index];
    const b = ids[target];
    if (a === undefined || b === undefined) return ids;
    ids[index] = b;
    ids[target] = a;
    return ids;
}

/**
 * El aviso honesto del feed: sin reseñas, faltan para las estrellas (Google las muestra desde 50 en total) o los
 * productos sin GTIN (Google empareja peor). `ok` cuando no hay nada que decir.
 */
export function feedNote(feed: GoogleFeedOptions): 'empty' | 'fewReviews' | 'noGtin' | 'ok' {
    if (feed.stats.reviews === 0) return 'empty';
    if (feed.stats.reviews < feed.min_for_stars) return 'fewReviews';
    if (feed.stats.with_gtin < feed.stats.products) return 'noGtin';
    return 'ok';
}
