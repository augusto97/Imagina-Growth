import {
    ArrowRight,
    ArrowUpRight,
    BarChart3,
    CheckCircle2,
    ClipboardList,
    FileChartColumn,
    Filter,
    Lightbulb,
    MapPin,
    MessageCircleQuestion,
    MessagesSquare,
    Package,
    PiggyBank,
    Search,
    Share2,
    TicketPercent,
    TrendingUp,
    Users,
    type LucideIcon,
} from 'lucide-react';
import { useMemo, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CARD_LINK, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { IconTile, type IconTone } from '@/components/ui/icon-tile';
import { EmptyState, ErrorState, PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { lockResolution } from '@/components/layout/LockedPage';
import { navContext, SECTIONS, sectionLock, sectionName, sectionPurpose } from '@/components/layout/nav';
import { NoAccess } from '@/app/NoAccess';
import { useIntentPrefetch } from '@/app/prefetch';
import { AsOf } from '@/components/AsOf';
import { StaleLine } from '@/components/StaleLine';
import { DetailSheet } from '@/features/home/DetailSheet';
import { DetailOpenerProvider, Figure } from '@/features/home/Figure';
import type { DetailMetric } from '@/features/home/types';
import { SeverityBadge } from '@/features/insights/severity';
import { useBusiness } from '@/features/contacts/business';
import { useServicesResults } from '@/features/services/api';
import type { ServicesResults } from '@/features/services/types';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { blockedByError } from '@/lib/staleQuery';
import { useSummary, type CompareMode, type DashboardSlug, type PeriodInfo, type SummaryData } from '../api';
import { dashboardHref } from '../paths';
import { BarList, TrendChart } from '../components/charts';
import { DataTable, type Column } from '../components/DataTable';
import { FilterBar } from '../components/FilterBar';
import { OrdersWithoutRate } from '../components/OrdersWithoutRate';
import { Section } from '../components/Section';
import { ComparedAbove, StatTile, TileGrid } from '../components/StatTile';
import { biggestDrop, trendConclusion, type Conclusion } from '../conclusions';
import { makeFormatters, type Formatters } from '../format';
import { useAnalyticsParams } from '../params';
import { resultsAudience, visibleDashboards } from '../results';
import { previousValues } from '../trend';
import { useConclusion, useLabels } from '../dashboards/shared';
import { ConversationsSummary } from './ConversationsSummary';
import { GeneratedHero, SeeStrategiesButton, StartStrategyButton } from './GeneratedHero';
import { SERVICES_TILES, ServicesTiles } from './ServicesTiles';
import { leadSourceName, servicesDrop, servicesNarrative, storeNarrative } from './narrative';

/*
 * Resumen de Resultados (rediseño v2 §3, la entrada de la sección): lo que vendiste y lo que generó la plataforma en
 * el periodo, por estrategia y por canal, con la comparación y una frase que lo explica. En un negocio sin tienda: el
 * embudo de contactos, la primera respuesta, las citas, las cotizaciones y lo ganado con lo que trajo cada parte de la
 * plataforma (GET services/results). Mismo periodo y comparación que los tableros (la URL se comparte).
 *
 * Cada cifra de dinero y de chats se abre con la hoja del Inicio (0.33.0, R6): `GET home/detail` con las fechas del
 * periodo, así la lista suma lo mismo que la cifra.
 *
 * El orden (0.84.0, auditoría 84 M1): la cifra principal y, justo debajo, «Qué hacer ahora» si hay algo por hacer; después los
 * chats, las cifras y las gráficas. Antes las recomendaciones quedaban al final, después de todas las gráficas.
 */
export function ResultsSummaryPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canView = useCan('viewDashboards');
    const canChats = useCan('useInbox');
    const seeNames = useCan('viewAllContacts');
    const [detail, setDetail] = useState<DetailMetric | null>(null);
    const opener = useMemo(() => ({ open: (metric: DetailMetric) => setDetail(metric), canChats }), [canChats]);
    const audience = resultsAudience(workspace);
    const section = SECTIONS.find((s) => s.key === 'results');
    // Sin la web conectada (o fuera del plan), toda la sección espera lo mismo: se explica en lugar de mostrar ceros.
    const lock = section ? sectionLock(section, navContext(workspace)) : null;
    const { params, update, search } = useAnalyticsParams(workspace.timezone, workspace.id);
    const summary = useSummary(workspace.id, `from=${params.from}&to=${params.to}&compare=${params.compare}`, canView && lock === null);
    const services = useServicesResults(workspace.id, { from: params.from, to: params.to, compare: params.compare }, canView && lock === null && audience.services);
    const base = `/w/${workspace.id}`;
    const fmt = makeFormatters(workspace.locale, summary.data?.currency ?? workspace.currency, workspace.timezone);
    const dashboards = visibleDashboards(audience);
    const firstDashboard = dashboards[0] ?? 'overview';
    // En «tienda y servicios», el bloque de servicios solo aparece si hay contactos (una tienda sin leads no lo necesita).
    const showServices = audience.services && (!audience.store || (services.data !== undefined && (services.data.leads.total > 0 || services.data.won.count > 0)));

    if (!canView) {
        return <NoAccess />;
    }
    const purpose = audience.store ? sectionPurpose(t, 'results', workspace.vertical) : t('analytics.summary.servicesPurpose');
    // Las ventas desde los chats van justo después de lo que generó la plataforma (0.61.0): la cifra grande es una sola.
    const conversations = summary.data?.data.conversations ?? null;
    const chats = conversations ? <ConversationsSummary data={conversations} fmt={fmt} base={base} compare={params.compare} /> : null;
    const recommendations = summary.data ? <Recommendations data={summary.data.data} fmt={fmt} base={base} /> : null;
    // Sin nada por hacer (o si el resumen de servicios no cargó) van al final: no empujan las cifras.
    const todo = (summary.data?.data.insights.length ?? 0) > 0 && (audience.store || !showServices || services.data !== undefined) ? recommendations : null;
    const header = <PageHeader title={sectionName(t, 'results', workspace.vertical)} description={purpose} icon={TrendingUp} tone="emerald" />;
    if (lock !== null) {
        const fix = lockResolution(lock);
        return (
            <>
                {header}
                <EmptyState
                    illustration={lock.kind === 'plan' ? 'plan' : 'results'}
                    title={t(`analytics.summary.locked.${lock.kind}.title`)}
                    description={t(`analytics.summary.locked.${lock.kind}.description`)}
                    action={
                        workspace.abilities.includes(fix.ability) ? (
                            <Button asChild>
                                <Link to={`${base}/${fix.to}`}>{t(fix.labelKey)}</Link>
                            </Button>
                        ) : undefined
                    }
                    steps={[t('analytics.summary.locked.step1'), t('analytics.summary.locked.step2'), t('analytics.summary.locked.step3')]}
                />
            </>
        );
    }

    return (
        <>
            <PageHeader
                title={sectionName(t, 'results', workspace.vertical)}
                description={purpose}
                icon={TrendingUp}
                tone="emerald"
                actions={
                    <>
                        <Button asChild variant="outline">
                            <Link to={`${base}/reportes`}>
                                <FileChartColumn aria-hidden />
                                {t('analytics.summary.reports')}
                            </Link>
                        </Button>
                        <Button asChild>
                            <Link to={dashboardHref(base, firstDashboard, search)}>
                                <BarChart3 aria-hidden />
                                {t('analytics.summary.dashboards')}
                            </Link>
                        </Button>
                    </>
                }
            />
            <FilterBar params={params} update={update} period={summary.data?.period} asOf={summary.data?.as_of} fmt={fmt} periodOnly />
            <OrdersWithoutRate count={summary.data?.orders_without_rate} className="igr:mb-4" />
            <StaleLine query={summary} />
            {blockedByError(summary) ? (
                <ErrorState error={summary.error} onRetry={() => void summary.refetch()} />
            ) : summary.data === undefined || (showServices && services.isPending) ? (
                <SummarySkeleton />
            ) : (
                <div className={cn('igr:space-y-6 igr:transition-opacity', summary.isFetching && summary.isPlaceholderData && 'igr:opacity-60')} aria-busy={summary.isFetching}>
                    <ComparedAbove>
                        <DetailOpenerProvider value={opener}>
                            {audience.store || !showServices ? (
                                <StoreSummary data={summary.data.data} period={summary.data.period} fmt={fmt} base={base} compare={params.compare} todo={todo} chats={chats} />
                            ) : null}
                            {showServices && services.data ? (
                                <ServicesSummary
                                    results={services.data}
                                    summary={summary.data.data}
                                    period={summary.data.period}
                                    fmt={fmt}
                                    base={base}
                                    standalone={!audience.store}
                                    todo={audience.store ? null : todo}
                                    chats={audience.store ? null : chats}
                                />
                            ) : null}
                        </DetailOpenerProvider>
                    </ComparedAbove>
                    <StaleLine query={services} />
                    {blockedByError(services) && showServices ? <ErrorState error={services.error} onRetry={() => void services.refetch()} /> : null}
                    {todo === null ? recommendations : null}
                    <ExploreDashboards dashboards={dashboards} base={base} search={search} />
                </div>
            )}
            <DetailSheet
                ws={workspace.id}
                base={base}
                metric={detail}
                period="range"
                range={{ from: params.from, to: params.to }}
                can={{ open_chats: canChats, open_sales: true, see_names: seeNames, manage_agent: false }}
                onClose={() => setDetail(null)}
            />
        </>
    );
}

/** Con tan pocas filas, dos tarjetas lado a lado no se estiran para emparejarse: la corta quedaba medio vacía. */
const SHORT_LIST = 2;

/** Una de las dos columnas; en el celular sus tarjetas se acomodan con las de la otra (`order`). */
const COLUMN = 'igr:contents igr:lg:block igr:lg:space-y-4';

function SummarySkeleton() {
    return (
        <div className="igr:space-y-6" aria-busy>
            <Skeleton className="igr:h-56 igr:rounded-2xl" />
            <Skeleton className="igr:h-32 igr:rounded-xl" />
            <div className="igr:grid igr:gap-4 igr:lg:grid-cols-2">
                <Skeleton className="igr:h-72 igr:rounded-xl" />
                <Skeleton className="igr:h-72 igr:rounded-xl" />
            </div>
        </div>
    );
}

/** Las frases del resumen, en un párrafo. */
function Sentences({ items, context }: { items: Conclusion[]; context?: string | null }) {
    const { t } = useTranslation();
    return <>{items.map((c) => t(`analytics.summary.say.${c.key}`, { ...c.values, context: context ?? undefined })).join(' ')}</>;
}

/** Cambio frente al periodo de comparación, con flecha y texto (nunca solo color). */
function Change({ now, before, fmt }: { now: number; before: number | null | undefined; fmt: Formatters }) {
    const { t } = useTranslation();
    if (before === null || before === undefined) {
        return null;
    }
    if (before <= 0) {
        return now > 0 ? <Badge variant="info">{t('analytics.summary.new')}</Badge> : null;
    }
    const change = (now - before) / before;
    if (Math.abs(change) < 0.005) {
        return <span className="igr:text-caption igr:text-muted-foreground">{t('analytics.summary.same')}</span>;
    }
    return (
        <span className={cn('igr:text-caption igr:font-medium igr:tabular-nums', change > 0 ? 'igr:text-success' : 'igr:text-destructive')}>
            {change > 0 ? '↑' : '↓'} {fmt.percent(Math.abs(change), 0)}
        </span>
    );
}

/**
 * Una fila con barra (estrategia, canal, fuente): nombre (entero, en varias líneas si no cabe), cifra, barra proporcional al mayor y su
 * detalle. Sin `ratio` no lleva barra: con una sola fila siempre está llena y no compara nada.
 */
function BarRow({ name, value, ratio, detail, change, to }: { name: ReactNode; value: string; ratio?: number | undefined; detail?: ReactNode; change?: ReactNode; to?: string }) {
    const intent = useIntentPrefetch();
    const label = to ? (
        <Link to={to} {...intent(to)} className="igr:group igr:inline-flex igr:min-w-0 igr:items-center igr:gap-1 igr:font-medium igr:hover:text-primary igr:focus-visible:underline igr:outline-none">
            <span className="igr:min-w-0 igr:break-words">{name}</span>
            <ArrowUpRight className="igr:size-3.5 igr:shrink-0 igr:opacity-0 igr:transition-opacity igr:group-hover:opacity-100" aria-hidden />
        </Link>
    ) : (
        <span className="igr:min-w-0 igr:font-medium igr:break-words">{name}</span>
    );
    return (
        <li className="igr:py-2.5">
            <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-3 igr:text-support">
                <span className="igr:flex igr:min-w-0 igr:items-baseline igr:gap-2">{label}</span>
                <span className="igr:flex igr:shrink-0 igr:items-baseline igr:gap-2">
                    {change}
                    <span className="igr:font-semibold igr:tabular-nums">{value}</span>
                </span>
            </div>
            {ratio === undefined ? null : (
                <div className="igr:mt-1.5 igr:h-1.5 igr:w-full igr:rounded-full igr:bg-muted" aria-hidden>
                    <div className="igr:h-1.5 igr:rounded-full igr:bg-primary" style={{ width: `${Math.max(ratio > 0 ? 2 : 0, Math.min(1, ratio) * 100)}%` }} />
                </div>
            )}
            {detail ? <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">{detail}</p> : null}
        </li>
    );
}

function StoreSummary({
    data,
    period,
    fmt,
    base,
    compare,
    todo,
    chats,
}: {
    data: SummaryData;
    period: PeriodInfo;
    fmt: Formatters;
    base: string;
    compare: CompareMode;
    todo: ReactNode;
    chats: ReactNode;
}) {
    const { t } = useTranslation();
    const labels = useLabels();
    const conclude = useConclusion();
    const canManage = useCan('manageMarketing');
    const granularity = period.granularity;
    const channelName = (c: string) => t(`analytics.summary.channels.${c}`);
    const g = data.generated;
    const totals = data.sales.totals;
    const prev = data.sales.compare;
    const mode = compare === 'none' ? null : compare;
    const strategies = [...data.by_strategy].filter((r) => r.revenue > 0).sort((a, b) => b.revenue - a.revenue);
    const channels = [...data.by_channel].filter((r) => r.revenue > 0).sort((a, b) => b.revenue - a.revenue);
    const maxStrategy = strategies[0]?.revenue ?? 0;
    const maxChannel = channels[0]?.revenue ?? 0;
    type Row = SummaryData['series'][number];
    // El periodo de comparación punteado, los marcadores y la mayor caída junto a la cifra (0.33.0, R9).
    const before = mode !== null ? (data.previous_series ?? null) : null;
    const beforeRevenue = before ? previousValues(data.series.length, before, 'revenue') : null;
    const position = new Map(data.series.map((r, i) => [r.date, i]));
    const previousLabel = t(`analytics.chart.previous.${compare}`);
    const generatedBy = new Map((data.generated_series ?? []).map((r) => [r.date, r.total]));
    const drop = biggestDrop(
        data.series.map((r) => ({ date: r.date, value: r.revenue })),
        beforeRevenue,
        granularity,
        (v) => fmt.money(v),
        fmt,
    );
    const seriesColumns: Column<Row>[] = [
        { key: 'date', label: t('analytics.col.period'), render: (r) => fmt.bucket(r.date, granularity), value: (r) => r.date },
        { key: 'revenue', label: labels.metric('revenue'), align: 'right', render: (r) => fmt.money(r.revenue), value: (r) => r.revenue },
        ...(beforeRevenue
            ? [
                  {
                      key: 'previous',
                      label: previousLabel,
                      align: 'right' as const,
                      render: (r: Row) => {
                          const v = beforeRevenue[position.get(r.date) ?? -1];
                          return v === null || v === undefined ? '—' : fmt.money(v);
                      },
                      value: (r: Row) => beforeRevenue[position.get(r.date) ?? -1] ?? '',
                  },
              ]
            : []),
        { key: 'orders', label: labels.metric('orders'), align: 'right', render: (r) => fmt.number(r.orders), value: (r) => r.orders },
        ...(generatedBy.size > 0
            ? [
                  {
                      key: 'generated',
                      label: t('analytics.summary.money.column'),
                      align: 'right' as const,
                      render: (r: Row) => fmt.money(generatedBy.get(r.date) ?? 0),
                      value: (r: Row) => generatedBy.get(r.date) ?? 0,
                  },
              ]
            : []),
    ];

    return (
        <>
            <GeneratedHero
                total={g.total}
                orders={g.orders}
                sharePct={g.store_total > 0 ? g.share_pct : null}
                previousTotal={mode !== null ? (g.previous?.total ?? null) : null}
                series={data.generated_series}
                previousSeries={mode !== null ? data.generated_previous : null}
                period={period}
                granularity={granularity}
                fmt={fmt}
                eyebrow={t('analytics.summary.heroEyebrow')}
                narrative={<Sentences items={storeNarrative(data, fmt, channelName, t(`analytics.summary.against.${compare}`))} />}
                actions={<SeeStrategiesButton base={base} />}
                emptyAction={canManage ? <StartStrategyButton base={base} /> : null}
            />

            {todo}

            {chats}

            <TileGrid>
                <StatTile
                    label={labels.metric('revenue')}
                    unit="money"
                    value={totals.revenue}
                    previous={prev?.revenue}
                    compareMode={mode}
                    fmt={fmt}
                    help={t('analytics.summary.help.revenue')}
                    detail={{ metric: 'sales', label: t('home.detail.open.results_all_sales') }}
                    trend={data.series.map((r) => r.revenue)}
                />
                <StatTile label={labels.metric('orders')} unit="count" value={totals.orders} previous={prev?.orders} compareMode={mode} fmt={fmt} trend={data.series.map((r) => r.orders)} />
                <StatTile label={labels.metric('aov')} unit="money" value={totals.aov} previous={prev?.aov} compareMode={mode} fmt={fmt} help={t('analytics.summary.help.aov')} />
                <StatTile label={labels.metric('new_customers')} unit="count" value={totals.new_customers} previous={prev?.new_customers} compareMode={mode} fmt={fmt} help={t('analytics.summary.help.newCustomers')} />
            </TileGrid>

            <div className={cn('igr:grid igr:gap-4 igr:lg:grid-cols-2', Math.min(strategies.length, channels.length) <= SHORT_LIST && 'igr:items-start')}>
                <Card>
                    <CardHeader>
                        <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('analytics.summary.byStrategy')}</p>
                        <CardTitle>
                            {strategies[0] ? t('analytics.summary.byStrategyTop', { name: strategies[0].name, share: fmt.percent(g.total > 0 ? strategies[0].revenue / g.total : 0, 0) }) : t('analytics.summary.byStrategyEmpty')}
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        {strategies.length === 0 ? (
                            <p className="igr:text-support igr:text-muted-foreground">{t('analytics.summary.byStrategyHelp')}</p>
                        ) : (
                            <ul className="igr:divide-y">
                                {strategies.slice(0, 8).map((r) => (
                                    <BarRow
                                        key={r.key}
                                        name={r.name}
                                        value={fmt.money(r.revenue)}
                                        ratio={strategies.length > 1 ? r.revenue / maxStrategy : undefined}
                                        to={r.strategy ? `${base}/estrategias/${r.strategy}` : undefined}
                                        change={<Change now={r.revenue} before={r.previous} fmt={fmt} />}
                                        detail={[
                                            t('analytics.summary.sales', { count: r.orders, formatted: fmt.number(r.orders) }),
                                            r.conversions && r.conversions.count > 0
                                                ? t(`analytics.summary.conversions.${r.conversions.kind}`, { count: r.conversions.count, formatted: fmt.number(r.conversions.count), defaultValue: '' })
                                                : '',
                                            r.messages ? t('analytics.summary.messages', { count: r.messages, formatted: fmt.number(r.messages) }) : '',
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    />
                                ))}
                            </ul>
                        )}
                    </CardContent>
                </Card>
                <Card>
                    <CardHeader>
                        <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('analytics.summary.byChannel')}</p>
                        <CardTitle>
                            {channels[0] ? t('analytics.summary.byChannelTop', { channel: channelName(channels[0].channel), share: fmt.percent(g.total > 0 ? channels[0].revenue / g.total : 0, 0) }) : t('analytics.summary.byChannelEmpty')}
                        </CardTitle>
                        {channels.some((r) => r.chats > 0) ? <CardDescription>{t('analytics.summary.byChannelNote')}</CardDescription> : null}
                    </CardHeader>
                    <CardContent>
                        {channels.length === 0 ? (
                            <p className="igr:text-support igr:text-muted-foreground">{t('analytics.summary.byChannelHelp')}</p>
                        ) : (
                            <ul className="igr:divide-y">
                                {channels.map((r) => (
                                    <BarRow
                                        key={r.channel}
                                        name={channelName(r.channel)}
                                        value={fmt.money(r.revenue)}
                                        ratio={channels.length > 1 ? r.revenue / maxChannel : undefined}
                                        change={<Change now={r.revenue} before={r.previous} fmt={fmt} />}
                                        detail={[
                                            t(`analytics.summary.channelHelp.${r.channel}`),
                                            r.chats > 0 ? t(r.chats < r.revenue ? 'analytics.summary.channelChats' : 'analytics.summary.channelAllChats', { amount: fmt.money(r.chats) }) : '',
                                        ]
                                            .filter(Boolean)
                                            .join(' ')}
                                    />
                                ))}
                            </ul>
                        )}
                    </CardContent>
                </Card>
            </div>

            <Section
                kicker={t('analytics.summary.trend')}
                title={conclude(
                    trendConclusion(
                        labels.metric('revenue'),
                        totals.revenue,
                        prev?.revenue,
                        data.series.map((r) => ({ date: r.date, value: r.revenue })),
                        granularity,
                        (v) => fmt.money(v),
                        fmt,
                    ),
                    t('analytics.summary.trend'),
                )}
                description={drop ? t(`analytics.conclusion.${drop.key}`, drop.values) : t('analytics.summary.trendHelp')}
                help={drop ? t('analytics.summary.trendHelp') : undefined}
                chart={
                    <TrendChart
                        data={data.series}
                        metric="revenue"
                        label={labels.metric('revenue')}
                        unit="money"
                        granularity={granularity}
                        fmt={fmt}
                        height={220}
                        previous={before}
                        previousLabel={previousLabel}
                        markers={data.markers}
                    />
                }
                table={<DataTable columns={seriesColumns} rows={data.series} rowKey={(r) => r.date} />}
            />
        </>
    );
}

function ServicesSummary({
    results,
    summary,
    period,
    fmt,
    base,
    standalone,
    todo,
    chats,
}: {
    results: ServicesResults;
    summary: SummaryData;
    period: PeriodInfo;
    fmt: Formatters;
    base: string;
    standalone: boolean;
    todo: ReactNode;
    chats: ReactNode;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const labels = useLabels();
    // La cifra grande es la del Inicio y la del informe (0.76.0); «De dónde salió lo ganado» es su desglose.
    const generated = summary.generated;
    const groups = results.attribution.groups.filter((g) => g.count > 0).sort((a, b) => Number(b.value) - Number(a.value));
    const maxGroup = Number(groups[0]?.value ?? 0);
    const groupCount = (g: (typeof groups)[number]) => t(`analytics.summary.services.${g.key === 'charges' ? 'chargesN' : 'wonN'}`, { count: g.count, formatted: fmt.number(g.count) });
    // Los mensajes que ayudaron no son otra parte de la suma (0.84.0): cada venta ya está arriba, por donde llegó.
    const helped = [...results.attribution.flows.map((f) => ({ ...f, to: `flujos/${f.id}` })), ...results.attribution.campaigns.map((c) => ({ ...c, to: `campanas/${c.id}` }))].sort((a, b) => b.count - a.count);
    const stages = results.leads.funnel.stages.filter((s) => s.kind !== 'lost');
    const lost = results.leads.funnel.stages.find((s) => s.kind === 'lost');
    const top = stages[0]?.leads ?? 0;
    const appts = results.appointments;
    const quotes = results.quotes;
    const canQuote = useCan('useLeads');
    // Una tienda que vende en el chat (0.95.0) no agenda ni usa el cotizador: esas tarjetas salen si ya tiene de lo que hablar.
    const { byChat } = useBusiness();
    const showAppts = !byChat || appts.booked > 0 || appts.upcoming > 0;
    const showQuotes = !byChat || quotes.sent > 0;
    const sourceName = (row: ServicesResults['leads']['by_source'][number]) =>
        leadSourceName(row, (c) => t(`analytics.summary.services.source.${c}`, { defaultValue: t(`analytics.channel.${c}`, { defaultValue: c }) }));
    type Source = ServicesResults['leads']['by_source'][number];
    const sourceColumns: Column<Source>[] = [
        { key: 'channel', label: t('analytics.summary.services.sourceCol'), render: (r) => sourceName(r), value: (r) => sourceName(r) },
        { key: 'leads', label: t('analytics.summary.services.leadsCol'), align: 'right', render: (r) => fmt.number(r.leads), value: (r) => r.leads },
        { key: 'won', label: t('analytics.summary.services.wonCol'), align: 'right', render: (r) => fmt.number(r.won), value: (r) => r.won },
        { key: 'won_value', label: t('analytics.summary.services.valueCol'), align: 'right', render: (r) => fmt.money(Number(r.won_value)), value: (r) => Number(r.won_value) },
        { key: 'close_rate', label: t('analytics.summary.services.rateCol'), align: 'right', render: (r) => fmt.percent(r.close_rate, 1), value: (r) => r.close_rate },
    ];
    const bestSource = [...results.leads.by_source].sort((a, b) => b.leads - a.leads)[0];
    const drop = servicesDrop(results.leads.funnel.stages, fmt);

    return (
        <>
            {standalone ? (
                <>
                    <GeneratedHero
                        total={generated.total}
                        orders={generated.orders}
                        sharePct={generated.store_total > 0 ? generated.share_pct : null}
                        previousTotal={generated.previous?.total ?? null}
                        series={summary.generated_series}
                        previousSeries={summary.generated_previous}
                        period={period}
                        granularity={period.granularity}
                        fmt={fmt}
                        layers={false}
                        eyebrow={t('analytics.summary.services.heroEyebrow')}
                        narrative={<Sentences items={servicesNarrative(results, fmt, generated.total, generated.store_total)} context={workspace.vertical} />}
                        facts={[
                            {
                                value: (
                                    <Figure metric="sales" period="range" label={t('home.detail.open.results_all_sales')}>
                                        {fmt.money(generated.store_total)}
                                    </Figure>
                                ),
                                label: labels.metric('revenue'),
                            },
                            { value: fmt.number(results.won.count), label: t('analytics.summary.services.wonCount', { context: workspace.vertical ?? undefined }) },
                            ...(generated.store_total > 0 ? [{ value: fmt.percent(generated.share_pct / 100, 0), label: t('analytics.summary.services.platformShare') }] : []),
                        ]}
                        actions={
                            <Button asChild variant="outline">
                                <Link to={`${base}/leads`}>
                                    {t('analytics.summary.services.openLeads')}
                                    <ArrowRight aria-hidden />
                                </Link>
                            </Button>
                        }
                    />
                    {todo}
                    {chats}
                </>
            ) : (
                <h2 className="igr:text-section igr:font-semibold">{t('analytics.summary.services.sectionTitle')}</h2>
            )}

            <ServicesTiles results={results} fmt={fmt} {...(showAppts ? {} : { keys: SERVICES_TILES.filter((k) => !k.startsWith('appointments_')), className: 'igr:lg:grid-cols-4' })} />

            {/* Dos columnas que se llenan solas (0.84.0): con una sola fila, «De dónde salió lo ganado» dejaba media tarjeta en blanco al lado
                del embudo. En el celular van en orden: el embudo, lo ganado, las citas y las cotizaciones. */}
            <div className="igr:grid igr:gap-4 igr:lg:grid-cols-2 igr:lg:items-start">
                <div className={COLUMN}>
                    <Card>
                        <CardHeader>
                            <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('analytics.summary.services.funnel', { name: results.leads.funnel.pipeline.name })}</p>
                            <CardTitle>{drop ? t(`analytics.summary.say.${drop.key}`, drop.values) : t('analytics.summary.services.funnelEmpty')}</CardTitle>
                            {drop ? <CardDescription>{t('analytics.summary.services.funnelCohort')}</CardDescription> : null}
                        </CardHeader>
                        <CardContent>
                            <ol className="igr:space-y-3">
                                {stages.map((s) => (
                                    <li key={s.stage}>
                                        <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-3 igr:text-support">
                                            <span className="igr:font-medium">{s.label}</span>
                                            <span className="igr:tabular-nums">
                                                <span className="igr:font-semibold">{fmt.number(s.leads)}</span>
                                                <span className="igr:ml-2 igr:text-caption igr:text-muted-foreground">{fmt.percent(s.rate, 0)}</span>
                                            </span>
                                        </div>
                                        <div className="igr:mt-1 igr:h-2.5 igr:w-full igr:rounded igr:bg-muted" aria-hidden>
                                            <div className={cn('igr:h-2.5 igr:rounded', s.kind === 'won' ? 'igr:bg-success-icon' : 'igr:bg-primary')} style={{ width: `${top > 0 ? Math.max(s.leads > 0 ? 1 : 0, (s.leads / top) * 100) : 0}%` }} />
                                        </div>
                                    </li>
                                ))}
                            </ol>
                            {lost && lost.leads > 0 ? <p className="igr:mt-3 igr:text-caption igr:text-muted-foreground">{t('analytics.summary.services.lost', { count: lost.leads, label: lost.label })}</p> : null}
                        </CardContent>
                    </Card>
                    {showQuotes ? <Card className="igr:overflow-hidden igr:max-lg:order-3">
                        <CardHeader className="igr:pb-4 igr:sm:pb-4">
                            <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('analytics.summary.services.quotes')}</p>
                            <CardTitle>
                                {quotes.sent > 0
                                    ? t('analytics.summary.services.quotesTitle', { accepted: fmt.number(quotes.accepted), sent: fmt.number(quotes.sent), count: quotes.sent, amount: fmt.money(Number(quotes.accepted_value)) })
                                    : t('analytics.summary.services.quotesEmpty')}
                            </CardTitle>
                        </CardHeader>
                        {quotes.sent === 0 ? (
                            <CardContent className="igr:flex igr:flex-wrap igr:gap-2">
                                {canQuote ? (
                                    <Button asChild size="sm" variant="outline">
                                        <Link to={`${base}/leads?tab=cotizaciones&cotizar=nueva`}>{t('analytics.summary.services.makeQuote')}</Link>
                                    </Button>
                                ) : null}
                                <Button asChild size="sm" variant={canQuote ? 'ghost' : 'outline'}>
                                    <Link to={`${base}/en-el-sitio/cotizador`}>{t('analytics.summary.services.setupQuotes')}</Link>
                                </Button>
                            </CardContent>
                        ) : (
                            <FigureStrip bleed label={t('analytics.summary.services.quotes')}>
                                {(
                                    [
                                        ['sent', fmt.number(quotes.sent)],
                                        // Las que se hicieron en el panel, el chat o el agente (0.92.0) y las del cotizador: la que no se usa no sale.
                                        ...(quotes.made > 0 ? ([['made', fmt.number(quotes.made)]] as const) : []),
                                        ...(quotes.from_calculator > 0 || quotes.made === 0 ? ([['from_calculator', fmt.number(quotes.from_calculator)]] as const) : []),
                                        ['accepted', fmt.number(quotes.accepted)],
                                        ['acceptance_rate', fmt.percent(quotes.acceptance_rate, 0)],
                                    ] as const
                                ).map(([key, value]) => (
                                    <FigureItem key={key} label={t(`analytics.summary.services.quote.${key}`)} value={value} to={key === 'made' && canQuote ? `${base}/leads?tab=cotizaciones&estado=all` : undefined} />
                                ))}
                            </FigureStrip>
                        )}
                    </Card> : null}
                </div>
                <div className={COLUMN}>
                    <Card className="igr:max-lg:order-1">
                        <CardHeader>
                            <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('analytics.summary.services.attribution')}</p>
                            <CardTitle>
                                {groups[0] && Number(groups[0].value) > 0
                                    ? t('analytics.summary.services.attributionTop', { source: groups[0].label, amount: fmt.money(Number(groups[0].value)) })
                                    : t('analytics.summary.services.attributionEmpty')}
                            </CardTitle>
                            <CardDescription>{t('analytics.summary.services.attributionHelp')}</CardDescription>
                        </CardHeader>
                        <CardContent>
                            {groups.length === 0 ? (
                                <p className="igr:text-support igr:text-muted-foreground">{t('analytics.summary.services.attributionNone')}</p>
                            ) : groups.length === 1 ? (
                                // Una sola: el título ya dice cuál y cuánto; aquí solo cuántos fueron.
                                <p className="igr:text-support">{groups.map(groupCount)}</p>
                            ) : (
                                <ul className="igr:divide-y">
                                    {groups.map((g) => (
                                        <BarRow key={g.key} name={g.label} value={fmt.money(Number(g.value))} ratio={maxGroup > 0 ? Number(g.value) / maxGroup : 0} detail={groupCount(g)} />
                                    ))}
                                </ul>
                            )}
                            {helped.length > 0 ? (
                                <div className="igr:mt-3 igr:border-t igr:pt-3">
                                    <p className="igr:text-caption igr:text-muted-foreground">{t('analytics.summary.services.helped', { days: results.attribution.window_days })}</p>
                                    <ul className="igr:mt-1.5 igr:space-y-1 igr:text-support">
                                        {helped.map((row) => (
                                            <li key={row.id} className="igr:flex igr:justify-between igr:gap-3">
                                                <Link to={`${base}/${row.to}`} className="igr:truncate igr:hover:underline">
                                                    {row.name}
                                                </Link>
                                                <span className="igr:shrink-0 igr:text-muted-foreground igr:tabular-nums">{t('analytics.summary.services.wonN', { count: row.count, formatted: fmt.number(row.count) })}</span>
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            ) : null}
                        </CardContent>
                    </Card>
                    {showAppts ? <Card className="igr:overflow-hidden igr:max-lg:order-2">
                        <CardHeader className="igr:pb-4 igr:sm:pb-4">
                            <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('analytics.summary.services.appointments')}</p>
                            <CardTitle>
                                {appts.booked > 0 && appts.attendance_rate !== null
                                    ? t('analytics.summary.services.attendance', { rate: fmt.percent(appts.attendance_rate, 0), noShow: fmt.number(appts.no_show), count: appts.no_show })
                                    : t('analytics.summary.services.appointmentsEmpty')}
                            </CardTitle>
                        </CardHeader>
                        <FigureStrip bleed label={t('analytics.summary.services.appointments')}>
                            {(['booked', 'completed', 'no_show', 'cancelled'] as const).map((key) => (
                                <FigureItem key={key} label={t(`analytics.summary.services.appt.${key}`)} value={fmt.number(appts[key])} />
                            ))}
                        </FigureStrip>
                        {appts.upcoming > 0 ? (
                            <p className="igr:border-t igr:px-4 igr:py-3 igr:text-support igr:text-muted-foreground igr:sm:px-5">{t('analytics.summary.services.upcoming', { count: appts.upcoming })}</p>
                        ) : null}
                    </Card> : null}
                </div>
            </div>

            <Section
                kicker={t('analytics.summary.services.sources')}
                title={bestSource ? t('analytics.summary.services.sourcesTop', { source: sourceName(bestSource), count: bestSource.leads }) : t('analytics.summary.services.sources')}
                description={t('analytics.summary.services.sourcesHelp')}
                chart={
                    <BarList
                        rows={[...results.leads.by_source].sort((a, b) => b.leads - a.leads)}
                        label={sourceName}
                        value={(r) => r.leads}
                        format={(v) => fmt.number(v)}
                        detail={(r) => t('analytics.summary.services.sourceDetail', { won: fmt.number(r.won), value: fmt.money(Number(r.won_value)), rate: fmt.percent(r.close_rate, 0) })}
                    />
                }
                table={<DataTable columns={sourceColumns} rows={results.leads.by_source} rowKey={(r) => r.channel} />}
            />
        </>
    );
}

/**
 * Las 3 recomendaciones abiertas con más dinero en juego, para pasar de ver a hacer (0.61.0): tarjetas lado a lado con
 * lo que está en juego grande y el enlace a qué hacer, en vez de una lista de renglones.
 */
function Recommendations({ data, fmt, base }: { data: SummaryData; fmt: Formatters; base: string }) {
    const { t } = useTranslation();
    const intent = useIntentPrefetch();
    const items = [...data.insights].sort((a, b) => Number(b.impact ?? 0) - Number(a.impact ?? 0));
    return (
        <section aria-labelledby="results-recommendations">
            <div className="igr:mb-3 igr:flex igr:flex-wrap igr:items-end igr:justify-between igr:gap-2">
                <div className="igr:min-w-0">
                    <h2 id="results-recommendations" className="igr:flex igr:items-center igr:gap-1.5 igr:text-section igr:font-semibold">
                        <Lightbulb className="igr:size-4 igr:text-warning-icon" aria-hidden />
                        {t('analytics.summary.recommendations')}
                    </h2>
                    <p className="igr:text-support igr:text-muted-foreground">
                        {t('analytics.summary.recommendationsHelp')} <AsOf at={data.insights_at} of="review" nightly />
                    </p>
                </div>
                <Button asChild variant="ghost" size="sm">
                    <Link to={`${base}/hallazgos`}>
                        {t('analytics.summary.allRecommendations')}
                        <ArrowRight aria-hidden />
                    </Link>
                </Button>
            </div>
            {items.length === 0 ? (
                <p className="igr:flex igr:items-center igr:gap-2 igr:rounded-xl igr:border igr:border-dashed igr:bg-card igr:px-4 igr:py-3 igr:text-support igr:text-muted-foreground">
                    <CheckCircle2 className="igr:size-4 igr:text-success-icon" aria-hidden />
                    {t('analytics.summary.noRecommendations')}
                </p>
            ) : (
                <ul className="igr:grid igr:gap-3 igr:md:grid-cols-3">
                    {items.slice(0, 3).map((i) => {
                        const to = `${base}/hallazgos/${i.id}`;
                        const impact = i.impact !== null && Number(i.impact) > 0 ? Number(i.impact) : null;
                        return (
                            <li key={i.id} className="igr:min-w-0">
                                <Link
                                    to={to}
                                    {...intent(to)}
                                    className="igr:group igr:flex igr:h-full igr:flex-col igr:items-start igr:gap-2 igr:rounded-xl igr:border igr:bg-card igr:p-4 igr:shadow-xs igr:transition-[box-shadow,border-color] igr:outline-none igr:hover:border-primary/25 igr:hover:shadow-md igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                                >
                                    <SeverityBadge severity={i.severity} />
                                    {impact !== null ? (
                                        <p className="igr:flex igr:items-baseline igr:gap-1.5">
                                            <span className="igr:text-figure igr:font-semibold igr:tabular-nums">{t('common.about', { amount: fmt.estimate(impact) })}</span>
                                            <span className="igr:text-caption igr:text-muted-foreground">{t('analytics.summary.atStakeLabel')}</span>
                                        </p>
                                    ) : null}
                                    <p className="igr:line-clamp-3 igr:text-support igr:leading-5 igr:text-foreground">{i.title}</p>
                                    <span className="igr:mt-auto igr:inline-flex igr:items-center igr:gap-1 igr:text-support igr:font-medium igr:text-primary">
                                        {t('analytics.summary.whatToDo')}
                                        <ArrowRight className="igr:size-3.5 igr:transition-transform igr:group-hover:translate-x-0.5" aria-hidden />
                                    </span>
                                </Link>
                            </li>
                        );
                    })}
                </ul>
            )}
        </section>
    );
}

/** El ícono y el tono de cada tablero en «Mira el detalle» (decorativos: el nombre va al lado). */
const DASHBOARD_ICON: Record<DashboardSlug, [LucideIcon, IconTone]> = {
    overview: [BarChart3, 'indigo'],
    funnel: [Filter, 'violet'],
    channels: [Share2, 'sky'],
    customers: [Users, 'emerald'],
    products: [Package, 'amber'],
    searches: [Search, 'slate'],
    geography: [MapPin, 'rose'],
    coupons: [TicketPercent, 'orange'],
    messaging: [MessagesSquare, 'teal'],
    profitability: [PiggyBank, 'emerald'],
    services: [ClipboardList, 'violet'],
    hdyhau: [MessageCircleQuestion, 'sky'],
};

/** Los tableros que aplican al negocio, con su para qué, para seguir mirando el detalle. */
function ExploreDashboards({ dashboards, base, search }: { dashboards: DashboardSlug[]; base: string; search: string }) {
    const { t } = useTranslation();
    const intent = useIntentPrefetch();
    return (
        <section aria-labelledby="explore-title">
            <h2 id="explore-title" className="igr:mb-3 igr:text-section igr:font-semibold">
                {t('analytics.summary.explore')}
            </h2>
            <div className="igr:grid igr:grid-cols-2 igr:gap-3 igr:xl:grid-cols-3">
                {dashboards.map((d) => {
                    const to = dashboardHref(base, d, search);
                    return (
                        <Link
                            key={d}
                            to={to}
                            {...intent(to)}
                            className={cn('igr:group igr:flex igr:min-w-0 igr:flex-col igr:rounded-xl igr:border igr:bg-card igr:p-4 igr:shadow-xs igr:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring', CARD_LINK)}
                        >
                            <span className="igr:flex igr:gap-2.5 igr:text-body igr:font-semibold igr:max-sm:flex-col igr:sm:items-center">
                                <IconTile icon={DASHBOARD_ICON[d][0]} tone={DASHBOARD_ICON[d][1]} size="sm" />
                                <span className="igr:min-w-0 igr:flex-1 igr:sm:truncate">{t(`analytics.dashboards.${d}`)}</span>
                                <ArrowUpRight className="igr:size-4 igr:text-muted-foreground igr:opacity-0 igr:transition-opacity igr:group-hover:opacity-100 igr:max-sm:hidden" aria-hidden />
                            </span>
                            <span className="igr:mt-1 igr:hidden igr:text-support igr:text-muted-foreground igr:sm:block">{t(`analytics.descriptions.${d}`)}</span>
                        </Link>
                    );
                })}
            </div>
        </section>
    );
}
