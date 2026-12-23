import { ArrowDownRight, ArrowUpRight, Clock, Minus } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Card, CardHeading } from '@/components/ui/card';
import { HelpTip } from '@/components/ui/help-tip';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatChange, formatMoney, formatNumber, formatPercent } from '@/lib/format';
import { agentSalesName } from './agentNames';
import { agentSales, funnelSteps, moneyTrend, savedTime } from './api';
import { Figure } from './Figure';
import { stretchLabel } from './greeting';
import type { DetailMetric, HomeConversations } from './types';

/*
 * «Tus chats este mes» (0.15.0; desde la 0.29.0, R2, sin repetir el dinero): el dinero de los chats, con la IA y el
 * equipo, está en «Generado este mes» (MoneyHero). Aquí va cuántas ventas salieron de los chats y cómo van frente al
 * mismo tramo del mes anterior, lo vendido por cada agente, el embudo corto del mes (chats → atendió la IA → resolvió
 * sola → compró) y el tiempo que te ahorró la IA con su supuesto. Cada cifra abre sus chats o sus ventas.
 */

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
                trend === 'up' && 'igr:bg-success-soft igr:text-success',
                trend === 'down' && 'igr:bg-destructive-soft igr:text-destructive',
                trend === 'flat' && 'igr:bg-muted igr:text-muted-foreground',
            )}
        >
            <Arrow className="igr:size-3.5" aria-hidden />
            {formatChange(sales.change_pct / 100, workspace.locale)} {t('home.money.vs', { period: stretchLabel(sales.previous.from, sales.previous.to, workspace.locale) })}
        </span>
    );
}

export function ConversationSales({ conversations, currency, services }: { conversations: HomeConversations; currency: string; services: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { sales, funnel, time_saved: saved } = conversations;
    const money = (v: string) => formatMoney(v, currency, workspace.locale);
    const byAgent = agentSales(sales);
    const time = savedTime(saved.minutes);
    const steps = funnelSteps(funnel);
    return (
        <Card>
            <CardHeading
                className="igr:pb-4 igr:sm:pb-4"
                title={t('home.sales.title')}
                help={<HelpTip label={t('home.sales.howLabel')} content={t('home.sales.how', { days: sales.window_days })} />}
                description={
                    sales.orders > 0 ? (
                        <>
                            <Figure metric="conversation_sales" period="month" label={t('home.detail.open.conversation_sales')} className="igr:font-medium igr:text-foreground">
                                {t(services ? 'home.sales.closesCount' : 'home.sales.ordersCount', { count: sales.orders, orders: formatNumber(sales.orders, workspace.locale) })}
                            </Figure>{' '}
                            {t(services ? 'home.sales.shareServices' : 'home.sales.share', { pct: formatPercent(sales.share_pct / 100, workspace.locale, 0) })}
                        </>
                    ) : (
                        t('home.sales.none')
                    )
                }
                action={<Change sales={sales} />}
            />

            <div className="igr:border-t igr:p-4 igr:sm:p-5">
                <p className="igr:mb-3 igr:text-caption igr:font-medium igr:text-muted-foreground">{t('home.funnel.title')}</p>
                {steps.length === 0 ? <p className="igr:text-support igr:text-muted-foreground">{t('home.funnel.empty')}</p> : null}
                <ol className="igr:space-y-3">
                    {steps.map((step) => (
                        <li key={step.key} className="igr:grid igr:grid-cols-[minmax(0,1fr)_auto] igr:items-center igr:gap-x-4 igr:gap-y-1.5 igr:sm:grid-cols-[9.5rem_minmax(0,1fr)_3.5rem]">
                            <span className="igr:truncate igr:text-support igr:text-foreground">{t(`home.funnel.${step.key}`)}</span>
                            <span aria-hidden className="igr:h-2 igr:overflow-hidden igr:rounded-full igr:bg-muted igr:max-sm:order-last igr:max-sm:col-span-2">
                                <span className="igr:block igr:h-full igr:rounded-full igr:bg-chart-1" style={{ width: `${step.pct}%` }} />
                            </span>
                            <span className="igr:text-right">
                                <Figure metric={FUNNEL_METRIC[step.key]} period="month" label={t(`home.detail.open.funnel_${step.key}`)} className="igr:text-support igr:font-semibold igr:text-foreground">
                                    {formatNumber(step.value, workspace.locale)}
                                </Figure>
                            </span>
                        </li>
                    ))}
                </ol>
            </div>

            {byAgent.length > 0 ? (
                <div className="igr:border-t igr:p-4 igr:sm:p-5">
                    <p className="igr:mb-2.5 igr:text-caption igr:font-medium igr:text-muted-foreground">{t('home.sales.byAgent')}</p>
                    <ul className="igr:space-y-2">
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
                                <span className="igr:font-semibold igr:text-foreground igr:tabular-nums">{money(a.revenue)}</span>
                            </li>
                        ))}
                    </ul>
                </div>
            ) : null}

            <div className="igr:flex igr:items-start igr:gap-3 igr:rounded-b-xl igr:border-t igr:bg-muted/50 igr:px-4 igr:py-3.5 igr:sm:px-5">
                <Clock className="igr:mt-1 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                <div className="igr:min-w-0">
                    {saved.replies > 0 && saved.minutes > 0 ? (
                        <>
                            <p className="igr:flex igr:flex-wrap igr:items-baseline igr:gap-x-2">
                                <span className="igr:text-section igr:font-semibold igr:text-foreground igr:tabular-nums">
                                    {time.hours > 0 ? t('home.saved.hours', { hours: time.hours, minutes: time.minutes }) : t('home.saved.minutes', { count: time.minutes })}
                                </span>
                                <span className="igr:text-support igr:text-muted-foreground">{t('home.saved.title')}</span>
                            </p>
                            <p className="igr:mt-0.5 igr:text-caption igr:text-pretty igr:text-muted-foreground">
                                {t(saved.measured ? 'home.saved.measured' : 'home.saved.assumption', {
                                    count: saved.replies,
                                    replies: formatNumber(saved.replies, workspace.locale),
                                    minutes: formatNumber(saved.minutes_per_reply, workspace.locale),
                                    samples: formatNumber(saved.samples, workspace.locale),
                                })}
                            </p>
                        </>
                    ) : (
                        // Sin respuestas de la IA, una frase en lugar de «0 min» (R13).
                        <p className="igr:text-support igr:text-muted-foreground">{t('home.saved.none')}</p>
                    )}
                </div>
            </div>
        </Card>
    );
}
