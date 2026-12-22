import { BarChart3, BellRing, ImageIcon, Send, ShoppingBag, Table2, UserCheck } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useLocation } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Select } from '@/components/ui/input';
import { ErrorState, PageHeader } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { StatCard, StatCardSkeleton, StatGrid } from '@/components/ui/stat-card';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { TrendChart } from '@/features/analytics/components/charts';
import { useFormatters } from '@/features/analytics/format';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatDate, formatDateTime, formatMoney, formatNumber, formatPercent } from '@/lib/format';
import { toast } from '@/stores/toast';
import { watchPushAvailable } from '@/features/onsite/push/push';
import {
    type MessageChannel,
    type WatchChannel,
    type WatchFilters,
    type WatchKind,
    type WatchSettings,
    type WatchSummary,
    SITE_DEFAULT_ACCENT,
    useCancelWatch,
    useSaveWatchSettings,
    useWatchSummary,
    useWatches,
} from './api';
import { StrategyPendingSteps } from '@/features/strategies/PendingSteps';
import { readableOn } from '@/lib/brand';
import { WatchPushTexts } from './WatchPushTexts';

const RANGES = [30, 90, 365] as const;
const CHANNELS: MessageChannel[] = ['whatsapp', 'email', 'sms'];
/** El orden en que se guardan los canales: los de plantilla y al final el navegador (0.57.0). */
const WATCH_CHANNELS: WatchChannel[] = [...CHANNELS, 'push'];
const KINDS: WatchKind[] = ['back_in_stock', 'price_drop'];

/** «Avísame» (M16): quién espera qué producto, los avisos enviados y lo que se vendió después. */
export function WatchesPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [days, setDays] = useState<number>(90);
    const summary = useWatchSummary(workspace.id, days);

    return (
        <>
            <PageHeader
                title={t('onsiteCommerce.watches.title')}
                description={t('onsiteCommerce.watches.description')}
                actions={
                    <SegmentedControl
                        label={t('onsiteCommerce.watches.range')}
                        value={String(days)}
                        onChange={(v) => setDays(Number(v))}
                        options={RANGES.map((d) => ({ value: String(d), label: t('onsiteCommerce.watches.days', { count: d }) }))}
                    />
                }
            />
            <StrategyPendingSteps screen="watches" />
            {summary.isPending ? (
                <div className="igr:space-y-5">
                    <StatGrid>
                        {[0, 1, 2, 3].map((i) => (
                            <StatCardSkeleton key={i} />
                        ))}
                    </StatGrid>
                    <Skeleton className="igr:h-72 igr:rounded-xl" />
                </div>
            ) : summary.isError ? (
                <ErrorState error={summary.error} onRetry={() => void summary.refetch()} />
            ) : (
                <div className="igr:space-y-5">
                    {summary.data.totals.active + summary.data.totals.notified + summary.data.totals.cancelled === 0 ? (
                        // Sin avisos todavía (0.61.0): cómo se ve en la tienda y qué le llega a la persona, en lugar de cuatro ceros.
                        <WatchExample />
                    ) : (
                        <>
                            <Kpis summary={summary.data} />
                            <div className="igr:grid igr:gap-5 igr:xl:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)]">
                                <WeeklyChart summary={summary.data} />
                                <TopProducts summary={summary.data} />
                            </div>
                            <WatchList />
                        </>
                    )}
                    <SettingsCard settings={summary.data.settings} pushAvailable={watchPushAvailable(summary.data)} />
                </div>
            )}
        </>
    );
}

function Kpis({ summary }: { summary: WatchSummary }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const s = summary.totals;
    return (
        <StatGrid>
            <StatCard
                label={t('onsiteCommerce.watches.kpi.active')}
                value={formatNumber(s.active, workspace.locale)}
                hint={t('onsiteCommerce.watches.kpi.activeSplit', { stock: s.active_back_in_stock, price: s.active_price_drop })}
                icon={BellRing}
                tone="sky"
            />
            <StatCard
                label={t('onsiteCommerce.watches.kpi.notified')}
                value={formatNumber(s.notified_in_range, workspace.locale)}
                hint={t('onsiteCommerce.watches.kpi.notifiedTotal', { count: s.notified })}
                icon={Send}
                tone="violet"
            />
            <StatCard
                label={t('onsiteCommerce.watches.kpi.buyers')}
                value={formatNumber(s.buyers_after, workspace.locale)}
                hint={
                    s.conversion_rate === null
                        ? t('onsiteCommerce.watches.kpi.noRate')
                        : t('onsiteCommerce.watches.kpi.rate', { rate: formatPercent(s.conversion_rate, workspace.locale, 1) })
                }
                icon={UserCheck}
                tone="emerald"
            />
            <StatCard
                label={t('onsiteCommerce.watches.kpi.revenue')}
                value={formatMoney(s.revenue_after, summary.currency, workspace.locale)}
                help={t('onsiteCommerce.watches.kpi.revenueHelp', { days: summary.sale_window_days, count: s.orders_after })}
                icon={ShoppingBag}
                tone="amber"
            />
        </StatGrid>
    );
}

/** Suscripciones o avisos por semana (una serie a la vez, en la gráfica perezosa de Resultados) y su vista de tabla. */
function WeeklyChart({ summary }: { summary: WatchSummary }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const fmt = useFormatters(summary.currency);
    const [asTable, setAsTable] = useState(false);
    const [metric, setMetric] = useState<'created' | 'notified'>('created');
    const week = (iso: string) => formatDate(iso, workspace.locale);

    return (
        <Card className="igr:min-w-0">
            <CardHeader className="igr:flex-row igr:flex-wrap igr:items-start igr:justify-between igr:gap-2">
                <div className="igr:min-w-0">
                    <CardTitle>{t('onsiteCommerce.watches.chart.title')}</CardTitle>
                    <CardDescription>{t('onsiteCommerce.watches.chart.help')}</CardDescription>
                </div>
                <Button variant="ghost" size="sm" onClick={() => setAsTable(!asTable)} aria-pressed={asTable}>
                    {asTable ? <BarChart3 aria-hidden /> : <Table2 aria-hidden />}
                    {asTable ? t('onsiteCommerce.watches.chart.asChart') : t('onsiteCommerce.watches.chart.asTable')}
                </Button>
            </CardHeader>
            <CardContent>
                {asTable ? (
                    <div className="igr:max-h-64 igr:overflow-auto">
                        <Table>
                            <THead>
                                <TR>
                                    <TH>{t('onsiteCommerce.watches.chart.week')}</TH>
                                    <TH className="igr:text-right">{t('onsiteCommerce.watches.chart.created')}</TH>
                                    <TH className="igr:text-right">{t('onsiteCommerce.watches.chart.notified')}</TH>
                                </TR>
                            </THead>
                            <TBody>
                                {summary.weekly.map((w) => (
                                    <TR key={w.week}>
                                        <TD>{week(w.week)}</TD>
                                        <TD className="igr:text-right igr:tabular-nums">{w.created}</TD>
                                        <TD className="igr:text-right igr:tabular-nums">{w.notified}</TD>
                                    </TR>
                                ))}
                            </TBody>
                        </Table>
                    </div>
                ) : (
                    <div className="igr:space-y-3">
                        <SegmentedControl
                            size="sm"
                            label={t('onsiteCommerce.watches.chart.metric')}
                            value={metric}
                            onChange={setMetric}
                            options={[
                                { value: 'created', label: t('onsiteCommerce.watches.chart.created') },
                                { value: 'notified', label: t('onsiteCommerce.watches.chart.notified') },
                            ]}
                        />
                        <TrendChart
                            data={summary.weekly.map((w) => ({ date: w.week, created: w.created, notified: w.notified }))}
                            metric={metric}
                            label={t(`onsiteCommerce.watches.chart.${metric}`)}
                            unit="count"
                            granularity="week"
                            fmt={fmt}
                            height={220}
                        />
                    </div>
                )}
            </CardContent>
        </Card>
    );
}

function TopProducts({ summary }: { summary: WatchSummary }) {
    const { t } = useTranslation();
    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('onsiteCommerce.watches.top.title')}</CardTitle>
                <CardDescription>{t('onsiteCommerce.watches.top.help')}</CardDescription>
            </CardHeader>
            <CardContent>
                {summary.top_products.length === 0 ? (
                    <p className="igr:py-6 igr:text-center igr:text-[13px] igr:text-muted-foreground">{t('onsiteCommerce.watches.top.empty')}</p>
                ) : (
                    <Table>
                        <THead>
                            <TR>
                                <TH>{t('onsiteCommerce.watches.top.product')}</TH>
                                <TH className="igr:text-right">{t('onsiteCommerce.watchKind.back_in_stock')}</TH>
                                <TH className="igr:text-right">{t('onsiteCommerce.watchKind.price_drop')}</TH>
                            </TR>
                        </THead>
                        <TBody>
                            {summary.top_products.map((p) => (
                                <TR key={p.id}>
                                    <TD className="igr:max-w-48">
                                        <span className="igr:block igr:truncate">{p.name ?? p.id}</span>
                                        <span className="igr:text-[11px] igr:text-muted-foreground">
                                            {p.in_stock ? t('onsiteCommerce.stock.in') : t('onsiteCommerce.stock.out')}
                                        </span>
                                    </TD>
                                    <TD className="igr:text-right igr:tabular-nums">{p.back_in_stock}</TD>
                                    <TD className="igr:text-right igr:tabular-nums">{p.price_drop}</TD>
                                </TR>
                            ))}
                        </TBody>
                    </Table>
                )}
            </CardContent>
        </Card>
    );
}

function WatchList() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const [filters, setFilters] = useState<WatchFilters>({ status: 'active', kind: '', page: 1 });
    const list = useWatches(workspace.id, filters);
    const cancel = useCancelWatch(workspace.id);
    const pages = list.data ? Math.max(1, Math.ceil(list.data.total / list.data.per_page)) : 1;

    return (
        <Card>
            <CardHeader className="igr:flex igr:flex-row igr:flex-wrap igr:items-center igr:justify-between igr:gap-2 igr:space-y-0">
                <CardTitle>{t('onsiteCommerce.watches.list.title')}</CardTitle>
                <div className="igr:flex igr:gap-2">
                    <Select
                        aria-label={t('onsiteCommerce.watches.list.status')}
                        value={filters.status}
                        onChange={(e) => setFilters({ ...filters, status: e.target.value as WatchFilters['status'], page: 1 })}
                        className="igr:w-36"
                    >
                        <option value="">{t('onsiteCommerce.watches.list.allStatuses')}</option>
                        {(['active', 'notified', 'cancelled'] as const).map((s) => (
                            <option key={s} value={s}>
                                {t(`onsiteCommerce.watchStatus.${s}`)}
                            </option>
                        ))}
                    </Select>
                    <Select
                        aria-label={t('onsiteCommerce.watches.list.kind')}
                        value={filters.kind}
                        onChange={(e) => setFilters({ ...filters, kind: e.target.value as WatchFilters['kind'], page: 1 })}
                        className="igr:w-44"
                    >
                        <option value="">{t('onsiteCommerce.watches.list.allKinds')}</option>
                        {KINDS.map((k) => (
                            <option key={k} value={k}>
                                {t(`onsiteCommerce.watchKind.${k}`)}
                            </option>
                        ))}
                    </Select>
                </div>
            </CardHeader>
            <CardContent>
                {list.isError ? (
                    <ErrorState error={list.error} onRetry={() => void list.refetch()} />
                ) : list.isPending ? (
                    <Skeleton className="igr:h-40" />
                ) : list.data.data.length === 0 ? (
                    <p className="igr:py-6 igr:text-center igr:text-[13px] igr:text-muted-foreground">{t('onsiteCommerce.watches.list.empty')}</p>
                ) : (
                    <>
                        <div className="igr:overflow-x-auto">
                            <Table>
                                <THead>
                                    <TR>
                                        <TH>{t('onsiteCommerce.watches.list.date')}</TH>
                                        <TH>{t('onsiteCommerce.watches.top.product')}</TH>
                                        <TH>{t('onsiteCommerce.watches.list.kind')}</TH>
                                        <TH>{t('onsiteCommerce.watches.list.contact')}</TH>
                                        <TH>{t('onsiteCommerce.watches.list.status')}</TH>
                                        {canManage ? <TH className="igr:w-0" /> : null}
                                    </TR>
                                </THead>
                                <TBody>
                                    {list.data.data.map((w) => (
                                        <TR key={w.id}>
                                            <TD className="igr:whitespace-nowrap igr:text-muted-foreground">{formatDate(w.created_at, workspace.locale, workspace.timezone)}</TD>
                                            <TD className="igr:max-w-56 igr:truncate">{w.product.name ?? w.product.id}</TD>
                                            <TD className="igr:whitespace-nowrap">
                                                {t(`onsiteCommerce.watchKind.${w.kind}`)}
                                                <span className="igr:ml-1 igr:text-xs igr:text-muted-foreground">· {t(`onsiteCommerce.channel.${w.channel}`)}</span>
                                            </TD>
                                            <TD>
                                                {w.contact ? (
                                                    <Link to={`/w/${workspace.id}/contactos/${w.contact.id}`} className="igr:hover:underline">
                                                        {w.contact.name ?? t('onsiteCommerce.watches.list.noName')}
                                                    </Link>
                                                ) : w.channel === 'push' ? (
                                                    <span className="igr:text-muted-foreground">{t('onsiteCommerce.watches.list.browserOnly')}</span>
                                                ) : (
                                                    <span className="igr:text-muted-foreground">—</span>
                                                )}
                                            </TD>
                                            <TD>
                                                <Badge variant={w.status === 'notified' ? 'success' : w.status === 'active' ? 'default' : 'outline'}>
                                                    {t(`onsiteCommerce.watchStatus.${w.status}`)}
                                                </Badge>
                                                <WatchDetail notifiedAt={w.notified_at} nextAttempt={w.next_attempt_at} reason={w.last_reason} />
                                            </TD>
                                            {canManage ? (
                                                <TD>
                                                    {w.status === 'active' ? (
                                                        <Button
                                                            variant="ghost"
                                                            size="sm"
                                                            loading={cancel.isPending && cancel.variables === w.id}
                                                            onClick={() =>
                                                                cancel.mutate(w.id, { onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined) })
                                                            }
                                                        >
                                                            {t('onsiteCommerce.watches.list.cancel')}
                                                        </Button>
                                                    ) : null}
                                                </TD>
                                            ) : null}
                                        </TR>
                                    ))}
                                </TBody>
                            </Table>
                        </div>
                        {pages > 1 ? (
                            <div className="igr:mt-3 igr:flex igr:items-center igr:justify-end igr:gap-2 igr:text-xs igr:text-muted-foreground">
                                <Button variant="outline" size="sm" disabled={filters.page <= 1} onClick={() => setFilters({ ...filters, page: filters.page - 1 })}>
                                    {t('common.previous')}
                                </Button>
                                {t('onsiteCommerce.pagination', { page: filters.page, pages })}
                                <Button variant="outline" size="sm" disabled={filters.page >= pages} onClick={() => setFilters({ ...filters, page: filters.page + 1 })}>
                                    {t('common.next')}
                                </Button>
                            </div>
                        ) : null}
                    </>
                )}
            </CardContent>
        </Card>
    );
}

const KNOWN_REASONS = [
    'frequency_cap',
    'no_template',
    'no_channel',
    'no_consent',
    'unsubscribed',
    'suppressed',
    'outside_hours',
    'sunday',
    'holiday',
    'frequency_day',
    'frequency_week',
    'channel_unavailable',
    'expired',
    'product_gone',
    'cancelled_by_team',
    'disabled',
];

function WatchDetail({ notifiedAt, nextAttempt, reason }: { notifiedAt: string | null; nextAttempt: string | null; reason: string | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    let text: string | null = null;
    if (notifiedAt) {
        text = t('onsiteCommerce.watches.list.notifiedAt', { date: formatDateTime(notifiedAt, workspace.locale, workspace.timezone) });
    } else if (reason) {
        const why = KNOWN_REASONS.includes(reason) ? t(`onsiteCommerce.reason.${reason}`) : reason;
        text = nextAttempt ? t('onsiteCommerce.watches.list.retry', { why, date: formatDateTime(nextAttempt, workspace.locale, workspace.timezone) }) : why;
    }
    return text ? <span className="igr:mt-0.5 igr:block igr:text-[11px] igr:text-muted-foreground">{text}</span> : null;
}

function SettingsCard({ settings, pushAvailable }: { settings: WatchSettings; pushAvailable: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const save = useSaveWatchSettings(workspace.id);
    const onError = (e: unknown) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined);
    // El navegador solo se ofrece si los avisos del navegador están encendidos; si no, se guarda como estaba.
    const channels: WatchChannel[] = pushAvailable ? WATCH_CHANNELS : CHANNELS;
    const toggleChannel = (c: WatchChannel, on: boolean) => {
        const next = on ? [...settings.channels, c] : settings.channels.filter((x) => x !== c);
        save.mutate({ channels: WATCH_CHANNELS.filter((x) => next.includes(x)) }, { onError });
    };

    // «Elegir la plantilla» (0.81.0) llega aquí con `#ajustes`.
    const { hash } = useLocation();
    useEffect(() => {
        if (hash === '#ajustes') document.getElementById('ajustes')?.scrollIntoView({ block: 'start' });
    }, [hash]);
    const noWaTemplate = settings.channels.includes('whatsapp') && !settings.available_templates.some((tpl) => tpl.channel === 'whatsapp');

    return (
        <Card id="ajustes" className="igr:scroll-mt-20">
            <CardHeader>
                <CardTitle>{t('onsiteCommerce.watches.settings.title')}</CardTitle>
                <CardDescription>{t('onsiteCommerce.watches.settings.help')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:space-y-4 igr:text-[13px]">
                <label className="igr:flex igr:items-center igr:gap-2">
                    <input
                        type="checkbox"
                        checked={settings.enabled}
                        disabled={!canManage || save.isPending}
                        onChange={(e) => save.mutate({ enabled: e.target.checked }, { onError })}
                    />
                    {t('onsiteCommerce.watches.settings.enabled')}
                </label>
                <fieldset className="igr:space-y-1.5">
                    <legend className="igr:mb-1 igr:text-xs igr:font-medium igr:text-muted-foreground">{t('onsiteCommerce.watches.settings.channels')}</legend>
                    <div className="igr:flex igr:flex-wrap igr:gap-4">
                        {channels.map((c) => (
                            <label key={c} className="igr:flex igr:items-center igr:gap-1.5">
                                <input
                                    type="checkbox"
                                    checked={settings.channels.includes(c)}
                                    disabled={!canManage || save.isPending}
                                    onChange={(e) => toggleChannel(c, e.target.checked)}
                                />
                                {t(`onsiteCommerce.channel.${c}`)}
                            </label>
                        ))}
                    </div>
                </fieldset>
                <div className="igr:overflow-x-auto">
                    <Table>
                        <THead>
                            <TR>
                                <TH>{t('onsiteCommerce.watches.settings.template')}</TH>
                                {CHANNELS.map((c) => (
                                    <TH key={c}>{t(`onsiteCommerce.channel.${c}`)}</TH>
                                ))}
                            </TR>
                        </THead>
                        <TBody>
                            {KINDS.map((kind) => (
                                <TR key={kind}>
                                    <TD className="igr:whitespace-nowrap igr:font-medium">{t(`onsiteCommerce.watchKind.${kind}`)}</TD>
                                    {CHANNELS.map((channel) => {
                                        const library = settings.library[kind][channel];
                                        const options = settings.available_templates.filter((tpl) => tpl.channel === channel);
                                        return (
                                            <TD key={channel} className="igr:min-w-44">
                                                <Select
                                                    aria-label={t('onsiteCommerce.watches.settings.templateFor', {
                                                        kind: t(`onsiteCommerce.watchKind.${kind}`),
                                                        channel: t(`onsiteCommerce.channel.${channel}`),
                                                    })}
                                                    value={settings.templates[kind][channel] ?? ''}
                                                    disabled={!canManage || save.isPending}
                                                    onChange={(e) =>
                                                        save.mutate({ templates: { [kind]: { [channel]: e.target.value === '' ? null : e.target.value } } }, { onError })
                                                    }
                                                >
                                                    <option value="">{library ? t('onsiteCommerce.watches.settings.library') : t('onsiteCommerce.watches.settings.none')}</option>
                                                    {options.map((tpl) => (
                                                        <option key={tpl.id} value={tpl.id}>
                                                            {tpl.name}
                                                        </option>
                                                    ))}
                                                </Select>
                                            </TD>
                                        );
                                    })}
                                </TR>
                            ))}
                        </TBody>
                    </Table>
                </div>
                <p className="igr:text-xs igr:text-muted-foreground">
                    {t('onsiteCommerce.watches.settings.whatsappNote')}{' '}
                    {noWaTemplate ? (
                        <Link to={`/w/${workspace.id}/canales/plantillas-whatsapp`} className="igr:font-medium igr:text-foreground igr:hover:underline">
                            {t('onsiteCommerce.watches.settings.whatsappCreate')}
                        </Link>
                    ) : null}
                </p>
                {pushAvailable ? (
                    <WatchPushTexts settings={settings} canManage={canManage} />
                ) : (
                    <p className="igr:text-xs igr:text-muted-foreground" data-watch-push-off>
                        {t('onsiteCommerce.watches.settings.pushOff')}{' '}
                        <Link to={`/w/${workspace.id}/en-el-sitio/avisos-del-navegador`} className="igr:font-medium igr:text-foreground igr:hover:underline">
                            {t('onsiteCommerce.watches.settings.pushOffLink')}
                        </Link>
                    </p>
                )}
            </CardContent>
        </Card>
    );
}

/**
 * Sin avisos todavía (0.61.0): a un lado cómo funciona; al otro, la ficha de un producto agotado con «Avísame cuando
 * vuelva» abierto (como lo pinta la tienda) y el mensaje que le llega a la persona. Todo marcado «Ejemplo».
 */
function WatchExample() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const accent = workspace.brand_kit?.color && /^#[0-9a-f]{6}$/i.test(workspace.brand_kit.color) ? workspace.brand_kit.color : SITE_DEFAULT_ACCENT;
    const k = 'onsiteCommerce.watches.example';
    return (
        <Card className="igr:grid igr:overflow-hidden igr:lg:grid-cols-[minmax(0,0.9fr)_minmax(0,1.1fr)]">
            <div className="igr:flex igr:flex-col igr:gap-5 igr:p-6 igr:lg:p-8">
                <div className="igr:space-y-2">
                    <h2 className="igr:text-section igr:font-semibold">{t('onsiteCommerce.watches.empty.title')}</h2>
                    <p className="igr:text-body igr:text-muted-foreground">{t('onsiteCommerce.watches.empty.description')}</p>
                </div>
                <ol className="igr:space-y-3">
                    {[1, 2, 3].map((n) => (
                        <li key={n} className="igr:flex igr:gap-3 igr:text-support">
                            <span className="igr:grid igr:size-6 igr:shrink-0 igr:place-items-center igr:rounded-full igr:bg-muted igr:text-caption igr:font-semibold">{n}</span>
                            <span className="igr:text-muted-foreground">{t(`onsiteCommerce.watches.empty.step${n}`)}</span>
                        </li>
                    ))}
                </ol>
                <p className="igr:mt-auto igr:text-caption igr:text-muted-foreground">{t(`${k}.settingsHint`)}</p>
            </div>
            <div className="igr:relative igr:grid igr:items-center igr:gap-5 igr:border-t igr:bg-muted/50 igr:px-6 igr:pt-14 igr:pb-6 igr:sm:grid-cols-[minmax(0,1fr)_minmax(0,0.85fr)] igr:lg:border-t-0 igr:lg:border-l igr:lg:px-8 igr:lg:pb-8">
                <Badge variant="outline" className="igr:absolute igr:top-4 igr:left-4">
                    {t(`${k}.badge`)}
                </Badge>
                <figure aria-label={t(`${k}.productLabel`)} className="igr:rounded-xl igr:border igr:bg-white igr:p-4 igr:text-slate-900 igr:shadow-sm">
                    <div className="igr:grid igr:h-28 igr:place-items-center igr:rounded-lg igr:bg-slate-100 igr:text-slate-400">
                        <ImageIcon className="igr:size-8" aria-hidden />
                    </div>
                    <p className="igr:mt-3 igr:text-[15px] igr:font-semibold">{t(`${k}.product`)}</p>
                    <p className="igr:flex igr:items-center igr:gap-2 igr:text-[14px]">
                        {t(`${k}.price`)}
                        <span className="igr:rounded igr:bg-slate-100 igr:px-1.5 igr:py-0.5 igr:text-[11px] igr:font-semibold igr:text-slate-600">{t(`${k}.out`)}</span>
                    </p>
                    <div className="igr:mt-3 igr:space-y-2 igr:text-[13px]">
                        <p className="igr:font-semibold">{t(`${k}.field`)}</p>
                        <div className="igr:flex igr:gap-2">
                            <span className="igr:h-9 igr:flex-1 igr:rounded-lg igr:border igr:border-slate-400 igr:px-2.5 igr:leading-9 igr:text-slate-500">ana@correo.com</span>
                            <span className="igr:rounded-lg igr:px-3 igr:leading-9 igr:font-medium" style={{ background: accent, color: readableOn(accent) }}>
                                {t(`${k}.submit`)}
                            </span>
                        </div>
                        <p className="igr:flex igr:items-start igr:gap-1.5 igr:text-[12px] igr:text-slate-600">
                            <span className="igr:mt-0.5 igr:size-3.5 igr:shrink-0 igr:rounded-[3px] igr:border igr:border-slate-400" />
                            {t(`${k}.consent`)}
                        </p>
                    </div>
                </figure>
                <div className="igr:space-y-2">
                    <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t(`${k}.arrives`)}</p>
                    <div className="igr:rounded-lg igr:bg-muted/60 igr:p-3">
                        <p className="igr:ml-auto igr:w-fit igr:max-w-[90%] igr:rounded-lg igr:rounded-tr-sm igr:bg-success/15 igr:px-3 igr:py-2 igr:text-[13px] igr:break-words igr:text-foreground">
                            {t(`${k}.message`)}
                        </p>
                    </div>
                </div>
            </div>
        </Card>
    );
}

