import type { SegmentSummary } from './types';

/*
 * «Calculando…» (0.61.0). Un grupo dinámico sin su primer cálculo todavía no tiene cifras (nada de ceros que parecen
 * datos). Antes la lista no se volvía a pedir: aunque el cálculo terminara, la tarjeta seguía en «Calculando…» hasta
 * recargar la página. Ahora la lista y el detalle se refrescan solos mientras haya alguno pendiente (el hub, además,
 * vuelve a encolar el cálculo que se perdió al abrirlos). Lógica pura, probada en computing.test.ts.
 */

type Computable = Pick<SegmentSummary, 'kind' | 'last_computed_at'> & { updated_at?: string | null };

/** Rápido los primeros dos minutos (un grupo nuevo tarda segundos) y después cada 30 s, sin parar. */
export const FAST_POLL_MS = 4_000;
export const SLOW_POLL_MS = 30_000;
export const FAST_WINDOW_MS = 2 * 60_000;
/** Desde cuándo un cálculo «tarda más de lo normal» (y se dice). */
export const SLOW_AFTER_MS = 3 * 60_000;

export function isComputing(s: Computable): boolean {
    return s.kind === 'dynamic' && s.last_computed_at === null;
}

/** Cuánto lleva esperando (desde su último cambio); sin fecha, 0. */
export function waitingMs(s: Computable, now: number): number {
    const at = s.updated_at ? Date.parse(s.updated_at) : Number.NaN;
    return Number.isFinite(at) ? Math.max(0, now - at) : 0;
}

/** Cada cuánto volver a pedir la lista (o el detalle): false si ninguno está calculándose. */
export function pollInterval(segments: readonly Computable[] | undefined, now: number): number | false {
    const pending = (segments ?? []).filter(isComputing);
    if (pending.length === 0) {
        return false;
    }
    const newest = Math.min(...pending.map((s) => waitingMs(s, now)));
    return newest < FAST_WINDOW_MS ? FAST_POLL_MS : SLOW_POLL_MS;
}

/** ¿Lleva tanto que vale la pena decir que tarda más de lo normal? */
export function isSlow(s: Computable, now: number): boolean {
    return isComputing(s) && waitingMs(s, now) >= SLOW_AFTER_MS;
}
