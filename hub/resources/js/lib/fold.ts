/*
 * Eventos del sistema plegados (0.19.0, competencia-experiencia.md §3 #28): en el chat y en la actividad del contacto,
 * tres o más eventos del sistema seguidos (asignaciones, cambios de estado, grupos…) se ven como una sola línea
 * «3 eventos del sistema» que se abre con un toque. Lo que escribe la gente nunca se pliega.
 */

/** Desde cuántos eventos seguidos se pliegan. */
export const FOLD_MIN = 3;

/** `open`: la persona la abrió (se ven los eventos, con «Ocultar»). */
export type Folded<T> = { type: 'item'; item: T } | { type: 'fold'; id: string; items: T[]; open: boolean };

/**
 * Junta las corridas de eventos del sistema. `split` corta una corrida (p. ej. cuando cambia el día: la línea del día
 * no se esconde). `open`: las corridas que la persona abrió (por su id, el del primer evento).
 */
export function foldRuns<T>(
    items: readonly T[],
    opts: { isSystem: (item: T) => boolean; id: (item: T) => string; split?: (prev: T, next: T) => boolean; open?: ReadonlySet<string>; min?: number },
): Folded<T>[] {
    const min = opts.min ?? FOLD_MIN;
    const out: Folded<T>[] = [];
    let run: T[] = [];
    const flush = () => {
        const first = run[0];
        if (first !== undefined && run.length >= min) {
            out.push({ type: 'fold', id: opts.id(first), items: run, open: opts.open?.has(opts.id(first)) ?? false });
        } else {
            for (const item of run) out.push({ type: 'item', item });
        }
        run = [];
    };
    for (const item of items) {
        if (!opts.isSystem(item)) {
            flush();
            out.push({ type: 'item', item });
            continue;
        }
        const last = run[run.length - 1];
        if (last !== undefined && opts.split?.(last, item)) flush();
        run.push(item);
    }
    flush();
    return out;
}
