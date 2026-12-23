import { ArrowDownRight, ArrowRight, ArrowUpRight, Coins, Minus, Rocket, Sparkles } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Figure } from '@/features/home/Figure';
import { cn } from '@/lib/cn';
import type { Granularity, PeriodInfo } from '../api';
import { LayeredBars } from '../components/charts';
import type { Formatters } from '../format';
import { ChartSurface, useChartTheme } from '../theme';
import { generatedRows, hasGeneratedSeries, LAYER_COLOR, layerShares, MONEY_LAYERS, moneyChange, perSale, type GeneratedPoint, type MoneyChange } from './money';

/*
 * La tarjeta principal de Resultados (0.61.0): lo que generó la plataforma en el periodo, grande y con su contexto. A la
 * izquierda la cifra (abre sus ventas), cómo va contra el periodo de comparación, la frase que lo explica, tres datos
 * (qué parte de tus ventas, cuántas ventas con ayuda y cuánto por venta) y de qué parte salió (chats, automatizaciones,
 * campañas y lo demás) en una barra de composición. A la derecha la gráfica del periodo por capa con lo de antes
 * punteado (`generated_series` y `generated_previous`, la misma regla que la cifra). Sin nada generado todavía, la
 * gráfica deja ver el lugar con el primer paso en vez de una fila de ceros. Es la tarjeta de tinta de esta pantalla (v5):
 * la gráfica toma los colores de esa superficie con `ChartSurface`.
 */

/** La comparación junto a la cifra, con flecha y texto (nunca solo color). */
export function ChangePill({ change, against, fmt }: { change: MoneyChange; against: string | null; fmt: Formatters }) {
    const { t } = useTranslation();
    if (change.kind === 'none') {
        return null;
    }
    if (change.kind === 'new') {
        return (
            <span className="igr:inline-flex igr:items-center igr:gap-1 igr:rounded-full igr:bg-primary/10 igr:px-2 igr:py-0.5 igr:text-caption igr:font-medium igr:text-brand-soft-foreground">
                <Sparkles className="igr:size-3.5" aria-hidden />
                {t('analytics.summary.money.newPeriod')}
            </span>
        );
    }
    const Arrow = change.kind === 'up' ? ArrowUpRight : change.kind === 'down' ? ArrowDownRight : Minus;
    return (
        <span
            className={cn(
                'igr:inline-flex igr:items-center igr:gap-1 igr:rounded-full igr:px-2 igr:py-0.5 igr:text-caption igr:font-medium igr:tabular-nums',
                change.kind === 'up' && 'igr:bg-success-soft igr:text-success',
                change.kind === 'down' && 'igr:bg-destructive-soft igr:text-destructive',
                change.kind === 'flat' && 'igr:bg-muted igr:text-muted-foreground',
            )}
        >
            <Arrow className="igr:size-3.5" aria-hidden />
            {change.kind === 'flat' ? t('analytics.summary.same') : fmt.change(change.kind === 'down' ? -change.pct : change.pct)}
            {against ? <span className="igr:font-normal"> {against}</span> : null}
        </span>
    );
}

/** Un dato corto debajo de la cifra: el valor y qué es. */
function Fact({ value, label }: { value: ReactNode; label: string }) {
    return (
        <div className="igr:min-w-0">
            <dd className="igr:text-section igr:font-semibold igr:text-foreground igr:tabular-nums">{value}</dd>
            <dt className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground">{label}</dt>
        </div>
    );
}

export interface GeneratedHeroProps {
    total: number;
    orders: number;
    sharePct: number | null;
    previousTotal: number | null | undefined;
    series: GeneratedPoint[] | null | undefined;
    previousSeries: { date: string; total: number }[] | null | undefined;
    period: PeriodInfo | undefined;
    granularity: Granularity;
    fmt: Formatters;
    eyebrow: string;
    /** La frase que explica el periodo (ya armada). */
    narrative: ReactNode;
    /** Las capas en la gráfica; en servicios va el total en una sola capa (su reparto vive en «De dónde salió lo ganado»). */
    layers?: boolean;
    actions: ReactNode;
    /** Lo que se hace cuando todavía no hay nada generado (el primer paso). */
    emptyAction?: ReactNode;
    facts?: { value: ReactNode; label: string }[];
}

export function GeneratedHero(props: GeneratedHeroProps) {
    return (
        <ChartSurface value="ink">
            <GeneratedHeroCard {...props} />
        </ChartSurface>
    );
}

function GeneratedHeroCard({
    total,
    orders,
    sharePct,
    previousTotal,
    series,
    previousSeries,
    period,
    granularity,
    fmt,
    eyebrow,
    narrative,
    layers = true,
    actions,
    emptyAction,
    facts,
}: GeneratedHeroProps) {
    const { t } = useTranslation();
    const theme = useChartTheme();
    const rows = generatedRows(series, previousSeries);
    const shares = layers ? layerShares(series) : [];
    const change = moneyChange(total, previousTotal);
    const against = period?.compare ? t('analytics.summary.money.against', { range: fmt.range(period.compare.from, period.compare.to, false) }) : null;
    const color = (key: (typeof MONEY_LAYERS)[number]) => theme.series[LAYER_COLOR[key]] ?? theme.muted;
    const layerName = (key: (typeof MONEY_LAYERS)[number]) => t(`analytics.summary.money.layer.${key}`);
    const chartSeries = layers
        ? MONEY_LAYERS.filter((key) => shares.some((s) => s.key === key)).map((key) => ({ key, label: layerName(key), color: color(key) }))
        : [{ key: 'total' as const, label: t('analytics.summary.money.total'), color: theme.series[0] ?? theme.muted }];
    const ticket = perSale(total, orders);
    const defaultFacts = [
        ...(sharePct !== null ? [{ value: fmt.percent(sharePct / 100, sharePct < 10 ? 1 : 0), label: t('analytics.summary.money.shareOf') }] : []),
        { value: fmt.number(orders), label: t('analytics.summary.money.orders', { count: orders }) },
        ...(ticket !== null ? [{ value: fmt.money(ticket), label: t('analytics.summary.money.perSale') }] : []),
    ];
    const shownFacts = facts ?? defaultFacts;

    return (
        <section className="igr:@container igr:relative igr:rounded-xl igr:border igr:hero-ink" aria-labelledby="generated-hero-title">
            <div className="igr:grid igr:gap-6 igr:p-4 igr:sm:p-6 igr:@4xl:grid-cols-[minmax(0,5fr)_minmax(0,7fr)] igr:@4xl:gap-10">
                <div className="igr:flex igr:min-w-0 igr:flex-col">
                    <div className="igr:mb-2 igr:flex igr:items-center igr:gap-2.5">
                        <span aria-hidden className="igr:inline-flex igr:size-7 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-md igr:bg-muted igr:text-foreground">
                            <Coins className="igr:size-4" />
                        </span>
                        <h2 id="generated-hero-title" className="igr:text-support igr:font-medium igr:text-muted-foreground">
                            {eyebrow}
                        </h2>
                    </div>
                    <p className="igr:text-hero igr:font-semibold igr:text-foreground igr:tabular-nums">
                        {total > 0 ? (
                            <Figure metric="generated" period="range" label={t('home.detail.open.results_generated')}>
                                {fmt.money(total)}
                            </Figure>
                        ) : (
                            fmt.money(total)
                        )}
                    </p>
                    <div className="igr:mt-2 igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                        <ChangePill change={change} against={change.kind === 'new' ? null : against} fmt={fmt} />
                        {change.kind === 'new' && previousTotal !== null && previousTotal !== undefined ? (
                            <span className="igr:text-caption igr:text-muted-foreground">{t('analytics.summary.money.newHelp')}</span>
                        ) : null}
                    </div>
                    <p className="igr:mt-3 igr:max-w-2xl igr:text-body igr:text-muted-foreground">{narrative}</p>

                    {total > 0 ? (
                        <dl className="igr:mt-5 igr:grid igr:grid-cols-2 igr:gap-4 igr:border-t igr:pt-4 igr:sm:grid-cols-3 igr:max-sm:[&>*:last-child:nth-child(odd)]:col-span-2">
                            {shownFacts.map((f) => (
                                <Fact key={f.label} value={f.value} label={f.label} />
                            ))}
                        </dl>
                    ) : null}

                    <div className="igr:mt-auto igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:pt-5">{total > 0 ? actions : (emptyAction ?? actions)}</div>
                </div>

                <div className="igr:flex igr:min-w-0 igr:flex-col">
                    <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t(`analytics.summary.money.chartTitle.${granularity}`)}</p>
                    {hasGeneratedSeries(rows) ? (
                        <div className="igr:mt-2">
                            <LayeredBars
                                data={rows}
                                series={chartSeries}
                                previous={rows.map((r) => r.previous)}
                                previousLabel={t(`analytics.chart.previous.${period?.compare?.mode ?? 'previous'}`)}
                                totalLabel={t('analytics.summary.money.total')}
                                unit="money"
                                granularity={granularity}
                                fmt={fmt}
                                height={shares.length > 0 ? 236 : 284}
                                ariaLabel={t('analytics.summary.money.chartLabel', { total: fmt.money(total) })}
                            />
                        </div>
                    ) : (
                        <EmptyChart />
                    )}
                    {shares.length > 0 ? (
                        <div className="igr:mt-4 igr:border-t igr:pt-3">
                            <p className="igr:mb-2 igr:text-caption igr:font-medium igr:text-muted-foreground">{t('analytics.summary.money.from')}</p>
                            <div className="igr:flex igr:h-2.5 igr:w-full igr:gap-0.5 igr:overflow-hidden igr:rounded-full igr:bg-muted" aria-hidden>
                                {shares.map((s) => (
                                    <span key={s.key} className="igr:h-full" style={{ width: `${Math.max(2, s.share * 100)}%`, background: color(s.key) }} />
                                ))}
                            </div>
                            <ul className="igr:mt-3 igr:grid igr:gap-x-6 igr:gap-y-1.5 igr:sm:grid-cols-2">
                                {shares.map((s) => (
                                    <li key={s.key} className="igr:flex igr:min-w-0 igr:items-center igr:gap-2 igr:text-support">
                                        <span className="igr:size-2 igr:shrink-0 igr:rounded-full" style={{ background: color(s.key) }} aria-hidden />
                                        <span className="igr:truncate igr:text-foreground">{layerName(s.key)}</span>
                                        <span className="igr:ml-auto igr:shrink-0 igr:font-medium igr:text-foreground igr:tabular-nums">{fmt.money(s.value)}</span>
                                        <span className="igr:w-10 igr:shrink-0 igr:text-right igr:text-caption igr:text-muted-foreground igr:tabular-nums">{fmt.percent(s.share, 0)}</span>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    ) : null}
                </div>
            </div>
        </section>
    );
}

/** El lugar de la gráfica cuando todavía no hay nada generado: columnas tenues de «Ejemplo» y qué falta. */
function EmptyChart() {
    const { t } = useTranslation();
    const heights = [18, 26, 22, 34, 30, 44, 38, 52, 46, 60, 55, 70];
    return (
        <div className="igr:relative igr:mt-2 igr:flex igr:h-[272px] igr:flex-col igr:justify-end">
            <div className="igr:flex igr:h-40 igr:items-end igr:gap-2 igr:opacity-40" aria-hidden>
                {heights.map((h, i) => (
                    <span key={i} className="igr:flex-1 igr:rounded-t igr:bg-primary/40" style={{ height: `${h}%` }} />
                ))}
            </div>
            <div className="igr:absolute igr:inset-x-0 igr:top-8 igr:mx-auto igr:max-w-sm igr:rounded-lg igr:border igr:bg-popover igr:p-3 igr:text-center igr:shadow-sm">
                <span className="igr:rounded-full igr:bg-muted igr:px-2 igr:py-0.5 igr:text-caption igr:font-medium igr:text-muted-foreground">{t('analytics.summary.money.example')}</span>
                <p className="igr:mt-2 igr:text-support igr:text-foreground">{t('analytics.summary.money.emptyChart')}</p>
            </div>
        </div>
    );
}

/** El botón para prender una estrategia cuando todavía no hay dinero generado. */
export function StartStrategyButton({ base }: { base: string }) {
    const { t } = useTranslation();
    return (
        <Button asChild variant="brand">
            <Link to={`${base}/estrategias`}>
                <Rocket aria-hidden />
                {t('analytics.summary.startStrategy')}
            </Link>
        </Button>
    );
}

export function SeeStrategiesButton({ base }: { base: string }) {
    const { t } = useTranslation();
    return (
        <Button asChild variant="outline">
            <Link to={`${base}/estrategias`}>
                {t('analytics.summary.seeStrategies')}
                <ArrowRight aria-hidden />
            </Link>
        </Button>
    );
}
