import { ImageIcon } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useLocation } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { StoreOnly } from '@/components/StoreOnly';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardHeading } from '@/components/ui/card';
import { Field } from '@/components/ui/field';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { Checkbox, Select } from '@/components/ui/input';
import { ErrorState, PageHeader } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { TrendChart } from '@/features/analytics/components/charts';
import { Section } from '@/features/analytics/components/Section';
import { useFormatters } from '@/features/analytics/format';
import { useAudience } from '@/features/onsite/audience';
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
import { blockedByError } from '@/lib/staleQuery';
import { WatchPushTexts } from './WatchPushTexts';

const RANGES = [30, 90, 365] as const;
const CHANNELS: MessageChannel[] = ['whatsapp', 'email', 'sms'];
/** El orden en que se guardan los canales: los de plantilla y al final el navegador (0.57.0). */
const WATCH_CHANNELS: WatchChannel[] = [...CHANNELS, 'push'];
const KINDS: WatchKind[] = ['back_in_stock', 'price_drop'];

/** «Avísame» (M16): quién espera qué producto, los avisos enviados y lo que se vendió después. */
export function WatchesPage() {
    const { t } = useTranslation();
    const { store } = useAudience();
    if (store) return <Watches />;
    return (
        <>
            <PageHeader title={t('onsiteCommerce.watches.title')} description={t('onsiteCommerce.watches.description')} />
            <StoreOnly />
        </>
    );
}

function Watches() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [days, setDays] = useState<number>(90);
    const summary = useWatchSummary(workspace.id, days);
    const totals = summary.data?.totals;
    // Sin avisos todavía no hay nada que filtrar por fecha.
    const any = totals !== undefined && totals.active + totals.notified + totals.cancelled > 0;

    return (
        <>
            <PageHeader
                title={t('onsiteCommerce.watches.title')}
                description={t('onsiteCommerce.watches.description')}
                actions={
                    any ? (
                        <SegmentedControl
                            label={t('onsiteCommerce.watches.range')}
                            value={String(days)}
                            onChange={(v) => setDays(Number(v))}
                            options={RANGES.map((d) => ({ value: String(d), label: t('onsiteCommerce.watches.days', { count: d }) }))}
                        />
                    ) : undefined
                }
            />
            <StrategyPendingSteps screen="watches" />
            <StaleLine query={summary} />
            {summary.isPending ? (
                <div className="igr:space-y-4" aria-busy>
                    <Skeleton className="igr:h-24 igr:rounded-xl" />
                    <Skeleton className="igr:h-72 igr:rounded-xl" />
                </div>
            ) : blockedByError(summary) ? (
                <ErrorState error={summary.error} onRetry={() => void summary.refetch()} />
            ) : (
                <div className="igr:space-y-4">
                    {any ? (
                        <>
                            <Kpis summary={summary.data} />
                            <div className="igr:grid igr:items-start igr:gap-4 igr:xl:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)]">
                                <WeeklyChart summary={summary.data} />
                                <TopProducts summary={summary.data} />
                            </div>
                            <WatchList />
                        </>
                    ) : (
                        // Sin avisos todavía (0.61.0): cómo se ve en la tienda y qué le llega a la persona, en lugar de cuatro ceros.
                        <WatchExample />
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
    const n = (value: number) => formatNumber(value, workspace.locale);
    return (
        <FigureStrip label={t('onsiteCommerce.watches.kpi.label')}>
            <FigureItem
                size="lg"
                label={t('onsiteCommerce.watches.kpi.active')}
                value={n(s.active)}
                hint={t('onsiteCommerce.watches.kpi.activeSplit', { stock: n(s.active_back_in_stock), price: n(s.active_price_drop) })}
            />
            <FigureItem size="lg" label={t('onsiteCommerce.watches.kpi.notified')} value={n(s.notified_in_range)} hint={t('onsiteCommerce.watches.kpi.notifiedTotal', { count: s.notified })} />
            <FigureItem
                size="lg"
                label={t('onsiteCommerce.watches.kpi.buyers')}
                value={n(s.buyers_after)}
                hint={s.conversion_rate === null ? undefined : t('onsiteCommerce.watches.kpi.rate', { rate: formatPercent(s.conversion_rate, workspace.locale, 1) })}
            />
            <FigureItem
                size="lg"
                label={t('onsiteCommerce.watches.kpi.revenue')}
                value={formatMoney(s.revenue_after, summary.currency, workspace.locale)}
                help={t('onsiteCommerce.watches.kpi.revenueHelp', { days: summary.sale_window_days, count: s.orders_after })}
            />
        </FigureStrip>
    );
}

/** Suscripciones o avisos por semana (una serie a la vez, en la gráfica perezosa de Resultados) y su vista de tabla. */
function WeeklyChart({ summary }: { summary: WatchSummary }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const fmt = useFormatters(summary.currency);
    const [metric, setMetric] = useState<'created' | 'notified'>('created');
    return (
        <Section
            title={t('onsiteCommerce.watches.chart.title')}
            chart={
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
            }
            table={
                <div className="igr:max-h-72 igr:overflow-auto">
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
                                    <TD>{formatDate(w.week, workspace.locale, 'UTC')}</TD>
                                    <TD className="igr:text-right igr:tabular-nums">{w.created}</TD>
                                    <TD className="igr:text-right igr:tabular-nums">{w.notified}</TD>
                                </TR>
                            ))}
                        </TBody>
                    </Table>
                </div>
            }
        />
    );
}

function TopProducts({ summary }: { summary: WatchSummary }) {
    const { t } = useTranslation();
    if (summary.top_products.length === 0) return null;
    return (
        <Section title={t('onsiteCommerce.watches.top.title')} description={t('onsiteCommerce.watches.top.help')} flush>
            <Table>
                <THead>
                    <TR>
                        <TH>{t('onsiteCommerce.watches.top.product')}</TH>
                        <TH className="igr:text-right">{t('onsiteCommerce.watches.top.stock')}</TH>
                        <TH className="igr:text-right">{t('onsiteCommerce.watches.top.price')}</TH>
                    </TR>
                </THead>
                <TBody>
                    {summary.top_products.map((p) => (
                        <TR key={p.id}>
                            <TD className="igr:max-w-48">
                                <span className="igr:block igr:truncate">{p.name ?? p.id}</span>
                                <span className="igr:text-caption igr:text-muted-foreground">{p.in_stock ? t('onsiteCommerce.stock.in') : t('onsiteCommerce.stock.out')}</span>
                            </TD>
                            <TD className="igr:text-right igr:tabular-nums">{p.back_in_stock}</TD>
                            <TD className="igr:text-right igr:tabular-nums">{p.price_drop}</TD>
                        </TR>
                    ))}
                </TBody>
            </Table>
        </Section>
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
        <Section
            title={t('onsiteCommerce.watches.list.title')}
            flush
            actions={
                <div className="igr:flex igr:flex-wrap igr:gap-2">
                    <Select
                        aria-label={t('onsiteCommerce.watches.list.status')}
                        value={filters.status}
                        onChange={(e) => setFilters({ ...filters, status: e.target.value as WatchFilters['status'], page: 1 })}
                        className="igr:w-40"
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
                        className="igr:w-48"
                    >
                        <option value="">{t('onsiteCommerce.watches.list.allKinds')}</option>
                        {KINDS.map((k) => (
                            <option key={k} value={k}>
                                {t(`onsiteCommerce.watchKind.${k}`)}
                            </option>
                        ))}
                    </Select>
                </div>
            }
        >
            <StaleLine query={list} />
            {blockedByError(list) ? (
                <ErrorState error={list.error} onRetry={() => void list.refetch()} />
            ) : list.isPending ? (
                <Skeleton className="igr:h-40 igr:rounded-none" />
            ) : list.data.data.length === 0 ? (
                <p className="igr:border-t igr:px-4 igr:py-4 igr:text-support igr:text-muted-foreground igr:sm:px-5">{t('onsiteCommerce.watches.list.empty')}</p>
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
                                    {canManage ? (
                                        <TH className="igr:w-0">
                                            <span className="igr:sr-only">{t('onsiteCommerce.watches.list.cancel')}</span>
                                        </TH>
                                    ) : null}
                                </TR>
                            </THead>
                            <TBody>
                                {list.data.data.map((w) => (
                                    <TR key={w.id}>
                                        <TD className="igr:whitespace-nowrap igr:text-muted-foreground">{formatDate(w.created_at, workspace.locale, workspace.timezone)}</TD>
                                        <TD className="igr:max-w-56 igr:truncate">{w.product.name ?? w.product.id}</TD>
                                        <TD className="igr:whitespace-nowrap">
                                            {t(`onsiteCommerce.watchKind.${w.kind}`)}
                                            <span className="igr:ml-1 igr:text-muted-foreground">· {t(`onsiteCommerce.channel.${w.channel}`)}</span>
                                        </TD>
                                        <TD>
                                            {w.contact ? (
                                                <Link to={`/w/${workspace.id}/contactos/${w.contact.id}`} className="igr:hover:underline">
                                                    {w.contact.name ?? t('onsiteCommerce.watches.list.noName')}
                                                </Link>
                                            ) : w.channel === 'push' ? (
                                                <span className="igr:text-muted-foreground">{t('onsiteCommerce.watches.list.browserOnly')}</span>
                                            ) : (
                                                <span className="igr:text-muted-foreground/60">—</span>
                                            )}
                                        </TD>
                                        <TD>
                                            {/* El estado de siempre va como texto; con color, el que ya se cumplió. */}
                                            {w.status === 'notified' ? (
                                                <Badge variant="success">{t('onsiteCommerce.watchStatus.notified')}</Badge>
                                            ) : (
                                                <span className="igr:text-muted-foreground">{t(`onsiteCommerce.watchStatus.${w.status}`)}</span>
                                            )}
                                            <WatchDetail notifiedAt={w.notified_at} nextAttempt={w.next_attempt_at} reason={w.last_reason} />
                                        </TD>
                                        {canManage ? (
                                            <TD>
                                                {w.status === 'active' ? (
                                                    <Button
                                                        variant="ghost"
                                                        size="sm"
                                                        loading={cancel.isPending && cancel.variables === w.id}
                                                        onClick={() => cancel.mutate(w.id, { onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined) })}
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
                        <div className="igr:flex igr:items-center igr:justify-end igr:gap-2 igr:border-t igr:px-4 igr:py-3 igr:text-support igr:text-muted-foreground igr:sm:px-5">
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
        </Section>
    );
}

function WatchDetail({ notifiedAt, nextAttempt, reason }: { notifiedAt: string | null; nextAttempt: string | null; reason: string | null }) {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    let text: string | null = null;
    if (notifiedAt) {
        text = t('onsiteCommerce.watches.list.notifiedAt', { date: formatDateTime(notifiedAt, workspace.locale, workspace.timezone) });
    } else if (reason) {
        // Un motivo que el panel no conoce todavía se dice sin su código.
        const why = i18n.exists(`onsiteCommerce.reason.${reason}`) ? t(`onsiteCommerce.reason.${reason}`) : t('onsiteCommerce.reason.other');
        text = nextAttempt ? t('onsiteCommerce.watches.list.retry', { why, date: formatDateTime(nextAttempt, workspace.locale, workspace.timezone) }) : why;
    }
    return text ? <span className="igr:mt-0.5 igr:block igr:text-caption igr:text-muted-foreground">{text}</span> : null;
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

    const used = CHANNELS.filter((c) => settings.channels.includes(c));

    return (
        <Card id="ajustes" className="igr:scroll-mt-20">
            <CardHeading
                title={t('onsiteCommerce.watches.settings.title')}
                description={t('onsiteCommerce.watches.settings.help')}
                action={
                    <Switch
                        aria-label={t('onsiteCommerce.watches.settings.enabled')}
                        checked={settings.enabled}
                        disabled={!canManage || save.isPending}
                        onCheckedChange={(enabled) => save.mutate({ enabled }, { onError })}
                    />
                }
            />
            <div className="igr:space-y-5 igr:border-t igr:p-4 igr:text-support igr:sm:p-5">
                <fieldset>
                    <legend className="igr:mb-2 igr:font-medium">{t('onsiteCommerce.watches.settings.channels')}</legend>
                    <div className="igr:flex igr:flex-wrap igr:gap-x-5 igr:gap-y-2 igr:pointer-coarse:gap-y-4">
                        {channels.map((c) => (
                            <label key={c} className="igr:flex igr:items-center igr:gap-2">
                                <Checkbox checked={settings.channels.includes(c)} disabled={!canManage || save.isPending} onChange={(e) => toggleChannel(c, e.target.checked)} />
                                {t(`onsiteCommerce.channel.${c}`)}
                            </label>
                        ))}
                    </div>
                </fieldset>
                {used.length > 0
                    ? KINDS.map((kind) => (
                          <fieldset key={kind}>
                              <legend className="igr:mb-2 igr:font-medium">{t(`onsiteCommerce.watchKind.${kind}`)}</legend>
                              <div className="igr:grid igr:gap-3 igr:sm:grid-cols-3">
                                  {used.map((channel) => (
                                      <Field key={channel} label={<span className="igr:font-normal igr:text-muted-foreground">{t(`onsiteCommerce.channel.${channel}`)}</span>}>
                                          {(field) => (
                                              <Select
                                                  {...field}
                                                  value={settings.templates[kind][channel] ?? ''}
                                                  disabled={!canManage || save.isPending}
                                                  onChange={(e) => save.mutate({ templates: { [kind]: { [channel]: e.target.value === '' ? null : e.target.value } } }, { onError })}
                                              >
                                                  <option value="">{settings.library[kind][channel] ? t('onsiteCommerce.watches.settings.library') : t('onsiteCommerce.watches.settings.none')}</option>
                                                  {settings.available_templates
                                                      .filter((tpl) => tpl.channel === channel)
                                                      .map((tpl) => (
                                                          <option key={tpl.id} value={tpl.id}>
                                                              {tpl.name}
                                                          </option>
                                                      ))}
                                              </Select>
                                          )}
                                      </Field>
                                  ))}
                              </div>
                          </fieldset>
                      ))
                    : null}
                {settings.channels.includes('whatsapp') ? (
                    <p className="igr:text-muted-foreground">
                        {t('onsiteCommerce.watches.settings.whatsappNote')}{' '}
                        {noWaTemplate ? (
                            <Link to={`/w/${workspace.id}/canales/plantillas-whatsapp`} className="igr:font-medium igr:text-foreground igr:underline-offset-4 igr:hover:underline">
                                {t('onsiteCommerce.watches.settings.whatsappCreate')}
                            </Link>
                        ) : null}
                    </p>
                ) : null}
                {pushAvailable ? (
                    <WatchPushTexts settings={settings} canManage={canManage} />
                ) : (
                    <p className="igr:text-muted-foreground" data-watch-push-off>
                        {t('onsiteCommerce.watches.settings.pushOff')}{' '}
                        <Link to={`/w/${workspace.id}/en-el-sitio/avisos-del-navegador`} className="igr:font-medium igr:text-foreground igr:underline-offset-4 igr:hover:underline">
                            {t('onsiteCommerce.watches.settings.pushOffLink')}
                        </Link>
                    </p>
                )}
            </div>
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
                    <p className="igr:mt-3 igr:text-heading igr:font-semibold">{t(`${k}.product`)}</p>
                    <p className="igr:flex igr:items-center igr:gap-2 igr:text-body">
                        {t(`${k}.price`)}
                        <span className="igr:rounded igr:bg-slate-100 igr:px-1.5 igr:py-0.5 igr:text-caption igr:font-semibold igr:text-slate-600">{t(`${k}.out`)}</span>
                    </p>
                    <div className="igr:mt-3 igr:space-y-2 igr:text-support">
                        <p className="igr:font-semibold">{t(`${k}.field`)}</p>
                        <div className="igr:flex igr:gap-2">
                            <span className="igr:h-9 igr:flex-1 igr:rounded-lg igr:border igr:border-slate-400 igr:px-2.5 igr:leading-9 igr:text-slate-500">ana@correo.com</span>
                            <span className="igr:rounded-lg igr:px-3 igr:leading-9 igr:font-medium" style={{ background: accent, color: readableOn(accent) }}>
                                {t(`${k}.submit`)}
                            </span>
                        </div>
                        <p className="igr:flex igr:items-start igr:gap-1.5 igr:text-caption igr:text-slate-600">
                            <span className="igr:mt-0.5 igr:size-3.5 igr:shrink-0 igr:rounded-[3px] igr:border igr:border-slate-400" />
                            {t(`${k}.consent`)}
                        </p>
                    </div>
                </figure>
                <div className="igr:space-y-2">
                    <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t(`${k}.arrives`)}</p>
                    <div className="igr:rounded-lg igr:bg-muted/60 igr:p-3">
                        <p className="igr:ml-auto igr:w-fit igr:max-w-[90%] igr:rounded-lg igr:rounded-tr-sm igr:bg-success-soft igr:px-3 igr:py-2 igr:text-support igr:break-words igr:text-foreground">
                            {t(`${k}.message`)}
                        </p>
                    </div>
                </div>
            </div>
        </Card>
    );
}
