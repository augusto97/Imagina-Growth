import { wsPath } from '@/api/queries';

/* El periodo de «Métricas» de la bandeja (0.81.0): los últimos días o unas fechas propias, con las dos incluidas. */

export type MetricsPeriod = { days: number } | { from: string; to: string };

export const METRIC_DAYS = [7, 30, 90] as const;
/** Lo más largo que acepta el hub (`InboxController::MAX_METRIC_DAYS`). */
export const MAX_METRIC_DAYS = 400;

export function metricsQuery(period: MetricsPeriod): string {
    return 'days' in period ? `days=${period.days}` : `from=${period.from}&to=${period.to}`;
}

export function metricsExportUrl(ws: string, period: MetricsPeriod): string {
    return `${wsPath(ws)}/inbox/metrics/export?${metricsQuery(period)}`;
}

const DAY = /^\d{4}-\d{2}-\d{2}$/;

/** Por qué no se pueden pedir esas fechas: falta una, están al revés o son demasiados días. */
export function rangeProblem(from: string, to: string): 'missing' | 'order' | 'long' | null {
    if (!DAY.test(from) || !DAY.test(to)) return 'missing';
    if (from > to) return 'order';
    const days = Math.round((Date.parse(to) - Date.parse(from)) / 86_400_000) + 1;
    return days > MAX_METRIC_DAYS ? 'long' : null;
}

/** Los últimos `days` días hasta hoy, para empezar a elegir desde lo que ya se ve. */
export function lastDays(today: string, days: number): { from: string; to: string } {
    const from = new Date(`${today}T12:00:00Z`);
    from.setUTCDate(from.getUTCDate() - (days - 1));
    return { from: from.toISOString().slice(0, 10), to: today };
}

/** Lo que «Métricas» deja en la dirección (0.88.0): el periodo y qué se ve en «Calidad». Al volver de un chat, todo sigue como estaba. */
export const METRICS_PARAMS = ['dias', 'desde', 'hasta', 'ver', 'persona', 'sobre', 'bajas', 'lista'] as const;

/** El periodo que dice la dirección; sin uno que sirva, los últimos 30 días. */
export function periodFrom(params: URLSearchParams): MetricsPeriod {
    const [from, to] = [params.get('desde') ?? '', params.get('hasta') ?? ''];
    if (rangeProblem(from, to) === null) return { from, to };
    const days = Number(params.get('dias'));
    return { days: METRIC_DAYS.find((d) => d === days) ?? 30 };
}

export function withPeriod(params: URLSearchParams, period: MetricsPeriod): URLSearchParams {
    const next = new URLSearchParams(params);
    for (const name of ['dias', 'desde', 'hasta']) next.delete(name);
    if ('from' in period) {
        next.set('desde', period.from);
        next.set('hasta', period.to);
    } else if (period.days !== 30) {
        next.set('dias', String(period.days));
    }
    return next;
}
