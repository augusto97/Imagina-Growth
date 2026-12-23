import { useMemo } from 'react';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatChange, formatDate, formatEstimate, formatMoney, formatNumber, formatPercent, formatPoints, tightCurrency } from '@/lib/format';
import type { Granularity, MetricUnit } from './api';

/**
 * Formatos de los tableros con la configuración regional, la moneda y la zona del espacio de trabajo. `date` recibe un día
 * suelto («2026-12-22») o un momento («2026-12-23T02:30:00Z»), que pasa al día del negocio.
 */
export function makeFormatters(locale: string, currency: string, timeZone = 'UTC') {
    const compact = (value: number, style: 'currency' | 'decimal') => {
        try {
            return tightCurrency(new Intl.NumberFormat(locale, { notation: 'compact', maximumFractionDigits: 1, ...(style === 'currency' ? { style, currency } : {}) }).format(value));
        } catch {
            return formatNumber(value, locale);
        }
    };
    const day = (ymd: string, options: Intl.DateTimeFormatOptions) => {
        const date = new Date(`${ymd.slice(0, 10)}T12:00:00Z`);
        return Number.isNaN(date.getTime()) ? ymd : new Intl.DateTimeFormat(locale, { timeZone: 'UTC', ...options }).format(date);
    };
    const fmt = {
        locale,
        currency,
        money: (v: number | string | null | undefined) => (v === null || v === undefined ? '—' : formatMoney(v, currency, locale)),
        number: (v: number | null | undefined) => (v === null || v === undefined ? '—' : formatNumber(v, locale)),
        decimal: (v: number | null | undefined, digits = 1) => (v === null || v === undefined ? '—' : new Intl.NumberFormat(locale, { maximumFractionDigits: digits }).format(v)),
        percent: (v: number | null | undefined, digits = 1) => (v === null || v === undefined ? '—' : formatPercent(v, locale, digits)),
        /** Un cambio con su signo («+12%», «−42%»), y el de una tasa en puntos («−23,8», con `common.changePoints`). */
        change: (ratio: number, digits = 0) => formatChange(ratio, locale, digits),
        points: (points: number, digits = 2) => formatPoints(points, locale, digits),
        compactMoney: (v: number) => compact(v, 'currency'),
        /** Un estimado redondo («$2,3 M», R13): la pantalla lo dice con «unos» (`common.about`). */
        estimate: (v: number | string | null | undefined) => (v === null || v === undefined ? '—' : formatEstimate(v, currency, locale)),
        compactNumber: (v: number) => compact(v, 'decimal'),
        /** Etiqueta del periodo de una serie según su granularidad. */
        bucket: (ymd: string, granularity: Granularity) =>
            granularity === 'month' ? day(ymd, { month: 'short', year: 'numeric' }) : day(ymd, { day: 'numeric', month: 'short' }),
        date: (value: string | null | undefined) =>
            !value ? '—' : value.length > 10 ? formatDate(value, locale, timeZone) : day(value, { day: 'numeric', month: 'short', year: 'numeric' }),
        /** Un tramo en palabras: «1 a 22 de dic de 2026», «28 de nov al 22 de dic». Sin año solo cuando ya se dijo al lado. */
        range: (from: string, to: string, year = true) => {
            const options: Intl.DateTimeFormatOptions = { timeZone: 'UTC', day: 'numeric', month: 'short', ...(year ? { year: 'numeric' } : {}) };
            const [a, b] = [new Date(`${from.slice(0, 10)}T12:00:00Z`), new Date(`${to.slice(0, 10)}T12:00:00Z`)];
            return Number.isNaN(a.getTime()) || Number.isNaN(b.getTime()) || a > b ? `${from} – ${to}` : new Intl.DateTimeFormat(locale, options).formatRange(a, b);
        },
        month: (ym: string) => day(`${ym.slice(0, 7)}-01`, { month: 'short', year: 'numeric' }),
        byUnit: (unit: MetricUnit, v: number | null | undefined) => (unit === 'money' ? fmt.money(v) : unit === 'ratio' ? fmt.percent(v, 2) : fmt.number(v)),
    };
    return fmt;
}

export type Formatters = ReturnType<typeof makeFormatters>;

export function useFormatters(currency?: string): Formatters {
    const { workspace } = useWorkspace();
    const cur = currency ?? workspace.currency;
    return useMemo(() => makeFormatters(workspace.locale, cur, workspace.timezone), [workspace.locale, cur, workspace.timezone]);
}

/** Cambio relativo (o en puntos para tasas). null si no hay base de comparación. */
export function delta(current: number | null | undefined, previous: number | null | undefined, unit: MetricUnit): number | null {
    if (current === null || current === undefined || previous === null || previous === undefined) {
        return null;
    }
    if (unit === 'ratio') {
        return current - previous;
    }
    return previous === 0 ? null : (current - previous) / Math.abs(previous);
}
