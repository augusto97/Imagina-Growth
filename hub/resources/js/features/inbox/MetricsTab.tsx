import { Bot, Clock, Download, Hand, MessagesSquare, Smile, Timer, Wallet } from 'lucide-react';
import { StaleLine } from '@/components/StaleLine';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROWS } from '@/components/ui/card';
import { HelpTip } from '@/components/ui/help-tip';
import { Input, Select } from '@/components/ui/input';
import { ErrorState } from '@/components/ui/misc';
import { StatCard, StatCardSkeleton, StatGrid } from '@/components/ui/stat-card';
import { TBody, TD, TH, THead, TR, Table } from '@/components/ui/table';
import { todayIn } from '@/features/analytics/params';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney, formatNumber, formatPercent } from '@/lib/format';
import { cn } from '@/lib/cn';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { type ListFilters, useInboxMetrics } from './api';
import { CallsMetrics } from './calls/CallsMetrics';
import { formatDuration, sellsOnline } from './lib';
import { lastDays, MAX_METRIC_DAYS, METRIC_DAYS, metricsExportUrl, type MetricsPeriod, rangeProblem } from './metricsPeriod';
import { OutcomesMetrics } from './outcomes/OutcomesMetrics';
import { PerfPanel } from './PerfPanel';
import { connectedWords, ratingAverage } from './serviceLevel';
import type { InboxMetrics } from './types';

/**
 * Métricas de la bandeja: qué tan rápido responde el equipo, cuánto resuelve, qué hace el agente con IA y, si vende en
 * línea, las ventas que salieron del chat; por persona, en la tabla. Con las llamadas de WhatsApp (0.35.0), su bloque. Desde la 0.88.0,
 * cómo terminaron los chats: esas cifras abren la lista (`onShow`).
 */
export function MetricsTab({ onShow }: { onShow: (filters: Partial<ListFilters>) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [period, setPeriod] = useState<MetricsPeriod>({ days: 30 });
    // Fechas propias (0.81.0): lo escrito; se piden cuando las dos sirven, y mientras tanto se sigue viendo lo anterior.
    const [dates, setDates] = useState<{ from: string; to: string } | null>(null);
    const today = todayIn(workspace.timezone);
    const problem = dates ? rangeProblem(dates.from, dates.to) : null;
    const setDate = (patch: Partial<{ from: string; to: string }>) => {
        if (!dates) return;
        const next = { ...dates, ...patch };
        setDates(next);
        if (rangeProblem(next.from, next.to) === null) setPeriod(next);
    };
    const pick = (value: string) => {
        if (value !== 'custom') {
            setDates(null);
            setPeriod({ days: Number(value) });
            return;
        }
        const start = 'days' in period ? lastDays(today, period.days) : period;
        setDates(start);
        setPeriod(start);
    };
    const m = useInboxMetrics(workspace.id, period);
    const money = (v: string) => formatMoney(v, workspace.currency, workspace.locale);
    const store = sellsOnline(workspace);
    const n = (v: number) => formatNumber(v, workspace.locale);
    const phone = useMedia(PHONE_QUERY);
    const canManage = useCan('manageInbox');
    // Nadie ha calificado y no hay un tiempo máximo: tres tarjetas con una raya no dicen nada; se dice cómo empezar (0.84.0).
    const noService = !m.data?.service?.enabled && (m.data?.rating?.count ?? 0) === 0 && (m.data?.rating?.ai.count ?? 0) === 0;

    return (
        <div className="igr:space-y-6">
            <div className="igr:flex igr:flex-wrap igr:items-end igr:justify-between igr:gap-3">
                <div>
                    <h2 className="igr:text-section igr:font-semibold igr:tracking-tight">{t('inbox.metrics.title')}</h2>
                    <p className="igr:text-support igr:text-muted-foreground">{t('inbox.metrics.subtitle')}</p>
                </div>
                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:max-sm:w-full">
                    <Select aria-label={t('inbox.metrics.period')} className="igr:w-auto igr:max-sm:flex-1" value={'days' in period && !dates ? String(period.days) : 'custom'} onChange={(e) => pick(e.target.value)}>
                        {METRIC_DAYS.map((d) => (
                            <option key={d} value={d}>
                                {t('inbox.metrics.days', { count: d })}
                            </option>
                        ))}
                        <option value="custom">{t('inbox.metrics.custom')}</option>
                    </Select>
                    {dates ? (
                        <div className="igr:flex igr:items-center igr:gap-1 igr:max-sm:order-last igr:max-sm:w-full">
                            <Input type="date" aria-label={t('inbox.metrics.from')} className="igr:w-auto igr:max-sm:flex-1" value={dates.from} max={today} onChange={(e) => setDate({ from: e.target.value })} />
                            <span className="igr:text-muted-foreground" aria-hidden>
                                –
                            </span>
                            <Input type="date" aria-label={t('inbox.metrics.to')} className="igr:w-auto igr:max-sm:flex-1" value={dates.to} max={today} onChange={(e) => setDate({ to: e.target.value })} />
                        </div>
                    ) : null}
                    {m.data ? (
                        <Button asChild variant="outline">
                            <a href={metricsExportUrl(workspace.id, period)} download onClick={() => toast.success(t('inbox.metrics.exporting'))}>
                                <Download aria-hidden />
                                {t('inbox.metrics.export')}
                            </a>
                        </Button>
                    ) : null}
                </div>
                {problem !== null && problem !== 'missing' ? (
                    <p role="alert" className="igr:w-full igr:text-support igr:text-destructive">
                        {t(`inbox.metrics.rangeProblem.${problem}`, { days: MAX_METRIC_DAYS })}
                    </p>
                ) : null}
            </div>
            <StaleLine query={m} />
            {blockedByError(m) ? (
                <ErrorState error={m.error} onRetry={() => void m.refetch()} />
            ) : (
                <>
                    <StatGrid>
                        {m.isPending ? (
                            Array.from({ length: 4 }, (_, i) => <StatCardSkeleton key={i} />)
                        ) : (
                            <>
                                <StatCard icon={MessagesSquare} label={t('inbox.metrics.opened')} value={n(m.data.opened)} hint={t('inbox.metrics.resolved', { count: m.data.resolved })} />
                                <StatCard
                                    icon={Clock}
                                    label={t('inbox.metrics.teamFirstResponse')}
                                    value={formatDuration(m.data.first_response.median)}
                                    hint={m.data.first_response.avg !== null ? t('inbox.metrics.avg', { value: formatDuration(m.data.first_response.avg) }) : t('inbox.metrics.noData')}
                                    help={t('inbox.metrics.firstResponseHelp')}
                                />
                                <StatCard
                                    icon={Timer}
                                    label={t('inbox.metrics.resolution')}
                                    value={formatDuration(m.data.resolution.median)}
                                    hint={m.data.resolution.avg !== null ? t('inbox.metrics.avg', { value: formatDuration(m.data.resolution.avg) }) : t('inbox.metrics.noData')}
                                    help={t('inbox.metrics.resolutionHelp')}
                                />
                                {store ? (
                                    <StatCard
                                        icon={Wallet}
                                        label={t('inbox.metrics.sales')}
                                        value={money(m.data.sales.revenue)}
                                        hint={t('inbox.metrics.orders', { count: m.data.sales.orders })}
                                        help={t('inbox.metrics.salesHelp')}
                                    />
                                ) : (
                                    <StatCard
                                        icon={Hand}
                                        label={t('inbox.metrics.handoffRate')}
                                        value={m.data.ai.handoff_rate !== null ? formatPercent(m.data.ai.handoff_rate, workspace.locale, 1) : '—'}
                                        hint={t('inbox.metrics.handoffs', { count: m.data.ai.handoffs })}
                                        help={t('inbox.metrics.handoffHelp')}
                                    />
                                )}
                            </>
                        )}
                    </StatGrid>
                    <OutcomesMetrics period={period} onShow={onShow} />
                    <section className="igr:space-y-3">
                        <h3 className="igr:flex igr:items-center igr:gap-2 igr:text-body igr:font-semibold">
                            <Bot className="igr:size-4 igr:text-ai-icon" aria-hidden />
                            {t('inbox.metrics.aiTitle')}
                        </h3>
                        <StatGrid>
                            {m.isPending ? (
                                Array.from({ length: 4 }, (_, i) => <StatCardSkeleton key={i} />)
                            ) : (
                                <>
                                    {/* Aparte de la del equipo (0.76.0): si se mezclan, la IA tapa lo que tarda una persona, o al revés. */}
                                    <StatCard
                                        label={t('inbox.metrics.aiFirstResponse')}
                                        value={formatDuration(m.data.ai.first_response.median)}
                                        hint={m.data.ai.first_response.avg !== null ? t('inbox.metrics.avg', { value: formatDuration(m.data.ai.first_response.avg) }) : t('inbox.metrics.noData')}
                                        help={t('inbox.metrics.aiFirstResponseHelp')}
                                    />
                                    <StatCard label={t('inbox.metrics.aiTurns')} value={n(m.data.ai.turns)} hint={t('inbox.metrics.aiReplied', { count: m.data.ai.replied })} help={t('inbox.metrics.aiTurnsHelp')} />
                                    {store ? (
                                        <StatCard
                                            label={t('inbox.metrics.handoffRate')}
                                            value={m.data.ai.handoff_rate !== null ? formatPercent(m.data.ai.handoff_rate, workspace.locale, 1) : '—'}
                                            hint={t('inbox.metrics.handoffs', { count: m.data.ai.handoffs })}
                                            help={t('inbox.metrics.handoffHelp')}
                                        />
                                    ) : (
                                        <StatCard label={t('inbox.metrics.aiMessages')} value={n(m.data.ai.messages)} hint={t('inbox.metrics.aiMessagesHint')} />
                                    )}
                                    {store ? (
                                        <StatCard
                                            label={t('inbox.metrics.aiSales')}
                                            value={money(m.data.sales.ai.revenue)}
                                            hint={t('inbox.metrics.orders', { count: m.data.sales.ai.orders })}
                                            help={t('inbox.metrics.aiSalesHelp')}
                                        />
                                    ) : (
                                        <StatCard label={t('inbox.metrics.aiHandoffs')} value={n(m.data.ai.handoffs)} hint={t('inbox.metrics.aiHandoffsHint')} />
                                    )}
                                </>
                            )}
                        </StatGrid>
                    </section>
                    {m.data?.rating || m.data?.service ? (
                        // Atención medible (0.47.0): lo que dicen los clientes y cuántas esperas pasaron el tiempo máximo.
                        <section className="igr:space-y-3">
                            <h3 className="igr:flex igr:items-center igr:gap-2 igr:text-body igr:font-semibold">
                                <Smile className="igr:size-4 igr:text-muted-foreground" aria-hidden />
                                {t('inbox.metrics.serviceTitle')}
                            </h3>
                            {noService ? (
                                <Card className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-x-6 igr:gap-y-3 igr:p-4 igr:sm:p-5">
                                    <p className="igr:max-w-prose igr:min-w-0 igr:text-support igr:text-muted-foreground">{t('inbox.metrics.serviceEmpty')}</p>
                                    {canManage ? (
                                        <Button asChild size="sm" variant="outline">
                                            <Link to="?tab=ajustes">{t('inbox.metrics.serviceSetup')}</Link>
                                        </Button>
                                    ) : null}
                                </Card>
                            ) : (
                                <div className="igr:grid igr:grid-cols-2 igr:gap-3 igr:sm:grid-cols-3 igr:max-sm:[&>*:last-child]:col-span-2">
                                    <StatCard
                                        label={t('inbox.metrics.rating')}
                                        value={ratingAverage(m.data.rating, workspace.locale)}
                                        hint={
                                            m.data.rating && m.data.rating.count > 0
                                                ? t('inbox.metrics.ratingHint', { count: m.data.rating.count, good: formatPercent(m.data.rating.good_pct, workspace.locale) })
                                                : t('inbox.metrics.ratingNone')
                                        }
                                        help={t('inbox.metrics.ratingHelp')}
                                    />
                                    <StatCard
                                        label={t('inbox.metrics.ratingAi')}
                                        value={ratingAverage(m.data.rating?.ai, workspace.locale)}
                                        hint={
                                            m.data.rating && m.data.rating.ai.count > 0
                                                ? t('inbox.metrics.ratingHint', { count: m.data.rating.ai.count, good: formatPercent(m.data.rating.ai.good_pct, workspace.locale) })
                                                : t('inbox.metrics.ratingNone')
                                        }
                                        help={t('inbox.metrics.ratingAiHelp')}
                                    />
                                    {/* Sin ícono, como las otras dos de la fila (0.59.0): con ícono quedaba más alta y desalineada. */}
                                    <StatCard
                                        label={t('inbox.metrics.late')}
                                        value={m.data.service?.enabled ? n(m.data.service.late) : '—'}
                                        hint={m.data.service?.enabled ? t('inbox.metrics.lateHint', { minutes: m.data.service.minutes }) : t('inbox.metrics.lateOff')}
                                        help={t('inbox.metrics.lateHelp')}
                                    />
                                </div>
                            )}
                        </section>
                    ) : null}
                    {m.data?.calls ? <CallsMetrics stats={m.data.calls} /> : null}
                    {m.data && m.data.agents.length > 0 ? (
                        <section className="igr:space-y-3">
                            <h3 className="igr:text-body igr:font-semibold">{t('inbox.metrics.byPerson')}</h3>
                            {phone ? (
                                <PeopleList people={m.data.agents} store={store} money={money} n={n} />
                            ) : (
                                <Card className="igr:overflow-hidden">
                                    <Table>
                                        <THead>
                                            <TR>
                                                <TH>{t('inbox.metrics.agent')}</TH>
                                                <TH className="igr:text-right">{t('inbox.metrics.conversations')}</TH>
                                                <TH className="igr:text-right">{t('inbox.metrics.messages')}</TH>
                                                <TH className="igr:text-right">
                                                    <span className="igr:inline-flex igr:items-center igr:gap-1">
                                                        {t('inbox.metrics.firstResponse')}
                                                        <HelpTip content={t('inbox.metrics.personFirstResponseHelp')} label={t('inbox.metrics.firstResponse')} />
                                                    </span>
                                                </TH>
                                                <TH className="igr:text-right">{t('inbox.metrics.closed')}</TH>
                                                <TH className="igr:text-right">{t('inbox.metrics.connected')}</TH>
                                                <TH className="igr:text-right">{t('inbox.metrics.rating')}</TH>
                                                {m.data.service?.enabled ? <TH className="igr:text-right">{t('inbox.metrics.lateShort')}</TH> : null}
                                                {store ? <TH className="igr:text-right">{t('inbox.metrics.sales')}</TH> : null}
                                            </TR>
                                        </THead>
                                        <TBody>
                                            {m.data.agents.map((a) => (
                                                <TR key={a.id}>
                                                    <TD className="igr:font-medium">
                                                        {a.name}
                                                        {a.gone ? (
                                                            <Badge className="igr:ml-1.5" title={t('inbox.metrics.goneHelp')}>
                                                                {t('inbox.metrics.gone')}
                                                            </Badge>
                                                        ) : null}
                                                    </TD>
                                                    <TD className="igr:text-right igr:tabular-nums">{n(a.conversations)}</TD>
                                                    <TD className="igr:text-right igr:tabular-nums">{n(a.messages)}</TD>
                                                    <TD className="igr:text-right igr:tabular-nums">{formatDuration(a.first_response.median)}</TD>
                                                    <TD className="igr:text-right igr:tabular-nums">{n(a.resolved)}</TD>
                                                    <TD className="igr:text-right igr:tabular-nums">{connectedWords(a.connected_seconds)}</TD>
                                                    <TD className="igr:text-right igr:tabular-nums">
                                                        {ratingAverage(a.rating, workspace.locale)}
                                                        {a.rating && a.rating.count > 0 ? <span className="igr:text-muted-foreground"> ({a.rating.count})</span> : null}
                                                    </TD>
                                                    {m.data.service?.enabled ? <TD className={cn('igr:text-right igr:tabular-nums', (a.late ?? 0) > 0 && 'igr:font-medium igr:text-destructive')}>{n(a.late ?? 0)}</TD> : null}
                                                    {store ? (
                                                        <TD className="igr:text-right igr:tabular-nums">
                                                            {money(a.revenue)} <span className="igr:text-muted-foreground">({a.orders})</span>
                                                        </TD>
                                                    ) : null}
                                                </TR>
                                            ))}
                                        </TBody>
                                    </Table>
                                </Card>
                            )}
                        </section>
                    ) : null}
                </>
            )}
            <PerfPanel />
        </div>
    );
}

/** Por persona en el celular (0.84.0): una fila por persona con lo que hizo en una línea; la tabla no cabía. */
function PeopleList({ people, store, money, n }: { people: InboxMetrics['agents']; store: boolean; money: (v: string) => string; n: (v: number) => string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <Card className="igr:overflow-hidden">
            <ul className={cn(CARD_ROWS, 'igr:border-t-0')}>
                {people.map((a) => (
                    <li key={a.id} className="igr:px-4 igr:py-3">
                        <p className="igr:flex igr:items-baseline igr:justify-between igr:gap-3">
                            <span className="igr:min-w-0 igr:truncate igr:text-body igr:font-medium">
                                {a.name}
                                {a.gone ? <Badge className="igr:ml-1.5">{t('inbox.metrics.gone')}</Badge> : null}
                            </span>
                            {store ? <span className="igr:shrink-0 igr:text-support igr:font-medium igr:tabular-nums">{money(a.revenue)}</span> : null}
                        </p>
                        <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground igr:tabular-nums">
                            {[
                                t('inbox.metrics.row.chats', { count: a.conversations, formatted: n(a.conversations) }),
                                t('inbox.metrics.row.messages', { count: a.messages, formatted: n(a.messages) }),
                                a.first_response.median !== null ? t('inbox.metrics.row.replies', { time: formatDuration(a.first_response.median) }) : null,
                                a.rating && a.rating.count > 0 ? t('inbox.metrics.row.rating', { score: ratingAverage(a.rating, workspace.locale) }) : null,
                                a.connected_seconds ? t('inbox.metrics.row.connected', { time: connectedWords(a.connected_seconds) }) : null,
                            ]
                                .filter(Boolean)
                                .join(' · ')}
                            {(a.late ?? 0) > 0 ? <span className="igr:text-destructive"> · {t('inbox.metrics.row.late', { count: a.late, formatted: n(a.late ?? 0) })}</span> : null}
                        </p>
                    </li>
                ))}
            </ul>
        </Card>
    );
}
