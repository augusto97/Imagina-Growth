import type { ReactNode } from 'react';
import { Area, Bar, BarChart, CartesianGrid, ComposedChart, Line, LineChart, ReferenceLine, ResponsiveContainer, Tooltip as RTooltip, XAxis, YAxis } from 'recharts';
import type { TooltipContentProps } from 'recharts';
import type { Granularity, MetricUnit } from '../api';
import type { Formatters } from '../format';
import { useChartTheme } from '../theme';
import type { TrendMarker } from '../trend';
import { previousValues } from '../trend';
import { Legend, LegendKey } from './charts-lite';

/*
 * Las gráficas hechas con Recharts (≈117 kB gzip). Nunca se importan directo: `charts.tsx` las carga perezosas para que
 * la pantalla pinte primero sus cifras y la gráfica llegue después en su propio chunk (docs/rendimiento.md §7.1, 3).
 * Skill dataviz: marcas finas, una sola escala, cuadrícula tenue, leyenda desde 2 series y tooltip al pasar el mouse.
 */

function axisFormatter(fmt: Formatters, unit: MetricUnit) {
    return (v: number) => (unit === 'money' ? fmt.compactMoney(v) : unit === 'ratio' ? fmt.percent(v, 0) : fmt.compactNumber(v));
}

function TooltipBox({
    title,
    rows,
    notes,
}: {
    title: ReactNode;
    rows: { label: ReactNode; value: ReactNode; color?: string; dashed?: boolean }[];
    notes?: ReactNode[];
}) {
    return (
        <div className="igr:min-w-36 igr:max-w-72 igr:rounded-md igr:border igr:bg-popover igr:px-2.5 igr:py-2 igr:text-caption igr:text-popover-foreground igr:shadow-md">
            <p className="igr:mb-1 igr:font-medium">{title}</p>
            {rows.map((r, i) => (
                <div key={i} className="igr:flex igr:items-center igr:justify-between igr:gap-4">
                    <span className="igr:flex igr:items-center igr:gap-1.5 igr:text-muted-foreground">
                        {r.color ? r.dashed ? <LegendKey color={r.color} kind="dashed" /> : <span className="igr:size-2 igr:rounded-full" style={{ background: r.color }} /> : null}
                        {r.label}
                    </span>
                    <span className="igr:font-medium igr:tabular-nums">{r.value}</span>
                </div>
            ))}
            {notes && notes.length > 0 ? (
                <ul className="igr:mt-1.5 igr:space-y-0.5 igr:border-t igr:pt-1.5 igr:text-muted-foreground">
                    {notes.map((n, i) => (
                        <li key={i}>{n}</li>
                    ))}
                </ul>
            ) : null}
        </div>
    );
}

/**
 * Serie de tiempo de una métrica. Por día, columnas (un día sin ventas es una columna vacía, no una montaña entre dos
 * días); por semana o mes, línea recta de 2px con área tenue. Desde la 0.33.0 (R9) explica el cambio: el periodo de
 * comparación va punteado y gris en la misma escala (`previous`, alineado por posición) y cada estrategia prendida o
 * campaña enviada es una línea vertical tenue con su número arriba (`markers`, ya numerados; la lista con su texto va
 * debajo, en `charts.tsx`). El cuadro del puntero dice la cifra, la del periodo anterior y lo que pasó ese día.
 */
export function TrendChart<T extends { date: string }>({
    data,
    metric,
    label,
    unit,
    granularity,
    fmt,
    height = 240,
    previous,
    previousLabel,
    markers,
    variant,
    markerText,
}: {
    data: T[];
    metric: keyof T & string;
    label: string;
    unit: MetricUnit;
    granularity: Granularity;
    fmt: Formatters;
    height?: number;
    /** La serie del periodo de comparación (las mismas columnas), alineada por posición. */
    previous?: (Partial<T> & { date: string })[] | null;
    previousLabel?: string;
    markers?: (TrendMarker & { n: number })[];
    /** Columnas o línea; por defecto columnas por día y línea por semana o mes. */
    variant?: 'bars' | 'line';
    /** El texto de un marcador en el cuadro del puntero. */
    markerText?: (marker: TrendMarker) => string;
}) {
    const theme = useChartTheme();
    const color = theme.series[0] ?? '#2a78d6';
    const id = `fill-${metric}`;
    const bars = (variant ?? (granularity === 'day' ? 'bars' : 'line')) === 'bars';
    const before = previous ? previousValues(data.length, previous, metric) : null;
    const hasPrevious = before !== null && before.some((v) => v !== null);
    const rows = data.map((row, i) => ({ ...row, igrValue: Number(row[metric]), igrPrevious: before?.[i] ?? null, igrIndex: i }));
    type Row = (typeof rows)[number];
    const marks = markers ?? [];
    const byBucket = new Map<string, (TrendMarker & { n: number })[]>();
    for (const m of marks) {
        byBucket.set(m.bucket, [...(byBucket.get(m.bucket) ?? []), m]);
    }
    const legend = hasPrevious
        ? [
              { label, color, kind: bars ? ('rect' as const) : ('line' as const) },
              { label: previousLabel ?? '', color: theme.muted, kind: 'dashed' as const },
          ]
        : null;
    return (
        <div>
            {legend ? <Legend items={legend} /> : null}
            <div style={{ height }} role="img" aria-label={label}>
                <ResponsiveContainer width="100%" height="100%">
                    <ComposedChart data={rows} margin={{ top: marks.length > 0 ? 18 : 8, right: 8, bottom: 0, left: 0 }} barCategoryGap="20%">
                        <defs>
                            <linearGradient id={id} x1="0" y1="0" x2="0" y2="1">
                                <stop offset="0%" stopColor={color} stopOpacity={0.12} />
                                <stop offset="100%" stopColor={color} stopOpacity={0.02} />
                            </linearGradient>
                        </defs>
                        <CartesianGrid vertical={false} stroke={theme.grid} strokeWidth={1} />
                        <XAxis
                            dataKey="date"
                            tickFormatter={(v: string) => fmt.bucket(v, granularity)}
                            tick={{ fill: theme.muted, fontSize: 11 }}
                            tickLine={false}
                            axisLine={{ stroke: theme.axis }}
                            minTickGap={24}
                        />
                        <YAxis tickFormatter={axisFormatter(fmt, unit)} tick={{ fill: theme.muted, fontSize: 11 }} tickLine={false} axisLine={false} width={64} />
                        <RTooltip
                            cursor={bars ? { fill: theme.grid, opacity: 0.5 } : { stroke: theme.axis, strokeWidth: 1 }}
                            isAnimationActive={false}
                            content={(props: TooltipContentProps) => {
                                const row = props.payload[0]?.payload as Row | undefined;
                                if (!props.active || row === undefined) return null;
                                const prevRow = previous?.[row.igrIndex];
                                const lines: { label: ReactNode; value: ReactNode; color?: string; dashed?: boolean }[] = [{ label, value: fmt.byUnit(unit, row.igrValue), color }];
                                if (hasPrevious && row.igrPrevious !== null) {
                                    lines.push({
                                        label: prevRow ? `${previousLabel ?? ''} (${fmt.bucket(prevRow.date, granularity)})` : (previousLabel ?? ''),
                                        value: fmt.byUnit(unit, row.igrPrevious),
                                        color: theme.muted,
                                        dashed: true,
                                    });
                                }
                                const notes = (byBucket.get(row.date) ?? []).map((m) => `${m.n}. ${markerText ? markerText(m) : m.name}`);
                                return <TooltipBox title={fmt.bucket(row.date, granularity)} rows={lines} notes={notes} />;
                            }}
                        />
                        {[...byBucket.entries()].map(([bucket, list]) => (
                            <ReferenceLine
                                key={bucket}
                                x={bucket}
                                stroke={theme.axis}
                                strokeWidth={1}
                                label={{ value: list.map((m) => m.n).join(','), position: 'top', fill: theme.muted, fontSize: 10, fontWeight: 600 }}
                            />
                        ))}
                        {bars ? (
                            <Bar dataKey="igrValue" name={label} fill={color} radius={[4, 4, 0, 0]} maxBarSize={24} isAnimationActive={false} />
                        ) : (
                            <Area
                                type="linear"
                                dataKey="igrValue"
                                name={label}
                                stroke={color}
                                strokeWidth={2}
                                strokeLinejoin="round"
                                strokeLinecap="round"
                                fill={`url(#${id})`}
                                dot={false}
                                activeDot={{ r: 4, strokeWidth: 2, stroke: theme.surface }}
                                isAnimationActive={false}
                            />
                        )}
                        {hasPrevious ? (
                            <Line
                                type="linear"
                                dataKey="igrPrevious"
                                name={previousLabel}
                                stroke={theme.muted}
                                strokeWidth={1.5}
                                strokeDasharray="4 4"
                                dot={false}
                                activeDot={false}
                                connectNulls={false}
                                isAnimationActive={false}
                            />
                        ) : null}
                    </ComposedChart>
                </ResponsiveContainer>
            </div>
        </div>
    );
}

/** Barras apiladas de 2 o 3 series sobre el tiempo (p. ej. pedidos nuevos y recurrentes). */
export function StackedBars<T extends { date: string }>({
    data,
    series,
    unit,
    granularity,
    fmt,
    height = 240,
    ariaLabel,
}: {
    data: T[];
    series: { key: keyof T & string; label: string }[];
    unit: MetricUnit;
    granularity: Granularity;
    fmt: Formatters;
    height?: number;
    ariaLabel: string;
}) {
    const theme = useChartTheme();
    const colors = series.map((_, i) => theme.series[i] ?? theme.muted);
    return (
        <div>
            <Legend items={series.map((s, i) => ({ label: s.label, color: colors[i] ?? theme.muted }))} />
            <div style={{ height }} role="img" aria-label={ariaLabel}>
                <ResponsiveContainer width="100%" height="100%">
                    <BarChart data={data} margin={{ top: 4, right: 8, bottom: 0, left: 0 }} barCategoryGap="20%">
                        <CartesianGrid vertical={false} stroke={theme.grid} />
                        <XAxis
                            dataKey="date"
                            tickFormatter={(v: string) => fmt.bucket(v, granularity)}
                            tick={{ fill: theme.muted, fontSize: 11 }}
                            tickLine={false}
                            axisLine={{ stroke: theme.axis }}
                            minTickGap={16}
                        />
                        <YAxis tickFormatter={axisFormatter(fmt, unit)} tick={{ fill: theme.muted, fontSize: 11 }} tickLine={false} axisLine={false} width={64} />
                        <RTooltip
                            cursor={{ fill: theme.grid, opacity: 0.5 }}
                            content={(props: TooltipContentProps) => {
                                const row = props.payload[0]?.payload as T | undefined;
                                if (!props.active || row === undefined) return null;
                                return (
                                    <TooltipBox
                                        title={fmt.bucket(row.date, granularity)}
                                        rows={series.map((s, i) => ({ label: s.label, value: fmt.byUnit(unit, Number(row[s.key])), color: colors[i] }))}
                                    />
                                );
                            }}
                        />
                        {series.map((s, i) => (
                            <Bar
                                key={s.key}
                                dataKey={(row: T) => Number(row[s.key])}
                                name={s.label}
                                stackId="a"
                                fill={colors[i]}
                                stroke={theme.surface}
                                strokeWidth={1}
                                radius={i === series.length - 1 ? [4, 4, 0, 0] : 0}
                                isAnimationActive={false}
                            />
                        ))}
                    </BarChart>
                </ResponsiveContainer>
            </div>
        </div>
    );
}

/**
 * Barras apiladas por capa con el total del periodo de comparación punteado encima (0.61.0, el dinero que generó la
 * plataforma en Resultados): cada capa con su color fijo (`series[].color`), 2 px de superficie entre segmentos, la
 * línea gris punteada del periodo anterior en la misma escala y el cuadro del puntero con cada capa, el total y lo de
 * antes. La leyenda va arriba (dos o más series).
 */
export function LayeredBars<T extends { date: string }>({
    data,
    series,
    previous,
    previousLabel,
    totalLabel,
    unit,
    granularity,
    fmt,
    height = 240,
    ariaLabel,
}: {
    data: T[];
    series: { key: keyof T & string; label: string; color: string }[];
    /** El total del periodo de comparación en la misma posición (null donde no hay). */
    previous?: (number | null)[] | null;
    previousLabel?: string;
    totalLabel: string;
    unit: MetricUnit;
    granularity: Granularity;
    fmt: Formatters;
    height?: number;
    ariaLabel: string;
}) {
    const theme = useChartTheme();
    const hasPrevious = previous !== null && previous !== undefined && previous.some((v) => v !== null && v > 0);
    const rows = data.map((row, i) => ({ ...row, igrPrevious: hasPrevious ? (previous[i] ?? null) : null }));
    type Row = (typeof rows)[number];
    const legend = [
        ...series.map((s) => ({ label: s.label, color: s.color })),
        ...(hasPrevious ? [{ label: previousLabel ?? '', color: theme.muted, kind: 'dashed' as const }] : []),
    ];
    return (
        <div>
            {legend.length > 1 ? <Legend items={legend} /> : null}
            <div style={{ height }} role="img" aria-label={ariaLabel}>
                <ResponsiveContainer width="100%" height="100%">
                    <ComposedChart data={rows} margin={{ top: 8, right: 8, bottom: 0, left: 0 }} barCategoryGap="22%">
                        <CartesianGrid vertical={false} stroke={theme.grid} />
                        <XAxis
                            dataKey="date"
                            tickFormatter={(v: string) => fmt.bucket(v, granularity)}
                            tick={{ fill: theme.muted, fontSize: 11 }}
                            tickLine={false}
                            axisLine={{ stroke: theme.axis }}
                            minTickGap={20}
                        />
                        <YAxis tickFormatter={axisFormatter(fmt, unit)} tick={{ fill: theme.muted, fontSize: 11 }} tickLine={false} axisLine={false} width={64} />
                        <RTooltip
                            cursor={{ fill: theme.grid, opacity: 0.5 }}
                            isAnimationActive={false}
                            content={(props: TooltipContentProps) => {
                                const row = props.payload[0]?.payload as Row | undefined;
                                if (!props.active || row === undefined) return null;
                                const parts = series
                                    .filter((s) => Number(row[s.key]) > 0)
                                    .map((s) => ({ label: s.label, value: fmt.byUnit(unit, Number(row[s.key])), color: s.color }));
                                const total = series.reduce((acc, s) => acc + (Number(row[s.key]) || 0), 0);
                                const lines: { label: ReactNode; value: ReactNode; color?: string; dashed?: boolean }[] = [...parts, { label: totalLabel, value: fmt.byUnit(unit, total) }];
                                if (hasPrevious && row.igrPrevious !== null) {
                                    lines.push({ label: previousLabel ?? '', value: fmt.byUnit(unit, row.igrPrevious), color: theme.muted, dashed: true });
                                }
                                return <TooltipBox title={fmt.bucket(row.date, granularity)} rows={lines} />;
                            }}
                        />
                        {series.map((s, i) => (
                            <Bar
                                key={s.key}
                                dataKey={(row: Row) => Number(row[s.key]) || 0}
                                name={s.label}
                                stackId="money"
                                fill={s.color}
                                stroke={theme.surface}
                                strokeWidth={1}
                                radius={i === series.length - 1 ? [4, 4, 0, 0] : 0}
                                maxBarSize={28}
                                isAnimationActive={false}
                            />
                        ))}
                        {hasPrevious ? (
                            <Line
                                type="linear"
                                dataKey="igrPrevious"
                                name={previousLabel}
                                stroke={theme.muted}
                                strokeWidth={1.5}
                                strokeDasharray="4 4"
                                dot={false}
                                activeDot={false}
                                connectNulls={false}
                                isAnimationActive={false}
                            />
                        ) : null}
                    </ComposedChart>
                </ResponsiveContainer>
            </div>
        </div>
    );
}

/** Una fila del cuadro que aparece al pasar el puntero (título y filas con su color). */
export interface ChartTooltipContent {
    title: ReactNode;
    rows: { label: ReactNode; value: ReactNode; color?: string }[];
}

/**
 * Barras por categoría (no por fecha): deciles, rangos, notas de una encuesta… Una o varias series lado a lado o
 * apiladas (`stacked`), con su color y el cuadro del puntero que arma la pantalla. Con 2 o más series lleva leyenda.
 */
export function CategoryBars<T extends object>({
    data,
    x,
    series,
    stacked = false,
    height = 224,
    xTick,
    yTick,
    tooltip,
    ariaLabel,
    legend = true,
}: {
    data: T[];
    x: keyof T & string;
    series: { key: keyof T & string; label: string; color: string }[];
    stacked?: boolean;
    height?: number;
    xTick?: (value: string) => string;
    yTick?: (value: number) => string;
    tooltip: (row: T) => ChartTooltipContent;
    ariaLabel: string;
    legend?: boolean;
}) {
    const theme = useChartTheme();
    return (
        <div>
            {legend && series.length > 1 ? <Legend items={series.map((s) => ({ label: s.label, color: s.color }))} /> : null}
            <div style={{ height }} role="img" aria-label={ariaLabel}>
                <ResponsiveContainer width="100%" height="100%">
                    <BarChart data={data} margin={{ top: 4, right: 4, bottom: 0, left: 0 }} barCategoryGap={stacked ? 2 : '22%'} barGap={2}>
                        <CartesianGrid vertical={false} stroke={theme.grid} />
                        <XAxis dataKey={(row: T) => String(row[x])} tickFormatter={xTick} tick={{ fill: theme.muted, fontSize: 11 }} tickLine={false} axisLine={{ stroke: theme.axis }} minTickGap={4} />
                        <YAxis allowDecimals={false} width={40} tick={{ fill: theme.muted, fontSize: 11 }} tickLine={false} axisLine={false} tickFormatter={yTick} />
                        <RTooltip
                            cursor={{ fill: theme.grid, opacity: 0.5 }}
                            isAnimationActive={false}
                            content={(props: TooltipContentProps) => {
                                const row = props.payload[0]?.payload as T | undefined;
                                if (!props.active || row === undefined) return null;
                                const box = tooltip(row);
                                return <TooltipBox title={box.title} rows={box.rows} />;
                            }}
                        />
                        {series.map((s, i) => (
                            <Bar
                                key={s.key}
                                dataKey={(row: T) => Number(row[s.key] ?? 0)}
                                name={s.label}
                                fill={s.color}
                                stackId={stacked ? 'a' : undefined}
                                radius={!stacked || i === series.length - 1 ? [4, 4, 0, 0] : 0}
                                maxBarSize={stacked ? 36 : 16}
                                isAnimationActive={false}
                            />
                        ))}
                    </BarChart>
                </ResponsiveContainer>
            </div>
        </div>
    );
}

/** Una serie como línea con puntos (p. ej. la nota de una encuesta por semana), con su dominio y una línea de referencia. */
export function LineTrend<T extends object>({
    data,
    x,
    y,
    color,
    height = 220,
    domain,
    referenceY,
    xTick,
    yTick,
    tooltip,
    ariaLabel,
}: {
    data: T[];
    x: keyof T & string;
    y: keyof T & string;
    color?: string;
    height?: number;
    domain?: [number, number];
    referenceY?: number;
    xTick?: (value: string) => string;
    yTick?: (value: number) => string;
    tooltip: (row: T) => ChartTooltipContent;
    ariaLabel: string;
}) {
    const theme = useChartTheme();
    const stroke = color ?? theme.series[0] ?? '#2a78d6';
    return (
        <div style={{ height }} role="img" aria-label={ariaLabel}>
            <ResponsiveContainer width="100%" height="100%">
                <LineChart data={data} margin={{ top: 8, right: 12, bottom: 0, left: 0 }}>
                    <CartesianGrid vertical={false} stroke={theme.grid} />
                    <XAxis dataKey={(row: T) => String(row[x])} tickFormatter={xTick} tick={{ fill: theme.muted, fontSize: 11 }} tickLine={false} axisLine={{ stroke: theme.axis }} minTickGap={24} />
                    <YAxis domain={domain} tickFormatter={yTick} tick={{ fill: theme.muted, fontSize: 11 }} tickLine={false} axisLine={false} width={48} />
                    {referenceY !== undefined ? <ReferenceLine y={referenceY} stroke={theme.axis} /> : null}
                    <RTooltip
                        cursor={{ stroke: theme.axis, strokeWidth: 1 }}
                        content={(props: TooltipContentProps) => {
                            const row = props.payload[0]?.payload as T | undefined;
                            if (!props.active || row === undefined) return null;
                            const box = tooltip(row);
                            return <TooltipBox title={box.title} rows={box.rows} />;
                        }}
                    />
                    <Line
                        type="monotone"
                        dataKey={(row: T) => Number(row[y] ?? 0)}
                        stroke={stroke}
                        strokeWidth={2}
                        dot={{ r: 4, strokeWidth: 2, stroke: theme.surface, fill: stroke }}
                        activeDot={{ r: 5, strokeWidth: 2, stroke: theme.surface }}
                        isAnimationActive={false}
                    />
                </LineChart>
            </ResponsiveContainer>
        </div>
    );
}
