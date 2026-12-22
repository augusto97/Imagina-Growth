import { ArrowRight, Lightbulb, Truck } from 'lucide-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { DetailSheet } from '@/features/home/DetailSheet';
import { DetailOpenerProvider } from '@/features/home/Figure';
import type { DetailMetric } from '@/features/home/types';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { SeverityBadge } from '@/features/insights/severity';
import type { MetricUnit, OverviewData } from '../api';
import { TrendChart } from '../components/charts';
import { DataTable } from '../components/DataTable';
import { MoneyGeneratedCard } from '../components/MoneyGeneratedCard';
import type { Column } from '../components/DataTable';
import { Notice, Section } from '../components/Section';
import { StatTile, TileGrid } from '../components/StatTile';
import { biggestDrop, trendConclusion } from '../conclusions';
import { trafficGap, trafficTileBlank } from '../results';
import { previousValues } from '../trend';
import { compareModeOf, useConclusion, useExporter, useLabels } from './shared';
import type { DashboardProps } from './shared';

export const OVERVIEW_TILES: { key: string; unit: MetricUnit; better?: 'up' | 'down' | 'neutral' }[] = [
    { key: 'revenue', unit: 'money' },
    { key: 'orders', unit: 'count' },
    { key: 'aov', unit: 'money' },
    { key: 'conversion_rate', unit: 'ratio' },
    { key: 'sessions', unit: 'count' },
    { key: 'revenue_per_visitor', unit: 'money' },
    { key: 'new_customers', unit: 'count' },
    { key: 'returning_customers', unit: 'count' },
];

type TrendKey = 'revenue' | 'orders' | 'sessions';
const isTrendKey = (key: string): key is TrendKey => key === 'revenue' || key === 'orders' || key === 'sessions';

const TREND_METRICS: { key: TrendKey; unit: MetricUnit }[] = [
    { key: 'revenue', unit: 'money' },
    { key: 'orders', unit: 'count' },
    { key: 'sessions', unit: 'count' },
];

type SeriesRow = OverviewData['series'][number];

export function OverviewDashboard({ response, data, fmt, base, catalog, noTracking = false }: DashboardProps<'overview'>) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canChats = useCan('useInbox');
    const seeNames = useCan('viewAllContacts');
    const [detail, setDetail] = useState<DetailMetric | null>(null);
    const opener = useMemo(() => ({ open: (m: DetailMetric) => setDetail(m), canChats }), [canChats]);
    // Con filtros, «Ventas» cuenta solo los pedidos que cumplen: la lista completa no sumaría lo mismo.
    const filtered = Object.values(response.filters).some((v) => v !== null && v !== '');
    const labels = useLabels();
    const exporter = useExporter(response);
    const [metric, setMetric] = useState<(typeof TREND_METRICS)[number]>(TREND_METRICS[0] ?? { key: 'revenue', unit: 'money' });
    const mode = compareModeOf(response);
    const conclude = useConclusion();
    // Sin visitas del navegador, las cifras que salen de ellas dicen «—» y por qué, no «0» ni «0 %» (R13).
    const gap = trafficGap(data.kpis.sessions, noTracking);
    const formatMetric = (v: number) => (metric.unit === 'money' ? fmt.money(v) : fmt.number(v));
    const trendTitle = conclude(
        trendConclusion(
            labels.metric(metric.key),
            data.kpis[metric.key],
            data.compare?.[metric.key],
            data.series.map((r) => ({ date: r.date, value: r[metric.key] })),
            response.period.granularity,
            formatMetric,
            fmt,
        ),
        t('analytics.overview.trendTitle'),
    );

    // El periodo de comparación punteado, los marcadores y la mayor caída junto a la cifra (0.33.0, R9).
    const before = mode !== null ? (data.previous_series ?? null) : null;
    const beforeValues = before ? previousValues(data.series.length, before, metric.key) : null;
    const position = new Map(data.series.map((r, i) => [r.date, i]));
    const previousLabel = t(`analytics.chart.previous.${mode ?? 'previous'}`);
    const drop = biggestDrop(
        data.series.map((r) => ({ date: r.date, value: r[metric.key] })),
        beforeValues,
        response.period.granularity,
        formatMetric,
        fmt,
    );

    const columns: Column<SeriesRow>[] = [
        { key: 'date', label: t('analytics.col.period'), render: (r) => fmt.bucket(r.date, response.period.granularity), value: (r) => r.date },
        { key: 'revenue', label: labels.metric('revenue'), align: 'right', render: (r) => fmt.money(r.revenue), value: (r) => r.revenue },
        ...(beforeValues
            ? [
                  {
                      key: 'previous',
                      label: `${labels.metric(metric.key)} · ${previousLabel}`,
                      align: 'right' as const,
                      render: (r: SeriesRow) => {
                          const v = beforeValues[position.get(r.date) ?? -1];
                          return v === null || v === undefined ? '—' : formatMetric(v);
                      },
                      value: (r: SeriesRow) => beforeValues[position.get(r.date) ?? -1] ?? '',
                  },
              ]
            : []),
        { key: 'orders', label: labels.metric('orders'), align: 'right', render: (r) => fmt.number(r.orders), value: (r) => r.orders },
        { key: 'sessions', label: labels.metric('sessions'), align: 'right', render: (r) => fmt.number(r.sessions), value: (r) => r.sessions },
    ];

    return (
        <div className="igr:space-y-4">
            <DetailOpenerProvider value={filtered ? null : opener}>
                <TileGrid>
                    {OVERVIEW_TILES.map((tile) => {
                        const blank = trafficTileBlank(tile.key, gap);
                        return (
                            <StatTile
                                key={tile.key}
                                label={labels.metric(tile.key)}
                                value={data.kpis[tile.key]}
                                previous={blank ? undefined : data.compare?.[tile.key]}
                                compareMode={blank ? null : mode}
                                unit={tile.unit}
                                fmt={fmt}
                                help={catalog?.[tile.key]?.definition}
                                better={tile.better}
                                detail={tile.key === 'revenue' ? { metric: 'sales', label: t('home.detail.open.results_all_sales') } : undefined}
                                display={blank ? '—' : undefined}
                                hint={blank ? t(gap === 'tracking' ? 'analytics.noTracking' : 'analytics.noVisits') : undefined}
                                // La minigráfica de las cifras que tienen serie día a día (0.61.0), como en el Resumen.
                                trend={!blank && isTrendKey(tile.key) && data.series.length > 1 ? data.series.map((r) => r[tile.key as TrendKey]) : undefined}
                            />
                        );
                    })}
                </TileGrid>
            </DetailOpenerProvider>

            {(data.kpis.cod_pending_orders ?? 0) > 0 ? (
                <Notice icon={Truck}>
                    {t('analytics.overview.codPending', {
                        count: data.kpis.cod_pending_orders ?? 0,
                        amount: fmt.money(data.kpis.cod_pending_revenue ?? 0),
                    })}
                </Notice>
            ) : null}

            <Section
                kicker={t('analytics.overview.trendTitle')}
                title={trendTitle}
                description={drop ? t(`analytics.conclusion.${drop.key}`, drop.values) : t('analytics.overview.trendDescription')}
                help={catalog?.[metric.key]?.definition}
                onExport={exporter(t('analytics.overview.trendTitle'), columns, data.series)}
                actions={
                    <div className="igr:mr-1 igr:flex igr:rounded-md igr:border igr:p-0.5" role="group" aria-label={t('analytics.overview.metricPicker')}>
                        {TREND_METRICS.map((m) => (
                            <button
                                key={m.key}
                                type="button"
                                aria-pressed={metric.key === m.key}
                                onClick={() => setMetric(m)}
                                className={cn(
                                    'igr:rounded igr:px-2 igr:py-0.5 igr:text-xs igr:font-medium igr:text-muted-foreground',
                                    metric.key === m.key && 'igr:bg-secondary igr:text-foreground',
                                )}
                            >
                                {labels.metric(m.key)}
                            </button>
                        ))}
                    </div>
                }
                chart={
                    <TrendChart
                        data={data.series}
                        metric={metric.key}
                        label={labels.metric(metric.key)}
                        unit={metric.unit}
                        granularity={response.period.granularity}
                        fmt={fmt}
                        previous={before}
                        previousLabel={previousLabel}
                        markers={data.markers}
                    />
                }
                table={<DataTable columns={columns} rows={data.series} rowKey={(r) => r.date} />}
            />

            <div className="igr:grid igr:gap-4 igr:lg:grid-cols-[1fr_340px]">
                <Card>
                    <CardHeader className="igr:flex igr:flex-row igr:items-center igr:justify-between igr:space-y-0">
                        <div>
                            <CardTitle className="igr:flex igr:items-center igr:gap-1.5">
                                <Lightbulb className="igr:size-4 igr:text-muted-foreground" />
                                {t('analytics.overview.insightsTitle')}
                            </CardTitle>
                            <CardDescription>{t('analytics.overview.insightsDescription')}</CardDescription>
                        </div>
                        <Button asChild variant="ghost" size="sm">
                            <Link to={`${base}/hallazgos`}>
                                {t('analytics.overview.allInsights')}
                                <ArrowRight />
                            </Link>
                        </Button>
                    </CardHeader>
                    <CardContent>
                        {data.insights.length === 0 ? (
                            <p className="igr:py-4 igr:text-[13px] igr:text-muted-foreground">{t('analytics.overview.noInsights')}</p>
                        ) : (
                            <ul className="igr:divide-y">
                                {data.insights.map((i) => (
                                    <li key={i.id}>
                                        <Link to={`${base}/hallazgos/${i.id}`} className="igr:flex igr:items-start igr:gap-3 igr:py-2.5 igr:hover:text-primary">
                                            <SeverityBadge severity={i.severity} />
                                            <span className="igr:min-w-0 igr:flex-1 igr:text-[13px]">{i.title}</span>
                                            {i.impact !== null && Number(i.impact) > 0 ? (
                                                <span className="igr:shrink-0 igr:text-xs igr:text-muted-foreground igr:tabular-nums">{t('common.about', { amount: fmt.estimate(i.impact) })}</span>
                                            ) : null}
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </CardContent>
                </Card>
                <MoneyGeneratedCard data={data.attributed} money={(v) => fmt.money(v)} base={base} filtered={filtered} />
            </div>
            <DetailSheet
                ws={workspace.id}
                base={base}
                metric={detail}
                period="range"
                range={{ from: response.period.from, to: response.period.to }}
                can={{ open_chats: canChats, open_sales: true, see_names: seeNames, manage_agent: false }}
                onClose={() => setDetail(null)}
            />
        </div>
    );
}
