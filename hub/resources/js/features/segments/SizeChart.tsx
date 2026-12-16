import { TrendingUp } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Area, AreaChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { formatNumber } from '@/lib/format';
import { dayLabel, sizeSeries } from './listing';
import type { SegmentSummary } from './types';

/*
 * Tamaño del grupo en el tiempo (0.61.0, a lo Klaviyo): una sola serie, línea de 2 px con área tenue, rejilla suave y
 * el cuadro del puntero con el día y la cifra. Con menos de dos días medidos, en lugar de una gráfica vacía, cuándo
 * aparece. Los datos salen de `trend` (segment_daily_counts) con sus fechas.
 */
export function SizeChart({ segment, locale }: { segment: Pick<SegmentSummary, 'trend'>; locale: string }) {
    const { t } = useTranslation();
    const data = sizeSeries(segment.trend);
    if (data.length < 2) {
        return (
            <div className="igr:flex igr:h-40 igr:flex-col igr:items-center igr:justify-center igr:gap-2 igr:rounded-lg igr:bg-muted/40 igr:text-center igr:text-support igr:text-muted-foreground">
                <TrendingUp className="igr:size-5" aria-hidden />
                <p className="igr:max-w-xs">{t('segments.detail.chartSoon')}</p>
            </div>
        );
    }
    const label = (date: string, long = false) => dayLabel(date, locale, long);

    return (
        <>
            <div className="igr:h-44" aria-hidden="true">
                <ResponsiveContainer width="100%" height="100%">
                    <AreaChart data={data} margin={{ top: 8, right: 8, bottom: 0, left: 0 }}>
                        <defs>
                            <linearGradient id="igr-segment-size" x1="0" y1="0" x2="0" y2="1">
                                <stop offset="0%" stopColor="var(--primary)" stopOpacity={0.16} />
                                <stop offset="100%" stopColor="var(--primary)" stopOpacity={0.01} />
                            </linearGradient>
                        </defs>
                        <CartesianGrid vertical={false} stroke="var(--border)" strokeWidth={1} />
                        <XAxis
                            dataKey="date"
                            tickLine={false}
                            axisLine={{ stroke: 'var(--border)' }}
                            tick={{ fill: 'var(--muted-foreground)', fontSize: 11 }}
                            tickFormatter={(d: string) => label(d)}
                            interval="preserveStartEnd"
                            minTickGap={28}
                        />
                        <YAxis
                            width={44}
                            tickLine={false}
                            axisLine={false}
                            allowDecimals={false}
                            domain={['auto', 'auto']}
                            tick={{ fill: 'var(--muted-foreground)', fontSize: 11 }}
                            tickFormatter={(v: number) => formatNumber(v, locale)}
                        />
                        <Tooltip
                            cursor={{ stroke: 'var(--border)' }}
                            isAnimationActive={false}
                            content={({ active, payload }) => {
                                const point = active ? (payload[0]?.payload as { date: string; count: number } | undefined) : undefined;
                                if (!point) {
                                    return null;
                                }
                                return (
                                    <div className="igr:rounded-md igr:border igr:bg-popover igr:px-2.5 igr:py-1.5 igr:text-xs igr:shadow-md">
                                        <p className="igr:font-medium igr:text-foreground">{label(point.date, true)}</p>
                                        <p className="igr:tabular-nums igr:text-muted-foreground">{t('segments.detail.chartPoint', { count: point.count, formatted: formatNumber(point.count, locale) })}</p>
                                    </div>
                                );
                            }}
                        />
                        <Area type="linear" dataKey="count" stroke="var(--primary)" strokeWidth={2} fill="url(#igr-segment-size)" isAnimationActive={false} dot={false} activeDot={{ r: 3.5 }} />
                    </AreaChart>
                </ResponsiveContainer>
            </div>
            <table className="igr:sr-only">
                <caption>{t('segments.detail.chartTitle')}</caption>
                <tbody>
                    {data.map((p) => (
                        <tr key={p.date}>
                            <th scope="row">{label(p.date, true)}</th>
                            <td>{formatNumber(p.count, locale)}</td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </>
    );
}
