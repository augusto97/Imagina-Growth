import { Coins, Gift, HandCoins, ShieldAlert, ShoppingBag, UserCheck, Users } from 'lucide-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card } from '@/components/ui/card';
import { IconTile } from '@/components/ui/icon-tile';
import { ErrorState } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { StatCard, StatCardSkeleton, StatGrid } from '@/components/ui/stat-card';
import { useWorkspace } from '@/hooks/useWorkspace';
import { StackedBars } from '@/features/analytics/components/charts';
import { DataTable, type Column } from '@/features/analytics/components/DataTable';
import { Section } from '@/features/analytics/components/Section';
import { useFormatters } from '@/features/analytics/format';
import { formatChange } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { useAffiliates, useProgram, useReport } from './api';
import { change, rangeWithPrevious, referralFunnel, shareMessage, shares } from './preview';
import { ReferralPreviewAside } from './ReferralPreview';
import type { Program, Report } from './types';

const RANGES = [30, 90, 365] as const;

type SeriesRow = { date: string; referrals: number; affiliates: number };
type Creator = Report['creators'][number];

/** Resumen de M14: ingresos por referidos y afiliados frente al periodo anterior, el embudo, quién refiere más y cada creador. */
export function ReportTab({ onConfigure, onReview }: { onConfigure: () => void; onReview?: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const fmt = useFormatters();
    const [days, setDays] = useState<(typeof RANGES)[number]>(90);
    const range = useMemo(() => rangeWithPrevious(days), [days]);
    const report = useReport(workspace.id, range.from, range.to);
    const previous = useReport(workspace.id, range.prevFrom, range.prevTo);
    const program = useProgram(workspace.id);
    const affiliates = useAffiliates(workspace.id);

    if (report.isPending || program.isPending) {
        return (
            <div className="igr:space-y-4">
                <StatGrid>
                    {[0, 1, 2, 3].map((i) => (
                        <StatCardSkeleton key={i} />
                    ))}
                </StatGrid>
                <div className="igr:grid igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_22rem]">
                    <Skeleton className="igr:h-80 igr:rounded-xl" />
                    <Skeleton className="igr:h-80 igr:rounded-xl" />
                </div>
            </div>
        );
    }
    if (blockedByError(report)) {
        return <ErrorState error={report.error} onRetry={() => void report.refetch()} />;
    }
    const data = report.data;
    const k = data.kpis;
    const p = previous.data?.kpis;
    const nothingYet = !(program.data?.exists ?? false) && (affiliates.data?.length ?? 0) === 0;
    if (nothingYet && program.data) {
        return <StartPanel program={program.data} onConfigure={onConfigure} />;
    }
    const vs = t('referrals.report.vsPrevious', { count: days });
    const pct = (c: number | null) => (c === null ? undefined : formatChange(c, workspace.locale));
    const referralChange = p ? change(Number(k.referral_revenue), Number(p.referral_revenue)) : null;
    const affiliateChange = p ? change(Number(k.affiliate_revenue), Number(p.affiliate_revenue)) : null;
    const rewardedChange = p ? change(k.rewarded, p.rewarded) : null;
    const costChange = p && k.cost_per_referral !== null && p.cost_per_referral !== null ? change(Number(k.cost_per_referral), Number(p.cost_per_referral)) : null;

    const series: SeriesRow[] = data.series.points.map((x) => ({ date: x.period, referrals: Number(x.referrals), affiliates: Number(x.affiliates) }));
    const seriesColumns: Column<SeriesRow>[] = [
        { key: 'date', label: t(`referrals.report.period.${data.series.bucket}`), render: (r) => fmt.bucket(r.date, data.series.bucket), value: (r) => r.date },
        { key: 'referrals', label: t('referrals.report.series.referrals'), align: 'right', render: (r) => fmt.money(r.referrals), value: (r) => r.referrals },
        { key: 'affiliates', label: t('referrals.report.series.affiliates'), align: 'right', render: (r) => fmt.money(r.affiliates), value: (r) => r.affiliates },
    ];
    // Códigos únicos por visita (0.56.0): la columna solo aparece si algún creador entregó códigos en el rango.
    const uniqueColumn: Column<Creator>[] =
        (k.unique_codes?.issued ?? 0) > 0
            ? [
                  {
                      key: 'unique',
                      label: t('referrals.report.uniqueCodes'),
                      help: t('referrals.report.uniqueCodesHelp'),
                      align: 'right',
                      render: (r) => t('referrals.report.uniqueCodesValue', { issued: fmt.number(r.unique_codes?.issued ?? 0), used: fmt.number(r.unique_codes?.used ?? 0) }),
                      value: (r) => r.unique_codes?.issued ?? 0,
                  },
              ]
            : [];
    const creatorColumns: Column<Creator>[] = [
        {
            key: 'name',
            label: t('referrals.report.creator'),
            render: (r) => (
                <span className="igr:flex igr:min-w-0 igr:items-center igr:gap-2">
                    <Avatar name={r.affiliate.name} seed={r.affiliate.id} size="sm" />
                    <span className="igr:min-w-0">
                        <span className="igr:block igr:truncate igr:font-medium">{r.affiliate.name}</span>
                        <span className="igr:block igr:text-caption igr:text-muted-foreground">{t(`referrals.affiliates.kinds.${r.affiliate.kind}`)}</span>
                    </span>
                </span>
            ),
            value: (r) => r.affiliate.name,
        },
        { key: 'orders', label: t('referrals.report.orders'), align: 'right', render: (r) => fmt.number(r.orders), value: (r) => r.orders },
        { key: 'revenue', label: t('referrals.report.revenue'), align: 'right', render: (r) => fmt.money(r.revenue), value: (r) => Number(r.revenue) },
        { key: 'commission', label: t('referrals.report.commission'), align: 'right', render: (r) => fmt.money(r.commission), value: (r) => Number(r.commission) },
        ...uniqueColumn,
        {
            key: 'best',
            label: t('referrals.report.bestCampaign'),
            help: t('referrals.report.bestCampaignHelp'),
            render: (r) =>
                r.best_campaign === null ? (
                    '—'
                ) : (
                    <span>
                        {r.best_campaign.campaign ?? t(`referrals.via.${r.best_campaign.via ?? 'link'}`)}
                        <span className="igr:block igr:text-caption igr:text-muted-foreground">{fmt.money(r.best_campaign.revenue)}</span>
                    </span>
                ),
        },
    ];

    return (
        <div className="igr:space-y-4">
            <StaleLine query={report} />
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                <p className="igr:text-support igr:text-muted-foreground">{t('referrals.report.rangeLine', { count: days })}</p>
                <SegmentedControl
                    size="sm"
                    label={t('referrals.report.range')}
                    value={String(days)}
                    onChange={(v) => setDays(Number(v) as (typeof RANGES)[number])}
                    options={RANGES.map((d) => ({ value: String(d), label: t('referrals.report.days', { count: d }) }))}
                />
            </div>
            {k.pending_review > 0 ? (
                <Callout
                    tone="warning"
                    icon={ShieldAlert}
                    title={t('referrals.review.count', { count: k.pending_review })}
                    action={
                        onReview ? (
                            <Button size="sm" variant="outline" onClick={onReview}>
                                {t('referrals.report.reviewNow')}
                            </Button>
                        ) : undefined
                    }
                >
                    {t('referrals.report.reviewHelp')}
                </Callout>
            ) : null}
            <StatGrid>
                <StatCard
                    label={t('referrals.report.kpi.referralRevenue')}
                    value={fmt.money(Number(k.referral_revenue))}
                    help={t('referrals.report.kpi.referralRevenueHelp')}
                    icon={ShoppingBag}
                    change={referralChange}
                    changeLabel={pct(referralChange)}
                    compareLabel={vs}
                    hint={referralChange === null ? t('referrals.report.kpi.orders', { count: k.referral_orders }) : undefined}
                />
                <StatCard
                    label={t('referrals.report.kpi.affiliateRevenue')}
                    value={fmt.money(Number(k.affiliate_revenue))}
                    help={t('referrals.report.kpi.affiliateRevenueHelp')}
                    icon={HandCoins}
                    change={affiliateChange}
                    changeLabel={pct(affiliateChange)}
                    compareLabel={vs}
                    hint={affiliateChange === null ? t('referrals.report.kpi.commissions', { amount: fmt.money(k.commissions) }) : undefined}
                />
                <StatCard
                    label={t('referrals.report.kpi.costPerReferral')}
                    value={k.cost_per_referral === null ? '—' : fmt.money(Number(k.cost_per_referral))}
                    help={t('referrals.report.kpi.costPerReferralHelp')}
                    icon={Coins}
                    change={costChange}
                    better="down"
                    changeLabel={pct(costChange)}
                    compareLabel={vs}
                    hint={
                        costChange !== null
                            ? undefined
                            : k.cost_per_referral === null
                              ? t('referrals.report.kpi.noCost')
                              : k.points_given > 0
                                ? t('referrals.report.kpi.points', { count: k.points_given, points: fmt.number(k.points_given) })
                                : undefined
                    }
                />
                <StatCard
                    label={t('referrals.report.kpi.rewarded')}
                    value={fmt.number(k.rewarded)}
                    help={t('referrals.report.kpi.rewardedHelp')}
                    icon={UserCheck}
                    change={rewardedChange}
                    changeLabel={pct(rewardedChange)}
                    compareLabel={vs}
                    hint={rewardedChange === null ? t('referrals.report.kpi.signups', { count: k.signups }) : undefined}
                />
            </StatGrid>
            <div className="igr:grid igr:items-start igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_22rem]">
                <Section
                    title={t('referrals.report.seriesTitle')}
                    description={t('referrals.report.seriesDescription')}
                    chart={
                        <StackedBars
                            data={series}
                            series={[
                                { key: 'referrals', label: t('referrals.report.series.referrals') },
                                { key: 'affiliates', label: t('referrals.report.series.affiliates') },
                            ]}
                            unit="money"
                            granularity={data.series.bucket}
                            fmt={fmt}
                            ariaLabel={t('referrals.report.seriesTitle')}
                        />
                    }
                    table={<DataTable columns={seriesColumns} rows={series} rowKey={(r) => r.date} />}
                />
                <Funnel kpis={k} />
            </div>
            <div className="igr:grid igr:items-start igr:gap-4 igr:lg:grid-cols-[minmax(0,1.5fr)_minmax(0,1fr)]">
                <Section title={t('referrals.report.creators')} description={t('referrals.report.creatorsDescription')} flush>
                    <DataTable columns={creatorColumns} rows={data.creators} rowKey={(r) => r.affiliate.id} initialSort={{ key: 'revenue', dir: 'desc' }} empty={t('referrals.report.noCreators')} />
                </Section>
                <TopReferrers rows={data.top_referrers} />
            </div>
        </div>
    );
}

/** Del enlace a la recompensa, en el periodo: amigos que llegaron, los que compraron y los que ya dieron su recompensa. */
function Funnel({ kpis }: { kpis: Report['kpis'] }) {
    const { t } = useTranslation();
    const fmt = useFormatters();
    const steps = referralFunnel(kpis);
    return (
        <Card className="igr:p-4 igr:sm:p-5">
            <h3 className="igr:text-heading igr:font-semibold">{t('referrals.report.funnelTitle')}</h3>
            <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{t('referrals.report.funnelHelp')}</p>
            <ol className="igr:mt-4 igr:space-y-3.5">
                {steps.map((s, i) => (
                    <li key={s.key}>
                        <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-2 igr:text-support">
                            <span className="igr:flex igr:items-center igr:gap-2">
                                <span className="igr:flex igr:size-5 igr:items-center igr:justify-center igr:rounded-full igr:bg-muted igr:text-caption igr:font-medium igr:tabular-nums">{i + 1}</span>
                                {t(`referrals.report.funnel.${s.key}`)}
                            </span>
                            <span className="igr:font-semibold igr:tabular-nums">{fmt.number(s.value)}</span>
                        </div>
                        <div className="igr:mt-1.5 igr:h-2 igr:overflow-hidden igr:rounded-full igr:bg-muted">
                            <div className="igr:h-full igr:rounded-full igr:bg-primary" style={{ width: `${Math.round((s.share ?? 0) * 100)}%`, opacity: 1 - i * 0.22 }} />
                        </div>
                    </li>
                ))}
            </ol>
            <dl className="igr:mt-4 igr:grid igr:grid-cols-2 igr:gap-2 igr:border-t igr:pt-3 igr:text-caption">
                <div>
                    <dt className="igr:text-muted-foreground">{t('referrals.report.funnel.rejected')}</dt>
                    <dd className="igr:text-support igr:font-medium igr:tabular-nums">{fmt.number(kpis.rejected)}</dd>
                </div>
                <div>
                    <dt className="igr:text-muted-foreground">{t('referrals.report.funnel.cost')}</dt>
                    <dd className="igr:text-support igr:font-medium igr:tabular-nums">{fmt.money(Number(kpis.reward_cost))}</dd>
                </div>
            </dl>
        </Card>
    );
}

/** Los clientes que más ventas trajeron, con su barra frente al primero. */
function TopReferrers({ rows }: { rows: Report['top_referrers'] }) {
    const { t } = useTranslation();
    const fmt = useFormatters();
    const bars = shares(rows.map((r) => Number(r.revenue)));
    return (
        <Card className="igr:p-4 igr:sm:p-5">
            <h3 className="igr:text-heading igr:font-semibold">{t('referrals.report.topReferrers')}</h3>
            <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{t('referrals.report.topReferrersDescription')}</p>
            {rows.length === 0 ? (
                <div className="igr:mt-4 igr:flex igr:items-center igr:gap-3 igr:rounded-lg igr:border igr:border-dashed igr:p-4">
                    <IconTile icon={Users} tone="sky" size="sm" />
                    <p className="igr:text-support igr:text-muted-foreground">{t('referrals.report.noReferrers')}</p>
                </div>
            ) : (
                <ul className="igr:mt-3 igr:divide-y">
                    {rows.map((r, i) => (
                        <li key={r.contact?.id ?? String(i)} className="igr:flex igr:items-center igr:gap-3 igr:py-2.5">
                            <Avatar name={r.contact?.name ?? '?'} seed={r.contact?.id ?? String(i)} size="sm" />
                            <div className="igr:min-w-0 igr:flex-1">
                                <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-2">
                                    <span className="igr:truncate igr:text-support igr:font-medium">{r.contact?.name ?? t('referrals.hiddenPerson')}</span>
                                    <span className="igr:shrink-0 igr:text-support igr:font-semibold igr:tabular-nums">{fmt.money(r.revenue)}</span>
                                </div>
                                <div className="igr:mt-1 igr:flex igr:items-center igr:gap-2">
                                    <div className="igr:h-1.5 igr:flex-1 igr:overflow-hidden igr:rounded-full igr:bg-muted">
                                        <div className="igr:h-full igr:rounded-full igr:bg-success" style={{ width: `${Math.round((bars[i] ?? 0) * 100)}%` }} />
                                    </div>
                                    <span className="igr:shrink-0 igr:text-caption igr:text-muted-foreground">{t('referrals.report.friendsBought', { count: r.referrals })}</span>
                                </div>
                            </div>
                        </li>
                    ))}
                </ul>
            )}
        </Card>
    );
}

/** Sin programa ni afiliados: qué es, los tres pasos y un ejemplo de lo que recibe el amigo. */
function StartPanel({ program, onConfigure }: { program: Program; onConfigure: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const fmt = useFormatters();
    const f = program.friend_reward;
    const gift = f.kind === 'free_shipping' ? t('referrals.program.freeShipping') : f.kind === 'percent' ? `${Number(f.amount)}%` : fmt.money(Number(f.amount));
    const message = shareMessage(program.share_text ?? program.default_share_text, { gift, store: workspace.name, link: program.labels.example_link, code: 'ANA7K2' });
    const steps = [t('referrals.report.emptyStep1'), t('referrals.report.emptyStep2'), t('referrals.report.emptyStep3')];
    return (
        <div className="igr:grid igr:items-start igr:gap-5 igr:xl:grid-cols-[minmax(0,1fr)_24rem]">
            <Card className="igr:p-5 igr:sm:p-6">
                <IconTile icon={Gift} tone="violet" />
                <h2 className="igr:mt-3 igr:text-section igr:font-semibold igr:tracking-tight">{t('referrals.report.emptyTitle')}</h2>
                <p className="igr:mt-1 igr:max-w-xl igr:text-support igr:text-muted-foreground">{t('referrals.report.emptyDescription')}</p>
                <ol className="igr:mt-5 igr:space-y-3">
                    {steps.map((s, i) => (
                        <li key={s} className="igr:flex igr:gap-3">
                            <span className="igr:flex igr:size-6 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:bg-brand-soft igr:text-caption igr:font-semibold igr:text-primary igr:tabular-nums">{i + 1}</span>
                            <span className="igr:pt-0.5 igr:text-support">{s}</span>
                        </li>
                    ))}
                </ol>
                <div className="igr:mt-6 igr:flex igr:flex-wrap igr:gap-2">
                    <Button onClick={onConfigure}>
                        <Gift aria-hidden />
                        {t('referrals.report.configure')}
                    </Button>
                </div>
                <p className="igr:mt-4 igr:text-caption igr:text-muted-foreground">{t('referrals.report.emptyFootnote')}</p>
            </Card>
            <ReferralPreviewAside
                title={t('referrals.preview.title')}
                description={t('referrals.report.exampleHelp')}
                badge={<Badge variant="outline">{t('referrals.preview.example')}</Badge>}
                inviteOnThanks={program.rules.invite_on_thanks ?? true}
                data={{
                    message,
                    friendKind: f.kind,
                    friendAmount: f.amount,
                    referrer: { type: program.referrer_reward.type, points: program.referrer_reward.points, amount: program.referrer_reward.amount, couponKind: program.referrer_reward.coupon_kind },
                    link: program.labels.example_link,
                }}
            />
        </div>
    );
}
