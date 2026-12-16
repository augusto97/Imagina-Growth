/*
 * El dinero que generó la plataforma en Resultados (0.61.0): la serie por día, semana o mes repartida en capas (chats,
 * flujos, campañas y lo demás) de `generated_series` (`MoneyGenerated::series`, la misma regla que la cifra) y el periodo
 * de comparación de `generated_previous`, alineado por posición. Funciones puras para la gráfica, la barra de
 * composición y la comparación junto a la cifra.
 */

export const MONEY_LAYERS = ['chats', 'flows', 'campaigns', 'other'] as const;
export type MoneyLayer = (typeof MONEY_LAYERS)[number];

/**
 * El color de cada capa en la paleta categórica (`theme.series`), en orden fijo y siempre el mismo para la misma capa:
 * los chats con el índigo de marca, después los flujos, las campañas y lo demás (skill dataviz: el color sigue a la
 * entidad, nunca a su puesto).
 */
export const LAYER_COLOR: Record<MoneyLayer, number> = { chats: 0, flows: 1, campaigns: 2, other: 3 };

export interface GeneratedPoint {
    date: string;
    total: number;
    orders: number;
    chats: number;
    flows: number;
    campaigns: number;
    other: number;
}

export interface GeneratedRow extends GeneratedPoint {
    /** Lo generado en la misma posición del periodo de comparación (null si no hay o ese periodo es más corto). */
    previous: number | null;
}

/** Une la serie con el periodo de comparación (el día 1 contra el día 1). */
export function generatedRows(series: readonly GeneratedPoint[] | null | undefined, previous: readonly { date: string; total: number }[] | null | undefined): GeneratedRow[] {
    return (series ?? []).map((row, i) => {
        const before = previous?.[i];
        return { ...row, previous: before === undefined ? null : before.total };
    });
}

export interface LayerShare {
    key: MoneyLayer;
    value: number;
    /** Parte del total, de 0 a 1. */
    share: number;
}

/** Cuánto aportó cada capa en el periodo (solo las que aportaron algo), en el orden fijo de las capas. */
export function layerShares(series: readonly GeneratedPoint[] | null | undefined): LayerShare[] {
    const sums = MONEY_LAYERS.map((key) => ({ key, value: (series ?? []).reduce((acc, row) => acc + (row[key] || 0), 0) }));
    const total = sums.reduce((acc, s) => acc + s.value, 0);
    return sums.filter((s) => s.value > 0).map((s) => ({ ...s, share: total > 0 ? s.value / total : 0 }));
}

/** La capa que más aportó (para la frase de la gráfica), o null si nada generó. */
export function topLayer(series: readonly GeneratedPoint[] | null | undefined): LayerShare | null {
    return [...layerShares(series)].sort((a, b) => b.value - a.value)[0] ?? null;
}

export type MoneyChange = { kind: 'up' | 'down' | 'flat'; pct: number } | { kind: 'new' } | { kind: 'none' };

/**
 * La comparación junto a la cifra: sube, baja o igual (con el porcentaje); `new` cuando el periodo anterior no generó
 * nada y este sí (en vez de un «$0» suelto); `none` sin comparación o sin nada en ninguno de los dos.
 */
export function moneyChange(total: number, previous: number | null | undefined): MoneyChange {
    if (previous === null || previous === undefined) {
        return { kind: 'none' };
    }
    if (previous <= 0) {
        return total > 0 ? { kind: 'new' } : { kind: 'none' };
    }
    const pct = (total - previous) / previous;
    if (Math.abs(pct) < 0.005) {
        return { kind: 'flat', pct: 0 };
    }
    return { kind: pct > 0 ? 'up' : 'down', pct: Math.abs(pct) };
}

/** Hay algo que dibujar: al menos un periodo de la serie (o de la comparación) con dinero generado. */
export function hasGeneratedSeries(rows: readonly GeneratedRow[]): boolean {
    return rows.some((r) => r.total > 0 || (r.previous ?? 0) > 0);
}

/** Lo generado por venta con ayuda (el ticket de lo que trajo la plataforma), o null sin ventas. */
export function perSale(total: number, orders: number): number | null {
    return orders > 0 ? total / orders : null;
}
