/*
 * «Cómo va el mes» en «Generado este mes» del Inicio (0.61.0): lo generado este mes acumulado día por día contra el mes
 * pasado completo, de `money.daily` (`HomeOverview::moneyDaily`, la misma regla que la cifra). Funciones puras para la
 * gráfica en SVG (sin Recharts: el Inicio pinta primero) y la frase de debajo.
 */

export interface MoneyDaily {
    /** Lo generado cada día de este mes, del día 1 a hoy. */
    current: number[];
    /** Lo generado cada día del mes pasado completo. */
    previous: number[];
    days_in_month: number;
}

/** La suma acumulada de una serie (el día 3 es lo de los días 1, 2 y 3). */
export function cumulative(values: readonly number[]): number[] {
    let acc = 0;
    return values.map((v) => (acc += Number.isFinite(v) ? v : 0));
}

export interface MonthPace {
    current: number[];
    previous: number[];
    /** Los días del eje: el mayor entre este mes y el pasado. */
    days: number;
    /** Hoy (el último día con dato de este mes), contado desde 1. */
    today: number;
    /** Lo generado hasta ahora y lo que llevaba el mes pasado a esta misma hora (la cifra de la flecha). */
    soFar: number;
    sameStretchLastMonth: number;
    /** El mes pasado completo. */
    lastMonth: number;
    /** El tope del eje vertical (con aire arriba). */
    max: number;
    /** Más que el mes pasado a esta altura, menos o igual (±2 %). */
    trend: 'ahead' | 'behind' | 'even';
}

/**
 * Lo que dibuja la gráfica; null si no hay nada que comparar (ni este mes ni el pasado generaron).
 *
 * `sameStretch` es lo del mes pasado hasta la misma hora (`money.previous.total`), la cifra con la que se compara la flecha
 * de la tarjeta: con el día completo del mes pasado, a las 9 de la mañana la frase decía «vas por debajo» junto a una
 * flecha de +50 % (0.84.0).
 */
export function monthPace(daily: MoneyDaily | null | undefined, sameStretch: number | null = null): MonthPace | null {
    if (!daily || (daily.current.length === 0 && daily.previous.length === 0)) {
        return null;
    }
    const current = cumulative(daily.current);
    const previous = cumulative(daily.previous);
    const soFar = current.at(-1) ?? 0;
    const lastMonth = previous.at(-1) ?? 0;
    if (soFar <= 0 && lastMonth <= 0) {
        return null;
    }
    const today = Math.max(1, current.length);
    const sameStretchLastMonth = sameStretch ?? previous[Math.min(today, previous.length) - 1] ?? 0;
    const diff = soFar - sameStretchLastMonth;
    const even = sameStretchLastMonth > 0 ? Math.abs(diff) / sameStretchLastMonth < 0.02 : soFar === 0;
    return {
        current,
        previous,
        days: Math.max(daily.days_in_month, previous.length, current.length, 1),
        today,
        soFar,
        sameStretchLastMonth,
        lastMonth,
        max: Math.max(soFar, lastMonth) * 1.12 || 1,
        trend: even ? 'even' : diff > 0 ? 'ahead' : 'behind',
    };
}

/** Las coordenadas de una serie acumulada en un lienzo de `width`×`height` (el día 1 a la izquierda, 0 abajo). */
export function pacePoints(values: readonly number[], pace: Pick<MonthPace, 'days' | 'max'>, width: number, height: number): [number, number][] {
    const step = pace.days > 1 ? width / (pace.days - 1) : 0;
    return values.map((v, i) => [round(i * step), round(height - (Math.max(0, v) / pace.max) * height)]);
}

/** El trazo de una línea por esos puntos («M x y L x y …»); vacío sin puntos. */
export function linePath(points: readonly [number, number][]): string {
    return points.map(([x, y], i) => `${i === 0 ? 'M' : 'L'}${x} ${y}`).join(' ');
}

/** El área bajo la línea, cerrada contra el eje de abajo. */
export function areaPath(points: readonly [number, number][], height: number): string {
    if (points.length === 0) {
        return '';
    }
    const first = points[0] as [number, number];
    const last = points[points.length - 1] as [number, number];
    return `${linePath(points)} L${last[0]} ${height} L${first[0]} ${height} Z`;
}

/** El día (desde 1) bajo el puntero en `x`, dentro del mes. */
export function dayAt(x: number, width: number, days: number): number {
    if (days <= 1 || width <= 0) {
        return 1;
    }
    return Math.min(days, Math.max(1, Math.round((x / width) * (days - 1)) + 1));
}

function round(n: number): number {
    return Math.round(n * 10) / 10;
}
