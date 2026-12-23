import { KeyRound, RefreshCw, Search } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { Input, Select } from '@/components/ui/input';
import { ErrorState } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { AiProviderMark } from '@/features/ai-settings/AiProviderMark';
import { usdDigits } from '@/features/ai-settings/usage';
import { MeterStatus } from '@/features/billing/UsageMeter';
import { dailySeries } from '@/features/consumption/api';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDateTime, formatMoney, formatNumber, formatPeriod } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import {
    type ClientFilter,
    type PlatformAiUsage,
    accessNotice,
    budgetState,
    changeVsPrevious,
    clientCounts,
    filterClients,
    historyBars,
    marginState,
    pricesStale,
    usePlatformAiUsage,
    useSyncAiPrices,
    withShare,
} from './ai-usage-api';

/*
 * Plataforma → IA (0.71.0, modulos.md M21): cuánto se le paga este mes al proveedor de IA por la clave de la plataforma,
 * en qué se va (modelo, función, día), lo de cada cliente frente a su tope y a su plan, y lo de las claves propias (que
 * paga cada cliente en su proveedor). Es un estimado con los precios de lista; la cifra exacta está en la factura.
 */

const CLIENTS_SHOWN = 50;

function useFormat() {
    const { workspace } = useWorkspace();
    const locale = workspace.locale;
    return {
        locale,
        usd: (v: number) => new Intl.NumberFormat(locale, { style: 'currency', currency: 'USD', minimumFractionDigits: usdDigits(v), maximumFractionDigits: usdDigits(v) }).format(v),
        cop: (v: number) => formatMoney(v, 'COP', locale),
        n: (v: number) => formatNumber(v, locale),
    };
}

export function AiUsageTab() {
    const { t } = useTranslation();
    const [month, setMonth] = useState<string | null>(null);
    const usage = usePlatformAiUsage(month);
    const { locale } = useFormat();

    if (blockedByError(usage)) return <ErrorState error={usage.error} onRetry={() => void usage.refetch()} />;
    if (usage.isPending) return <Skeleton className="igr:h-96" />;
    const d = usage.data;
    const notice = accessNotice(d.access);

    return (
        <>
            <StaleLine query={usage} />
            <div className="igr:grid igr:gap-4">
                <div className="igr:flex igr:flex-wrap igr:items-end igr:justify-between igr:gap-3">
                    <div>
                        <h2 className="igr:text-body igr:font-semibold">{t('platform.ai.title')}</h2>
                        <p className="igr:text-body igr:text-muted-foreground">{t('platform.ai.description')}</p>
                    </div>
                    <label className="igr:grid igr:gap-1 igr:text-caption igr:text-muted-foreground">
                        {t('platform.ai.month')}
                        <Select value={d.month} onChange={(e) => setMonth(e.target.value === d.months[0] ? null : e.target.value)} className="igr:w-44">
                            {d.months.map((m) => (
                                <option key={m} value={m}>
                                    {formatPeriod(m, locale)}
                                </option>
                            ))}
                        </Select>
                    </label>
                </div>

                {notice !== null ? (
                    <Callout
                        tone={notice === 'own_only' ? 'info' : 'warning'}
                        title={t(`platform.ai.notice.${notice}.title`)}
                        action={
                            <Button asChild size="sm" variant="outline">
                                <Link to="?pestana=ajustes&seccion=ai">{t('platform.ai.notice.settings')}</Link>
                            </Button>
                        }
                    >
                        {t(`platform.ai.notice.${notice}.body`)}
                    </Callout>
                ) : null}

                <BillCard d={d} />
                <div className="igr:grid igr:gap-4 igr:lg:grid-cols-2">
                    <BreakdownCard title={t('platform.ai.byModel')} rows={withShare(d.models).map((r) => ({ key: r.model, label: r.model, ...r }))} useModelName />
                    <BreakdownCard
                        title={t('platform.ai.byFeature')}
                        rows={withShare(d.features).map((r) => ({ key: r.feature, label: t(`platformSettings.ai.features.${r.feature}.name`, { defaultValue: r.feature }), ...r }))}
                    />
                </div>
                <ClientsCard d={d} />
                <div className="igr:grid igr:gap-4 igr:lg:grid-cols-2">
                    <OwnKeysCard d={d} />
                    <HistoryCard d={d} />
                </div>
                <PricesCard d={d} />
            </div>
        </>
    );
}

function BillCard({ d }: { d: PlatformAiUsage }) {
    const { t } = useTranslation();
    const { usd, cop, n, locale } = useFormat();
    const b = d.bill;
    const change = changeVsPrevious(b.projected_usd ?? b.spent_usd, b.previous_usd);
    const days = dailySeries({ month: d.month, current: d.current, days: d.days, ai: { by_day: d.by_day } });
    const max = Math.max(0, ...days.map((r) => r.cost));
    const future = Math.max(0, d.days.total - days.length);

    return (
        <Card>
            <CardHeader>
                <CardTitle className="igr:flex igr:items-center igr:gap-2.5">
                    <AiProviderMark provider="anthropic" size="sm" />
                    {t(d.current ? 'platform.ai.bill.title' : 'platform.ai.bill.titleClosed', { provider: b.provider, month: formatPeriod(d.month, locale) })}
                </CardTitle>
                <CardDescription>{t('platform.ai.bill.help')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:grid igr:gap-4">
                <FigureStrip>
                    <FigureItem label={t(d.current ? 'platform.ai.bill.spent' : 'platform.ai.bill.total')} value={usd(b.spent_usd)} hint={b.cop !== null ? cop(b.cop) : undefined} />
                    <FigureItem
                        label={t('platform.ai.bill.projected')}
                        value={b.projected_usd !== null ? usd(b.projected_usd) : '—'}
                        hint={b.projected_usd !== null ? (b.projected_cop !== null ? cop(b.projected_cop) : undefined) : t(d.current ? 'platform.ai.bill.early' : 'platform.ai.bill.closed')}
                    />
                    <FigureItem
                        label={t('platform.ai.bill.previous')}
                        value={usd(b.previous_usd)}
                        hint={change !== null ? t(change >= 0 ? 'platform.ai.bill.up' : 'platform.ai.bill.down', { value: Math.abs(change) }) : undefined}
                    />
                    <FigureItem label={t('platform.ai.bill.calls')} value={n(b.requests)} hint={t('platform.ai.bill.tokens', { input: n(b.tokens_in + b.cache_read + b.cache_write), output: n(b.tokens_out) })} />
                </FigureStrip>
                {days.length > 1 && max > 0 ? (
                    <div className="igr:rounded-lg igr:bg-muted/40 igr:px-3 igr:pt-3 igr:pb-2">
                        <div role="img" aria-label={t('platform.ai.bill.byDay')} className="igr:flex igr:h-24 igr:items-end igr:gap-[3px] igr:border-b igr:border-border">
                            {days.map((r) => (
                                <span
                                    key={r.date}
                                    title={`${r.day} · ${usd(r.cost)}`}
                                    className="igr:min-w-0 igr:flex-1 igr:rounded-t-[3px] igr:bg-primary/75"
                                    style={{ height: `${Math.max((r.cost / max) * 100, r.cost > 0 ? 3 : 0)}%` }}
                                />
                            ))}
                            {Array.from({ length: future }, (_, i) => (
                                <span key={`f${i}`} aria-hidden className="igr:h-1 igr:min-w-0 igr:flex-1 igr:rounded-t-[3px] igr:bg-muted-foreground/15" />
                            ))}
                        </div>
                        <div aria-hidden className="igr:mt-1.5 igr:flex igr:justify-between igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                            <span>1</span>
                            <span>{Math.ceil(d.days.total / 2)}</span>
                            <span>{d.days.total}</span>
                        </div>
                    </div>
                ) : null}
                <p className="igr:text-caption igr:text-muted-foreground">{t('platform.ai.bill.note', { provider: b.provider })}</p>
            </CardContent>
        </Card>
    );
}

function BreakdownCard({ title, rows, useModelName = false }: { title: string; rows: { key: string; label: string; requests: number; cost_usd: number; share: number }[]; useModelName?: boolean }) {
    const { t, i18n } = useTranslation();
    const { usd, n } = useFormat();
    const name = (r: { key: string; label: string }) => (useModelName && i18n.exists(`platformSettings.ai.models.${r.key}.name`) ? t(`platformSettings.ai.models.${r.key}.name`) : r.label);
    return (
        <Card>
            <CardHeader className="igr:pb-3">
                <CardTitle className="igr:text-body">{title}</CardTitle>
            </CardHeader>
            <CardContent>
                {rows.length === 0 ? (
                    <p className="igr:text-body igr:text-muted-foreground">{t('platform.ai.none')}</p>
                ) : (
                    <ul className="igr:grid igr:gap-2.5 igr:text-body">
                        {rows.map((r) => (
                            <li key={r.key} className="igr:grid igr:gap-1">
                                <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-3">
                                    <span className="igr:min-w-0 igr:truncate">{name(r)}</span>
                                    <span className="igr:shrink-0 igr:tabular-nums">
                                        {usd(r.cost_usd)} <span className="igr:text-caption igr:text-muted-foreground">· {t('platform.ai.calls', { count: r.requests, n: n(r.requests) })}</span>
                                    </span>
                                </div>
                                <ShareBar value={r.share} />
                            </li>
                        ))}
                    </ul>
                )}
            </CardContent>
        </Card>
    );
}

function ClientsCard({ d }: { d: PlatformAiUsage }) {
    const { t } = useTranslation();
    const { usd, n } = useFormat();
    const [query, setQuery] = useState('');
    const [filter, setFilter] = useState<ClientFilter>('all');
    const [all, setAll] = useState(false);
    const counts = clientCounts(d.clients.list);
    const rows = filterClients(d.clients.list, query, filter);
    const shown = all ? rows : rows.slice(0, CLIENTS_SHOWN);

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('platform.ai.clients.title')}</CardTitle>
                <CardDescription>{t('platform.ai.clients.help')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:grid igr:gap-3">
                {d.clients.list.length === 0 ? (
                    <p className="igr:text-body igr:text-muted-foreground">{t('platform.ai.clients.none')}</p>
                ) : (
                    <>
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                            <div className="igr:relative igr:min-w-56 igr:flex-1">
                                <Search aria-hidden className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-2.5 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" />
                                <Input value={query} onChange={(e) => setQuery(e.target.value)} placeholder={t('platform.ai.clients.search')} aria-label={t('platform.ai.clients.search')} className="igr:pl-8" />
                            </div>
                            <SegmentedControl<ClientFilter>
                                value={filter}
                                onChange={setFilter}
                                label={t('platform.ai.clients.filter')}
                                size="sm"
                                options={(['all', 'budget', 'margin', 'own'] as const).map((f) => ({ value: f, label: t(`platform.ai.clients.filters.${f}`, { count: counts[f] }) }))}
                            />
                        </div>
                        {rows.length === 0 ? (
                            <p className="igr:text-body igr:text-muted-foreground">{t('platform.ai.clients.noMatch')}</p>
                        ) : (
                            <Table>
                                <THead>
                                    <TR>
                                        <TH>{t('platform.ai.clients.client')}</TH>
                                        <TH className="igr:text-right">{t('platform.ai.clients.platform')}</TH>
                                        <TH className="igr:text-right igr:max-md:hidden">{t('platform.ai.clients.projected')}</TH>
                                        <TH>{t('platform.ai.clients.budget')}</TH>
                                        <TH className="igr:max-md:hidden">{t('platform.ai.clients.plan')}</TH>
                                        <TH className="igr:text-right">{t('platform.ai.clients.own')}</TH>
                                    </TR>
                                </THead>
                                <TBody>
                                    {shown.map((c) => {
                                        const budget = budgetState(c.pct);
                                        const margin = marginState(c.plan_pct);
                                        return (
                                            <TR key={c.id}>
                                                <TD>
                                                    <p className="igr:font-medium">{c.name}</p>
                                                    {c.account !== null && c.account.name !== c.name ? <p className="igr:text-caption igr:text-muted-foreground">{c.account.name}</p> : null}
                                                </TD>
                                                <TD className="igr:text-right igr:tabular-nums">
                                                    {usd(c.platform_usd)}
                                                    <p className="igr:text-caption igr:text-muted-foreground">{t('platform.ai.calls', { count: c.platform_requests, n: n(c.platform_requests) })}</p>
                                                </TD>
                                                <TD className="igr:text-right igr:tabular-nums igr:max-md:hidden">{c.projected_usd !== null ? usd(c.projected_usd) : '—'}</TD>
                                                <TD>
                                                    {c.pct !== null ? (
                                                        <MeterStatus state={budget} label={t('platform.ai.clients.ofBudget', { pct: c.pct, budget: usd(c.budget_usd) })} />
                                                    ) : (
                                                        <span className="igr:text-caption igr:text-muted-foreground">{t('platform.ai.clients.noBudget')}</span>
                                                    )}
                                                </TD>
                                                <TD className="igr:max-md:hidden">
                                                    {c.plan !== null ? (
                                                        <div className="igr:grid igr:gap-0.5">
                                                            <span className="igr:text-caption">{c.plan.name}</span>
                                                            {c.plan_pct !== null ? <MeterStatus state={margin} label={t('platform.ai.clients.ofPlan', { pct: c.plan_pct })} /> : null}
                                                        </div>
                                                    ) : (
                                                        <span className="igr:text-caption igr:text-muted-foreground">—</span>
                                                    )}
                                                </TD>
                                                <TD className="igr:text-right igr:tabular-nums">
                                                    {c.own_usd > 0 || c.own_providers.length > 0 ? (
                                                        <>
                                                            {usd(c.own_usd)}
                                                            <p className="igr:text-caption igr:text-muted-foreground">{c.own_providers.map((p) => t(`platform.ai.providers.${p}`, { defaultValue: p })).join(', ')}</p>
                                                        </>
                                                    ) : (
                                                        <span className="igr:text-muted-foreground">—</span>
                                                    )}
                                                </TD>
                                            </TR>
                                        );
                                    })}
                                </TBody>
                            </Table>
                        )}
                        {!all && rows.length > CLIENTS_SHOWN ? (
                            <Button variant="ghost" size="sm" className="igr:justify-self-start" onClick={() => setAll(true)}>
                                {t('platform.ai.clients.showAll', { count: rows.length })}
                            </Button>
                        ) : null}
                        {d.clients.total > d.clients.list.length ? <p className="igr:text-caption igr:text-muted-foreground">{t('platform.ai.clients.capped', { shown: n(d.clients.list.length), total: n(d.clients.total) })}</p> : null}
                    </>
                )}
            </CardContent>
        </Card>
    );
}

function OwnKeysCard({ d }: { d: PlatformAiUsage }) {
    const { t } = useTranslation();
    const { usd, n } = useFormat();
    return (
        <Card>
            <CardHeader>
                <CardTitle className="igr:flex igr:items-center igr:gap-2">
                    <KeyRound aria-hidden className="igr:size-4" />
                    {t('platform.ai.own.title')}
                </CardTitle>
                <CardDescription>{t('platform.ai.own.help', { count: d.own.workspaces })}</CardDescription>
            </CardHeader>
            <CardContent className="igr:grid igr:gap-3">
                <Table>
                    <THead>
                        <TR>
                            <TH>{t('platform.ai.own.provider')}</TH>
                            <TH className="igr:text-right">{t('platform.ai.own.keys')}</TH>
                            <TH className="igr:text-right">{t('platform.ai.own.spent')}</TH>
                        </TR>
                    </THead>
                    <TBody>
                        {d.own.providers.map((p) => (
                            <TR key={p.provider}>
                                <TD>
                                    <span className="igr:flex igr:items-center igr:gap-2.5">
                                        <AiProviderMark provider={p.provider} size="sm" />
                                        {p.label}
                                    </span>
                                </TD>
                                <TD className="igr:text-right igr:tabular-nums">
                                    {n(p.keys)}
                                    {p.errors > 0 ? (
                                        <Badge variant="warning" className="igr:ml-1.5">
                                            {t('platform.ai.own.errors', { count: p.errors })}
                                        </Badge>
                                    ) : null}
                                </TD>
                                <TD className="igr:text-right igr:tabular-nums">
                                    {usd(p.usd)}
                                    <p className="igr:text-caption igr:text-muted-foreground">{t('platform.ai.calls', { count: p.requests, n: n(p.requests) })}</p>
                                </TD>
                            </TR>
                        ))}
                    </TBody>
                </Table>
                <p className="igr:text-caption igr:text-muted-foreground">{t('platform.ai.own.note', { value: usd(d.own.usd) })}</p>
            </CardContent>
        </Card>
    );
}

function HistoryCard({ d }: { d: PlatformAiUsage }) {
    const { t } = useTranslation();
    const { usd, locale } = useFormat();
    const rows = historyBars(d.history);
    return (
        <Card>
            <CardHeader className="igr:pb-3">
                <CardTitle>{t('platform.ai.history.title')}</CardTitle>
                <div className="igr:flex igr:flex-wrap igr:gap-x-4 igr:gap-y-1 igr:text-caption igr:text-muted-foreground">
                    <span className="igr:inline-flex igr:items-center igr:gap-1.5">
                        <span aria-hidden className="igr:size-2 igr:rounded-sm igr:bg-primary" />
                        {t('platform.ai.history.platform')}
                    </span>
                    <span className="igr:inline-flex igr:items-center igr:gap-1.5">
                        <span aria-hidden className="igr:size-2 igr:rounded-sm igr:bg-muted-foreground/40" />
                        {t('platform.ai.history.own')}
                    </span>
                </div>
            </CardHeader>
            <CardContent>
                <ul className="igr:grid igr:gap-3 igr:text-body">
                    {rows.map((r) => (
                        <li key={r.month} className={cn('igr:grid igr:gap-1.5 igr:rounded-lg igr:px-2 igr:py-1.5', r.month === d.month && 'igr:bg-muted/60')}>
                            <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-2">
                                <span className="igr:font-medium igr:first-letter:uppercase">{formatPeriod(r.month, locale)}</span>
                                <span className="igr:text-caption igr:tabular-nums igr:text-muted-foreground">
                                    {usd(r.platform_usd)} · {usd(r.own_usd)}
                                </span>
                            </div>
                            <span aria-hidden className="igr:flex igr:h-1.5 igr:overflow-hidden igr:rounded-full igr:bg-muted">
                                <span className="igr:flex igr:h-full igr:overflow-hidden igr:rounded-full" style={{ width: `${Math.max(r.share * 100, r.share > 0 ? 2 : 0)}%` }}>
                                    <span className="igr:h-full igr:bg-primary" style={{ width: `${r.platformShare * 100}%` }} />
                                    <span className="igr:h-full igr:flex-1 igr:bg-muted-foreground/40" />
                                </span>
                            </span>
                        </li>
                    ))}
                </ul>
            </CardContent>
        </Card>
    );
}

function PricesCard({ d }: { d: PlatformAiUsage }) {
    const { t, i18n } = useTranslation();
    const { locale } = useFormat();
    const sync = useSyncAiPrices();
    const list = d.prices.list;
    const money = (v: number) => new Intl.NumberFormat(locale, { style: 'currency', currency: 'USD', minimumFractionDigits: 0, maximumFractionDigits: 4 }).format(v);
    const stale = pricesStale(list.synced_at, new Date());
    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('platform.ai.prices.title')}</CardTitle>
                <CardDescription>{t('platform.ai.prices.help')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:grid igr:gap-4">
                <Table>
                    <THead>
                        <TR>
                            <TH>{t('platform.ai.prices.model')}</TH>
                            <TH className="igr:text-right">{t('platform.ai.prices.input')}</TH>
                            <TH className="igr:text-right">{t('platform.ai.prices.output')}</TH>
                            <TH className="igr:text-right igr:max-md:hidden">{t('platform.ai.prices.cacheRead')}</TH>
                            <TH className="igr:text-right igr:max-md:hidden">{t('platform.ai.prices.cacheWrite')}</TH>
                        </TR>
                    </THead>
                    <TBody>
                        {d.prices.claude.map((p) => (
                            <TR key={p.model}>
                                <TD>{i18n.exists(`platformSettings.ai.models.${p.model}.name`) ? t(`platformSettings.ai.models.${p.model}.name`) : p.model}</TD>
                                <TD className="igr:text-right igr:tabular-nums">{money(p.input)}</TD>
                                <TD className="igr:text-right igr:tabular-nums">{money(p.output)}</TD>
                                <TD className="igr:text-right igr:tabular-nums igr:max-md:hidden">{money(p.cache_read)}</TD>
                                <TD className="igr:text-right igr:tabular-nums igr:max-md:hidden">{money(p.cache_write)}</TD>
                            </TR>
                        ))}
                    </TBody>
                </Table>
                <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-3 igr:rounded-lg igr:border igr:p-3 igr:text-body">
                    <div className="igr:grid igr:gap-0.5">
                        <p className="igr:font-medium">{t('platform.ai.prices.list')}</p>
                        <p className="igr:text-caption igr:text-muted-foreground">
                            {list.synced_at !== null ? t('platform.ai.prices.synced', { count: list.count, date: formatDateTime(list.synced_at, locale) }) : t('platform.ai.prices.notSynced')}
                        </p>
                        {list.ok === false && list.error !== null ? <p className="igr:text-caption igr:text-destructive">{list.error}</p> : stale && list.synced_at !== null ? <p className="igr:text-caption igr:text-warning">{t('platform.ai.prices.stale')}</p> : null}
                    </div>
                    <Button
                        size="sm"
                        variant="outline"
                        loading={sync.isPending}
                        onClick={() =>
                            sync.mutate(undefined, {
                                onSuccess: (s) => toast.success(t('platform.ai.prices.done', { count: s.count })),
                                onError: () => toast.error(t('platform.ai.prices.failed')),
                            })
                        }
                    >
                        <RefreshCw aria-hidden />
                        {t('platform.ai.prices.sync')}
                    </Button>
                </div>
                <p className="igr:text-caption igr:text-muted-foreground">{t('platform.ai.prices.note')}</p>
            </CardContent>
        </Card>
    );
}

function ShareBar({ value }: { value: number }) {
    return (
        <span className="igr:block igr:h-1 igr:w-full igr:overflow-hidden igr:rounded-full igr:bg-muted" aria-hidden>
            <span className="igr:block igr:h-full igr:rounded-full igr:bg-primary/70" style={{ width: `${Math.max(value * 100, value > 0 ? 2 : 0)}%` }} />
        </span>
    );
}
