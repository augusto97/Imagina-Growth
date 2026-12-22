import { isApiError } from '@/lib/api';

/** Respuestas que sí cambian lo que se ve: sin sesión, sin permiso o ya no existe (por ejemplo, el chat pasó a otra persona). */
const FINAL = [401, 403, 404, 410];

type QueryLike = { isError: boolean; data: unknown; error: unknown };

/**
 * ¿La pantalla se cambia por el error? (0.78.0) Solo si no hay nada que mostrar o si la respuesta es definitiva. Una
 * actualización que falla con lo de antes todavía en memoria no borra lo que la persona está haciendo (lo escrito, un
 * archivo listo, una nota de voz): se avisa en una línea (`StaleNotice`) y la siguiente vuelta lo trae.
 */
export function blockedByError(q: QueryLike): boolean {
    return q.isError && (q.data === undefined || (isApiError(q.error) && FINAL.includes(q.error.status)));
}

/** Se muestra lo último que llegó porque la actualización falló. */
export function showingStale(q: QueryLike): boolean {
    return q.isError && !blockedByError(q);
}
