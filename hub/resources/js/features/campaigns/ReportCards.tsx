import { CircleCheck, CircleHelp, MessageCircleReply, TrendingDown, Trophy, Wallet } from 'lucide-react';
import { Fragment } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Card, CARD_ROW, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { HeroCard } from '@/components/ui/hero-card';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { CostNote, formatCost, formatCostPerSale, formatRoi } from '@/features/analytics/cost';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber, formatPercent } from '@/lib/format';
import { CouponResults } from './CampaignCoupon';
import { repliesLine } from './money';
import { funnelSteps, stepConversion, upliftWords } from './report';
import type { CampaignDetail, CampaignReport, Uplift } from './types';

/* Las tarjetas de la ficha de una campaña, de lo que más importa a lo de apoyo: dinero, mensajes, control, versiones y personas. */

/** Lo que vendió, lo que costó y quiénes respondieron. Una cifra manda: la de las ventas. */
export function MoneyCard({ campaign, report }: { campaign: CampaignDetail; report: CampaignReport }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const locale = workspace.locale;
    const sold = report.revenue.total > 0;
    const { cost } = report;
    return (
        <HeroCard
            tone={sold ? 'ink' : 'soft'}
            icon={Wallet}
            eyebrow={t('campaigns.report.heroEyebrow')}
            value={formatMoney(report.revenue.total, report.currency, locale)}
            description={
                sold
                    ? t('campaigns.report.heroHelp', { count: report.revenue.orders, n: formatNumber(report.revenue.orders, locale) })
                    : t(campaign.status === 'sending' ? 'campaigns.report.heroSending' : 'campaigns.report.heroEmpty')
            }
        >
            <div className="igr:space-y-1.5">
                <RepliesNote report={report} />
                <CouponResults report={report} locale={locale} />
                <p className="igr:text-support igr:text-foreground igr:tabular-nums">
                    {cost.roi !== null
                        ? t('campaigns.report.costRoi', { cost: formatCost(cost, cost.meta.currency, locale), roi: formatRoi(cost.roi, locale), perSale: formatCostPerSale(cost, cost.meta.currency, locale) })
                        : t('campaigns.report.costLine', { cost: formatCost(cost, cost.meta.currency, locale) })}
                </p>
                <CostNote meta={cost.meta} locale={locale} className="igr:max-w-prose igr:text-caption igr:text-muted-foreground" />
            </div>
        </HeroCard>
    );
}

/** «Te respondieron: respondieron 84 → 12 ventas en el chat» con lo vendido ahí (M6). Sin respuestas, nada. */
function RepliesNote({ report }: { report: CampaignReport }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const r = report.replies;
    const line = repliesLine(t, 'campaigns.money', r, workspace.locale);
    if (!r || line === null) {
        return null;
    }
    return (
        <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5 igr:text-support igr:text-foreground" title={t('campaigns.money.repliedHelp', { days: r.window_days })}>
            <MessageCircleReply className="igr:size-4 igr:shrink-0 igr:text-primary" aria-hidden />
            <span className="igr:tabular-nums">{line}</span>
            {r.chat_sales.orders > 0 ? (
                <span className="igr:text-muted-foreground igr:tabular-nums">· {t('campaigns.money.chatAmount', { amount: formatMoney(r.chat_sales.revenue, report.currency, workspace.locale) })}</span>
            ) : null}
        </p>
    );
}

/**
 * El embudo (0.61.0): una columna por paso con su barra (proporción de los enviados), la cifra y qué parte del paso anterior
 * llegó a este. Una sola serie, sin paleta categórica; la cifra siempre en texto.
 */
export function FunnelCard({ campaign, report }: { campaign: CampaignDetail; report: CampaignReport }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const locale = workspace.locale;
    const steps = funnelSteps(report, campaign.channel);
    const d = report.delivery;
    const notes = [
        campaign.channel === 'email' ? t(d.opened_excludes_mpp ? 'campaigns.report.opensNoMpp' : 'campaigns.report.opensMaybeMpp') : null,
        d.unsubscribed > 0 ? t('campaigns.report.unsubscribed', { count: d.unsubscribed, n: formatNumber(d.unsubscribed, locale) }) : null,
        d.failed > 0 ? t('campaigns.report.failed', { count: d.failed, n: formatNumber(d.failed, locale) }) : null,
    ].filter((n): n is string => n !== null);
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading title={t('campaigns.report.funnel')} />
            <ol className="igr:grid igr:grid-cols-2 igr:gap-x-3 igr:gap-y-5 igr:px-4 igr:pb-4 igr:sm:grid-cols-4 igr:sm:px-5 igr:sm:pb-5">
                {steps.map((s, i) => {
                    const conv = stepConversion(steps, i);
                    return (
                        <li key={s.key} className="igr:min-w-0">
                            <div className="igr:flex igr:h-20 igr:items-end igr:overflow-hidden igr:rounded-lg igr:bg-muted/60 igr:sm:h-28" aria-hidden>
                                <div className={cn('igr:w-full igr:rounded-t-md igr:transition-[height]', i === 0 ? 'igr:bg-primary' : 'igr:bg-primary/70')} style={{ height: `${String(Math.max(s.value > 0 ? 3 : 0, Math.round(s.ratio * 100)))}%` }} />
                            </div>
                            <p className="igr:mt-2 igr:text-support igr:text-muted-foreground">{t(`campaigns.report.step.${s.key}`)}</p>
                            <p className="igr:text-title igr:font-semibold igr:tabular-nums">{formatNumber(s.value, locale)}</p>
                            {conv !== null ? <p className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">{t(i === 1 ? 'campaigns.report.ofSent' : 'campaigns.report.ofPrevious', { pct: formatPercent(conv, locale) })}</p> : null}
                        </li>
                    );
                })}
            </ol>
            {notes.length > 0 ? <p className="igr:border-t igr:px-4 igr:py-3 igr:text-support igr:text-muted-foreground igr:sm:px-5">{notes.join(' · ')}</p> : null}
        </Card>
    );
}

const VERDICT = { upliftMore: CircleCheck, upliftLess: TrendingDown, upliftUnsure: CircleHelp } as const;

/** ¿Vendió de más? Quienes la recibieron frente al grupo de control, en personas y en palabras (0.84.0). */
export function UpliftCard({ uplift: u, currency }: { uplift: Uplift; currency: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const locale = workspace.locale;
    const words = upliftWords(u, locale);
    const Icon = VERDICT[words.key];
    const bought = (g: Uplift['treatment']) => t('campaigns.report.converted', { n: formatNumber(g.converted, locale), of: formatNumber(g.recipients, locale) });
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading className="igr:grid-cols-1" title={t('campaigns.report.uplift')} description={t('campaigns.report.upliftHelp', { days: u.window_days })} />
            <FigureStrip bleed label={t('campaigns.report.uplift')}>
                <FigureItem label={t('campaigns.report.treatment')} value={formatPercent(u.treatment.rate, locale, 1)} hint={bought(u.treatment)} />
                <FigureItem label={t('campaigns.report.control')} value={formatPercent(u.control.rate, locale, 1)} hint={bought(u.control)} />
            </FigureStrip>
            <div className="igr:flex igr:items-start igr:gap-2.5 igr:border-t igr:px-4 igr:py-3 igr:text-support igr:sm:px-5">
                <Icon className={cn('igr:mt-0.5 igr:size-4 igr:shrink-0', words.key === 'upliftMore' ? 'igr:text-success-icon' : 'igr:text-muted-foreground')} aria-hidden />
                <div className="igr:min-w-0 igr:space-y-1">
                    <p className="igr:max-w-prose">
                        {t(`campaigns.report.${words.key}`, words.vars)}
                        {words.key === 'upliftMore' && u.incremental_revenue > 0 ? ` ${t('campaigns.report.incremental', { amount: formatMoney(u.incremental_revenue, currency, locale) })}` : ''}
                    </p>
                    {!u.complete ? <p className="igr:text-muted-foreground">{t('campaigns.report.windowOpen')}</p> : null}
                </div>
            </div>
        </Card>
    );
}

export function VariantsCard({ report }: { report: CampaignReport }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const locale = workspace.locale;
    const rows = Object.entries(report.variants).sort(([a], [b]) => a.localeCompare(b));
    const money = (n: number) => formatMoney(n, report.currency, locale);
    const won = (key: string) => report.winner_variant === key && (report.ab_outcome ?? 'winner') === 'winner';
    const name = (key: string) => (
        <span className="igr:inline-flex igr:items-center igr:gap-2 igr:font-medium">
            {t('campaigns.content.variant', { key })}
            {won(key) ? (
                <Badge variant="success">
                    <Trophy className="igr:size-3" aria-hidden />
                    {t('campaigns.report.winner')}
                </Badge>
            ) : null}
        </span>
    );
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading
                className="igr:grid-cols-1"
                title={t('campaigns.report.variants')}
                description={
                    !report.winner_variant
                        ? t('campaigns.report.winnerPending')
                        : report.ab_outcome === 'tie'
                          ? t('campaigns.report.winnerTie', { variants: (report.ab_tied ?? []).join(' y '), variant: report.winner_variant })
                          : report.ab_outcome === 'no_data'
                            ? t('campaigns.report.winnerNoData', { variant: report.winner_variant })
                            : t('campaigns.report.winnerChosen', { variant: report.winner_variant })
                }
            />
            <div className="igr:border-t igr:max-sm:hidden">
                <Table>
                    <THead>
                        <TR>
                            <TH>{t('campaigns.report.variant')}</TH>
                            <TH className="igr:text-right">{t('campaigns.report.sent')}</TH>
                            <TH className="igr:text-right">{t('campaigns.report.clicks')}</TH>
                            <TH className="igr:text-right">{t('campaigns.report.clickRateCol')}</TH>
                            <TH className="igr:text-right">{t('campaigns.report.revenue')}</TH>
                            <TH className="igr:text-right">{t('campaigns.report.revenuePerSent')}</TH>
                        </TR>
                    </THead>
                    <TBody>
                        {rows.map(([key, v]) => (
                            <TR key={key}>
                                <TD>{name(key)}</TD>
                                <TD className="igr:text-right igr:tabular-nums">{formatNumber(v.sent, locale)}</TD>
                                <TD className="igr:text-right igr:tabular-nums">{formatNumber(v.clicks, locale)}</TD>
                                <TD className="igr:text-right igr:tabular-nums">{formatPercent(v.click_rate, locale, 1)}</TD>
                                <TD className="igr:text-right igr:tabular-nums">{money(v.revenue)}</TD>
                                <TD className="igr:text-right igr:tabular-nums">{money(v.revenue_per_sent)}</TD>
                            </TR>
                        ))}
                    </TBody>
                </Table>
            </div>
            <ul className={cn(CARD_ROWS, 'igr:sm:hidden')}>
                {rows.map(([key, v]) => (
                    <li key={key} className={cn(CARD_ROW, 'igr:items-start igr:justify-between igr:text-support')}>
                        <span className="igr:min-w-0 igr:space-y-0.5">
                            {name(key)}
                            <span className="igr:block igr:text-muted-foreground igr:tabular-nums">
                                {t('campaigns.report.variantLine', { sent: formatNumber(v.sent, locale), clicks: formatNumber(v.clicks, locale), pct: formatPercent(v.click_rate, locale, 1) })}
                            </span>
                        </span>
                        <span className="igr:shrink-0 igr:font-medium igr:tabular-nums">{money(v.revenue)}</span>
                    </li>
                ))}
            </ul>
        </Card>
    );
}

/** Qué pasó con cada persona: cuántas en cada estado y, debajo, por qué no les llegó o les sale más tarde. */
export function PeopleCard({ report }: { report: CampaignReport }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const statuses = Object.entries(report.recipients.by_status)
        .filter(([, n]) => n > 0)
        .sort(([, a], [, b]) => b - a);
    if (statuses.length === 0) return null;
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading className="igr:grid-cols-1" title={t('campaigns.report.recipientsTitle')} description={t('campaigns.report.recipientsHelp', { count: report.recipients.total, n: formatNumber(report.recipients.total, workspace.locale) })} />
            <dl className={CARD_ROWS}>
                {statuses.map(([status, n]) => {
                    const reasons = report.recipients.reasons.filter((r) => r.status === status);
                    const only = reasons.length === 1 && reasons[0]?.count === n; // un solo motivo para todas: sin repetir la cifra
                    return (
                        <div key={status} className="igr:grid igr:grid-cols-[minmax(0,1fr)_auto] igr:gap-x-4 igr:gap-y-1 igr:px-4 igr:py-3 igr:text-support igr:sm:px-5">
                            <dt className="igr:font-medium">{t(`campaigns.recipientStatus.${status}`, { defaultValue: status })}</dt>
                            <dd className="igr:font-medium igr:tabular-nums">{formatNumber(n, workspace.locale)}</dd>
                            {reasons.map((r) => (
                                <Fragment key={r.reason}>
                                    <dt className="igr:text-muted-foreground">{t(`campaigns.reasons.${r.reason}`, { defaultValue: t('campaigns.reasons.other') })}</dt>
                                    <dd className="igr:text-right igr:text-muted-foreground igr:tabular-nums">{only ? null : formatNumber(r.count, workspace.locale)}</dd>
                                </Fragment>
                            ))}
                        </div>
                    );
                })}
            </dl>
        </Card>
    );
}
