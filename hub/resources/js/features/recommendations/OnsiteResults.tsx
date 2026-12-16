import { Eye, MousePointerClick, ShoppingBag, ShoppingCart } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { StatCard, StatCardSkeleton, StatGrid } from '@/components/ui/stat-card';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { TrendChart } from '@/features/analytics/components/charts';
import { useFormatters } from '@/features/analytics/format';
import { PluginDownloadButton } from '@/features/sites/PluginDownload';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney, formatNumber, formatPercent } from '@/lib/format';
import { type OnsiteStatsBase, type OnsiteStatsRow, STATS_RANGES, type StatsRange, hasActivity, useBannerStats, useRecoStats } from './api';

type Metric = 'views' | 'clicks' | 'revenue';

/**
 * «Lo que vendieron» (0.30.0, revisión de módulos W5; modulos.md M16): vistas reales, clics, lo agregado al carrito
 * después del clic y las ventas atribuidas de las recomendaciones (por tipo) o los banners (por banner), por periodo.
 * Las ventas son las de «Dinero generado»: cada pedido una vez y solo si ningún mensaje ni widget lo explica antes.
 * Solo para quien ve los tableros.
 */
export function OnsiteResults({ scope }: { scope: 'recommendations' | 'banners' }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canView = useCan('viewDashboards');
    const [days, setDays] = useState<StatsRange>(30);
    const reco = useRecoStats(workspace.id, days, canView && scope === 'recommendations');
    const banners = useBannerStats(workspace.id, days, canView && scope === 'banners');
    const q = scope === 'recommendations' ? reco : banners;
    if (!canView) return null;

    return (
        <Card>
            <CardHeader className="igr:flex-row igr:flex-wrap igr:items-start igr:justify-between igr:gap-3">
                <div className="igr:min-w-0">
                    <CardTitle>{t('onsiteCommerce.results.title')}</CardTitle>
                    <CardDescription>{t(`onsiteCommerce.results.description.${scope}`)}</CardDescription>
                </div>
                <SegmentedControl
                    size="sm"
                    label={t('onsiteCommerce.results.range')}
                    value={String(days)}
                    onChange={(v) => setDays(Number(v) as StatsRange)}
                    options={STATS_RANGES.map((d) => ({ value: String(d), label: t('onsiteCommerce.results.days', { count: d }) }))}
                />
            </CardHeader>
            <CardContent className="igr:space-y-5">
                {q.isPending ? (
                    <>
                        <StatGrid>
                            {[0, 1, 2, 3].map((i) => (
                                <StatCardSkeleton key={i} />
                            ))}
                        </StatGrid>
                        <Skeleton className="igr:h-56 igr:rounded-lg" />
                    </>
                ) : q.isError ? (
                    <p className="igr:text-[13px] igr:text-muted-foreground">{t('onsiteCommerce.results.error')}</p>
                ) : (
                    <>
                        <OldPlugin plugin={q.data.plugin} />
                        {hasActivity(q.data.totals) ? (
                            <>
                                <Totals stats={q.data} />
                                <Daily stats={q.data} />
                                {scope === 'recommendations' && reco.data ? (
                                    <Breakdown
                                        stats={reco.data}
                                        first={t('onsiteCommerce.results.kind')}
                                        rows={reco.data.kinds.map((r) => ({ key: r.kind, name: t(`onsiteCommerce.kinds.${r.kind}.name`), row: r }))}
                                    />
                                ) : null}
                                {scope === 'banners' && banners.data ? (
                                    <Breakdown
                                        stats={banners.data}
                                        first={t('onsiteCommerce.results.banner')}
                                        rows={banners.data.banners.map((r) => ({ key: r.id, name: r.name, row: r }))}
                                    />
                                ) : null}
                            </>
                        ) : (
                            // Sin actividad, una sola explicación en lugar de cuatro cifras en cero (0.61.0).
                            <p className="igr:flex igr:items-start igr:gap-3 igr:rounded-lg igr:bg-muted/60 igr:px-4 igr:py-3 igr:text-[13px] igr:text-muted-foreground">
                                <Eye className="igr:mt-0.5 igr:size-4 igr:shrink-0" aria-hidden />
                                {t(`onsiteCommerce.results.empty.${scope}`)}
                            </p>
                        )}
                    </>
                )}
            </CardContent>
        </Card>
    );
}

/** Los sitios con un plugin anterior al 0.1.10 no cuentan vistas ni clics: el aviso con la descarga. */
function OldPlugin({ plugin }: { plugin: OnsiteStatsBase['plugin'] }) {
    const { t } = useTranslation();
    if (plugin.old_sites.length === 0) return null;
    return (
        <Callout tone="info" title={t('onsiteCommerce.results.plugin.title', { version: plugin.version })} action={<PluginDownloadButton size="sm" />}>
            <p>{t('onsiteCommerce.results.plugin.body', { count: plugin.old_sites.length })}</p>
            <ul className="igr:mt-1 igr:list-disc igr:pl-4">
                {plugin.old_sites.map((s) => (
                    <li key={s.id}>
                        {s.plugin_version
                            ? t('onsiteCommerce.results.plugin.site', { name: s.name, version: s.plugin_version })
                            : t('onsiteCommerce.results.plugin.siteUnknown', { name: s.name })}
                    </li>
                ))}
            </ul>
        </Callout>
    );
}

function ctrText(ctr: number | null, locale: string): string {
    return ctr === null ? '—' : formatPercent(ctr / 100, locale, 1);
}

function Totals({ stats }: { stats: OnsiteStatsBase }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const s = stats.totals;
    return (
        <StatGrid>
            <StatCard label={t('onsiteCommerce.results.views')} value={formatNumber(s.views, workspace.locale)} help={t('onsiteCommerce.results.viewsHelp')} icon={Eye} tone="sky" />
            <StatCard
                label={t('onsiteCommerce.results.clicks')}
                value={formatNumber(s.clicks, workspace.locale)}
                hint={s.ctr === null ? undefined : t('onsiteCommerce.results.ctr', { rate: ctrText(s.ctr, workspace.locale) })}
                icon={MousePointerClick}
                tone="violet"
            />
            <StatCard
                label={t('onsiteCommerce.results.added')}
                value={formatNumber(s.added, workspace.locale)}
                help={t('onsiteCommerce.results.addedHelp', { days: stats.window_days })}
                icon={ShoppingCart}
                tone="emerald"
            />
            <StatCard
                label={t('onsiteCommerce.results.revenue')}
                value={formatMoney(s.revenue, stats.currency, workspace.locale)}
                hint={t('onsiteCommerce.results.orders', { count: s.orders })}
                help={t('onsiteCommerce.results.revenueHelp', { days: stats.window_days })}
                icon={ShoppingBag}
                tone="amber"
            />
        </StatGrid>
    );
}

/** Una métrica por día del periodo (una serie a la vez). */
function Daily({ stats }: { stats: OnsiteStatsBase }) {
    const { t } = useTranslation();
    const fmt = useFormatters(stats.currency);
    const [metric, setMetric] = useState<Metric>('views');
    const metrics: Metric[] = ['views', 'clicks', 'revenue'];
    return (
        <div className="igr:space-y-3">
            <SegmentedControl
                size="sm"
                label={t('onsiteCommerce.results.metric')}
                value={metric}
                onChange={setMetric}
                options={metrics.map((m) => ({ value: m, label: t(`onsiteCommerce.results.${m}`) }))}
            />
            <TrendChart
                data={stats.daily.map((d) => ({ date: d.date, views: d.views, clicks: d.clicks, revenue: Number(d.revenue) }))}
                metric={metric}
                label={t(`onsiteCommerce.results.${metric}`)}
                unit={metric === 'revenue' ? 'money' : 'count'}
                granularity="day"
                fmt={fmt}
                height={200}
            />
        </div>
    );
}

function Breakdown({ stats, first, rows }: { stats: OnsiteStatsBase; first: string; rows: { key: string; name: string; row: OnsiteStatsRow }[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const n = (v: number) => formatNumber(v, workspace.locale);
    return (
        <div className="igr:overflow-x-auto">
            <Table>
                <THead>
                    <TR>
                        <TH>{first}</TH>
                        <TH className="igr:text-right">{t('onsiteCommerce.results.views')}</TH>
                        <TH className="igr:text-right">{t('onsiteCommerce.results.clicks')}</TH>
                        <TH className="igr:text-right">{t('onsiteCommerce.results.ctrShort')}</TH>
                        <TH className="igr:text-right">{t('onsiteCommerce.results.added')}</TH>
                        <TH className="igr:text-right">{t('onsiteCommerce.results.ordersShort')}</TH>
                        <TH className="igr:text-right">{t('onsiteCommerce.results.revenue')}</TH>
                    </TR>
                </THead>
                <TBody>
                    {rows.map(({ key, name, row }) => (
                        <TR key={key}>
                            <TD className="igr:font-medium">{name}</TD>
                            <TD className="igr:text-right igr:tabular-nums">{n(row.views)}</TD>
                            <TD className="igr:text-right igr:tabular-nums">{n(row.clicks)}</TD>
                            <TD className="igr:text-right igr:tabular-nums">{ctrText(row.ctr, workspace.locale)}</TD>
                            <TD className="igr:text-right igr:tabular-nums">{n(row.added)}</TD>
                            <TD className="igr:text-right igr:tabular-nums">{n(row.orders)}</TD>
                            <TD className="igr:text-right igr:tabular-nums">{formatMoney(row.revenue, stats.currency, workspace.locale)}</TD>
                        </TR>
                    ))}
                </TBody>
            </Table>
        </div>
    );
}
