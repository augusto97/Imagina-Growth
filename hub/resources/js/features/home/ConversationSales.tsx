import { ArrowDownRight, ArrowUpRight, Clock, Minus } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Card } from '@/components/ui/card';
import { HelpTip } from '@/components/ui/help-tip';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber, formatPercent } from '@/lib/format';
import { agentSalesName } from './agentNames';
import { agentSales, funnelSteps, moneyTrend, salesSplit, savedTime } from './api';
import { Figure } from './Figure';
import { stretchLabel } from './greeting';
import type { DetailMetric, HomeConversations } from './types';

/*
 * «Ventas desde conversaciones» (0.15.0, la métrica que guía: estrategia.md §5, inteligencia.md §5.6): cuánto se vendió
 * este mes a personas que escribieron, partido en lo que cerró la IA, lo que cerró tu equipo y los clientes ganados por
 * un chat, con «Cómo lo contamos» a la vista; el embudo corto del mes (chats → atendió la IA → resolvió sola → compró) y
 * el tiempo que te ahorró la IA con su supuesto. Cada cifra abre sus chats o sus ventas.
 */

const SPLIT: { key: 'ai' | 'team' | 'leads'; metric: DetailMetric; bar: string }[] = [
    { key: 'ai', metric: 'ai_sales', bar: 'igr:bg-chart-1' },
    { key: 'team', metric: 'team_sales', bar: 'igr:bg-chart-2' },
    { key: 'leads', metric: 'lead_sales', bar: 'igr:bg-chart-3' },
];

const FUNNEL_METRIC: Record<'chats' | 'attended' | 'resolved_alone' | 'bought', DetailMetric> = {
    chats: 'chats',
    attended: 'attended',
    resolved_alone: 'resolved_alone',
    bought: 'conversation_sales',
};

function Change({ sales }: { sales: HomeConversations['sales'] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const trend = moneyTrend(sales);
    if (trend === null || sales.change_pct === null) {
        return null;
    }
    const Arrow = trend === 'up' ? ArrowUpRight : trend === 'down' ? ArrowDownRight : Minus;
    return (
        <span
            className={cn(
                'igr:inline-flex igr:items-center igr:gap-1 igr:rounded-full igr:px-2 igr:py-0.5 igr:text-caption igr:font-medium igr:tabular-nums',
                trend === 'up' && 'igr:bg-success/12 igr:text-success',
                trend === 'down' && 'igr:bg-destructive/12 igr:text-destructive',
                trend === 'flat' && 'igr:bg-muted igr:text-muted-foreground',
            )}
        >
            <Arrow className="igr:size-3.5" aria-hidden />
            {trend === 'down' ? '−' : trend === 'up' ? '+' : ''}
            {formatPercent(Math.abs(sales.change_pct) / 100, workspace.locale, 0)} {t('home.money.vs', { period: stretchLabel(sales.previous.from, sales.previous.to, workspace.locale) })}
        </span>
    );
}

export function ConversationSales({ conversations, currency, services }: { conversations: HomeConversations; currency: string; services: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { sales, funnel, time_saved: saved } = conversations;
    const money = (v: string) => formatMoney(v, currency, workspace.locale);
    const split = salesSplit(sales);
    const byAgent = agentSales(sales);
    const time = savedTime(saved.minutes);
    return (
        <Card className="igr:p-5">
            <div className="igr:flex igr:items-center igr:gap-1.5">
                <h2 className="igr:text-body igr:font-semibold igr:text-foreground">{t('home.sales.title')}</h2>
                <HelpTip label={t('home.sales.howLabel')} content={t('home.sales.how', { days: sales.window_days })} />
            </div>
            <div className="igr:mt-1 igr:flex igr:flex-wrap igr:items-baseline igr:gap-x-3 igr:gap-y-1">
                <Figure
                    metric="conversation_sales"
                    period="month"
                    label={t('home.detail.open.conversation_sales')}
                    className="igr:text-figure igr:font-semibold igr:text-foreground"
                >
                    {money(sales.total)}
                </Figure>
                <Change sales={sales} />
            </div>
            <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">
                {sales.orders > 0
                    ? t(services ? 'home.sales.summaryServices' : 'home.sales.summary', {
                          count: sales.orders,
                          pct: formatPercent(sales.share_pct / 100, workspace.locale, 0),
                          total: money(sales.store_total),
                      })
                    : t('home.sales.none')}
            </p>

            {split ? (
                <div className="igr:mt-4">
                    <div aria-hidden className="igr:flex igr:h-2 igr:overflow-hidden igr:rounded-full igr:bg-muted">
                        {SPLIT.map((part) => (split[part.key] > 0 ? <span key={part.key} className={part.bar} style={{ width: `${split[part.key]}%` }} /> : null))}
                    </div>
                    <ul className="igr:mt-3 igr:grid igr:gap-2 igr:sm:grid-cols-3">
                        {/* Una tienda sin leads no ve «Clientes ganados por chat · 0% $ 0» (0.26.1). */}
                        {SPLIT.filter((part) => part.key !== 'leads' || services || Number(sales.leads.revenue) > 0).map((part) => (
                            <li key={part.key} className="igr:flex igr:items-start igr:gap-2">
                                <span aria-hidden className={cn('igr:mt-1.5 igr:size-2 igr:shrink-0 igr:rounded-full', part.bar)} />
                                <span className="igr:min-w-0">
                                    <span className="igr:block igr:text-caption igr:text-muted-foreground">
                                        {t(`home.sales.by.${part.key}`)} · {formatPercent(split[part.key] / 100, workspace.locale, 0)}
                                    </span>
                                    <Figure
                                        metric={part.metric}
                                        period="month"
                                        label={t(`home.detail.open.${part.metric}`)}
                                        className="igr:text-support igr:font-medium igr:text-foreground"
                                    >
                                        {money(sales[part.key].revenue)}
                                    </Figure>
                                </span>
                            </li>
                        ))}
                    </ul>
                </div>
            ) : null}

            {byAgent.length > 0 ? (
                <div className="igr:mt-4 igr:border-t igr:pt-3">
                    <p className="igr:mb-2 igr:text-caption igr:font-semibold igr:tracking-wide igr:text-muted-foreground igr:uppercase">{t('home.sales.byAgent')}</p>
                    <ul className="igr:space-y-1.5">
                        {byAgent.map((a) => (
                            <li key={a.key} className="igr:grid igr:grid-cols-[minmax(0,1fr)_auto] igr:items-center igr:gap-x-3 igr:text-support">
                                <span className="igr:truncate igr:text-foreground">
                                    <span aria-hidden className="igr:mr-1.5">
                                        {a.avatar || '🤖'}
                                    </span>
                                    {agentSalesName(t, a)}
                                    <span className="igr:ml-1.5 igr:text-caption igr:text-muted-foreground">
                                        {t('home.sales.agentOrders', { count: a.orders, orders: formatNumber(a.orders, workspace.locale) })} · {formatPercent(a.pct / 100, workspace.locale, 0)}
                                    </span>
                                </span>
                                <span className="igr:font-medium igr:text-foreground igr:tabular-nums">{money(a.revenue)}</span>
                            </li>
                        ))}
                    </ul>
                </div>
            ) : null}

            <div className="igr:mt-5 igr:grid igr:gap-5 igr:border-t igr:pt-4 igr:md:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)]">
                <div>
                    <p className="igr:mb-2 igr:text-caption igr:font-semibold igr:tracking-wide igr:text-muted-foreground igr:uppercase">{t('home.funnel.title')}</p>
                    <ol className="igr:space-y-2">
                        {funnelSteps(funnel).map((step) => (
                            <li key={step.key} className="igr:grid igr:grid-cols-[minmax(0,1fr)_auto] igr:items-center igr:gap-x-3 igr:gap-y-1">
                                <span className="igr:truncate igr:text-support igr:text-foreground">{t(`home.funnel.${step.key}`)}</span>
                                <Figure
                                    metric={FUNNEL_METRIC[step.key]}
                                    period="month"
                                    label={t(`home.detail.open.funnel_${step.key}`)}
                                    className="igr:text-support igr:font-medium igr:text-foreground"
                                >
                                    {formatNumber(step.value, workspace.locale)}
                                </Figure>
                                <span aria-hidden className="igr:col-span-2 igr:h-1.5 igr:overflow-hidden igr:rounded-full igr:bg-primary/10">
                                    <span className="igr:block igr:h-full igr:rounded-full igr:bg-primary/80" style={{ width: `${step.pct}%` }} />
                                </span>
                            </li>
                        ))}
                    </ol>
                </div>
                <div className="igr:rounded-xl igr:bg-muted/50 igr:p-4">
                    <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:font-semibold igr:tracking-wide igr:text-muted-foreground igr:uppercase">
                        <Clock className="igr:size-3.5" aria-hidden />
                        {t('home.saved.title')}
                    </p>
                    <p className="igr:mt-1 igr:text-figure igr:leading-8 igr:font-semibold igr:text-foreground igr:tabular-nums">
                        {time.hours > 0 ? t('home.saved.hours', { hours: time.hours, minutes: time.minutes }) : t('home.saved.minutes', { count: time.minutes })}
                    </p>
                    <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">
                        {t('home.saved.assumption', { count: saved.replies, replies: formatNumber(saved.replies, workspace.locale), minutes: saved.minutes_per_reply })}
                    </p>
                </div>
            </div>
        </Card>
    );
}
