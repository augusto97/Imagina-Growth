/*
 * Lo que acompaña a una gráfica de tiempo para explicar el cambio (0.33.0, R9): la serie del periodo de comparación
 * alineada por posición (el día 1 contra el día 1) y los días en que se prendió una estrategia o salió una campaña, de
 * `previous_series` y `markers` del tablero (`App\Analytics\Dashboards\TrendContext`). Funciones puras.
 */

/** Un día en que se prendió una estrategia o salió una campaña; `bucket` es el periodo de la serie donde cae. */
export interface TrendMarker {
    date: string;
    bucket: string;
    kind: 'strategy' | 'campaign';
    name: string;
}

/** Los marcadores que caen en la serie, numerados en orden (1, 2, 3…) para la gráfica y la lista de abajo. */
export function numberedMarkers(markers: TrendMarker[] | null | undefined, dates: string[]): (TrendMarker & { n: number })[] {
    const inSeries = new Set(dates);
    return (markers ?? []).filter((m) => inSeries.has(m.bucket)).map((m, i) => ({ ...m, n: i + 1 }));
}

/** El valor del periodo de comparación en la misma posición de cada punto (null si ese periodo es más corto o no hay). */
export function previousValues(length: number, previous: readonly object[] | null | undefined, metric: string): (number | null)[] {
    return Array.from({ length }, (_, i) => {
        const row = previous?.[i] as Record<string, unknown> | undefined;
        return row === undefined ? null : Number(row[metric] ?? 0);
    });
}
