import { ArrowRight, BarChart3, Coins, Gift, Megaphone, ShoppingBag, Sparkles, Store, Table2, Users } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Checklist, type ChecklistStep, withCurrentStep } from '@/components/ui/checklist';
import { HelpTip } from '@/components/ui/help-tip';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { StatCard, StatCardSkeleton, StatGrid } from '@/components/ui/stat-card';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatChange, formatMoney, formatNumber, formatPercent } from '@/lib/format';
import { cn } from '@/lib/cn';
import { StackedBars } from '@/features/analytics/components/charts';
import { useFormatters } from '@/features/analytics/format';
import { blockedByError } from '@/lib/staleQuery';
import { useLoyaltyStats } from './api';
import { singularOf, unitOf } from './pointsName';
import { change, memberLift, previewProgram } from './preview';
import { toProgramDraft, toTierDrafts } from './program';
import type { LoyaltyOverview, LoyaltyStats, MonthlyStat } from './types';
import { REWARD_ICON, TierMedal, tierColor } from './visuals';
import { LoyaltyWidgetPreview, PreviewAside } from './WidgetPreview';

type GoTo = (tab: string) => void;

/**
 * Resumen del programa (0.61.0): cifras de los últimos 30 días contra los 30 anteriores, cuánto compran los miembros
 * frente a los demás, puntos por mes, clientes por nivel y lo que más se canjea. Sin miembros todavía, los primeros
 * pasos y la vista previa de la tienda en lugar de una fila de ceros.
 */
export function OverviewTab({ data, onTab }: { data: LoyaltyOverview; onTab?: GoTo }) {
    const { workspace } = useWorkspace();
    const stats = useLoyaltyStats(workspace.id, 6);

    if (blockedByError(stats)) {
        return <ErrorState error={stats.error} onRetry={() => void stats.refetch()} />;
    }
    if (stats.isPending) {
        return (
            <div className="igr:space-y-4" aria-busy>
                <StatGrid>
                    {[0, 1, 2, 3].map((i) => (
                        <StatCardSkeleton key={i} />
                    ))}
                </StatGrid>
                <div className="igr:grid igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_22rem]">
                    <Skeleton className="igr:h-64 igr:rounded-xl" />
                    <Skeleton className="igr:h-64 igr:rounded-xl" />
                </div>
            </div>
        );
    }
    const s = stats.data;
    if (s.members === 0) {
        return <FirstSteps data={data} onTab={onTab} />;
    }
    return (
        <>
            <StaleLine query={stats} />
            <Figures data={data} s={s} onTab={onTab} />
        </>
    );
}

function Figures({ data, s, onTab }: { data: LoyaltyOverview; s: LoyaltyStats; onTab?: GoTo }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const money = (v: string | number) => formatMoney(v, data.currency, workspace.locale);
    const num = (v: number) => formatNumber(v, workspace.locale);
    const pct = (v: number | null) => (v === null ? null : formatChange(v, workspace.locale));
    const p = s.period;
    const vs = t('loyalty.overview.vsPrevious', { days: p?.days ?? 30 });
    const issuedChange = p ? change(p.issued, p.issued_prev) : null;
    const redemptionsChange = p ? change(p.redemptions, p.redemptions_prev) : null;

    return (
        <div className="igr:space-y-4">
            <StatGrid>
                <StatCard
                    label={t('loyalty.overview.members')}
                    value={num(s.members)}
                    help={t('loyalty.overview.membersHelp')}
                    icon={Users}
                    changeLabel={p ? t('loyalty.overview.newMembers', { count: p.new_members, n: num(p.new_members) }) : undefined}
                    compareLabel={p ? t('loyalty.overview.inDays', { days: p.days }) : undefined}
                />
                <StatCard
                    label={t('loyalty.overview.issued30')}
                    value={num(p?.issued ?? 0)}
                    help={t('loyalty.overview.issuedHelp')}
                    icon={Coins}
                    change={issuedChange}
                    changeLabel={pct(issuedChange) ?? undefined}
                    compareLabel={vs}
                    hint={issuedChange === null ? t('loyalty.overview.last30') : undefined}
                />
                <StatCard
                    label={t('loyalty.overview.redemptions')}
                    value={num(s.redemptions_30d)}
                    help={t('loyalty.overview.redemptionsHelp', { revenue: money(s.redeemed_orders_revenue_30d) })}
                    icon={ShoppingBag}
                    change={redemptionsChange}
                    changeLabel={pct(redemptionsChange) ?? undefined}
                    compareLabel={vs}
                    hint={redemptionsChange === null ? t('loyalty.overview.redemptionsHint', { revenue: money(s.redeemed_orders_revenue_30d) }) : undefined}
                />
                <StatCard
                    label={t('loyalty.overview.outstanding')}
                    value={num(s.points_outstanding)}
                    help={t('loyalty.overview.outstandingHelp', { count: s.points_pending, pending: num(s.points_pending), name: unitOf(data.program, s.points_pending) })}
                    icon={Gift}
                    hint={s.points_liability !== null ? t('loyalty.overview.worth', { value: money(s.points_liability) }) : t('loyalty.overview.liabilityNoRewards')}
                    hintLines={2}
                />
            </StatGrid>
            <div className="igr:grid igr:items-start igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_22rem]">
                <MemberRevenue s={s} currency={data.currency} />
                <Owed s={s} data={data} />
            </div>
            <div className="igr:grid igr:items-start igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_22rem]">
                <MonthlyCard monthly={s.monthly} name={data.program.currency_name} />
                <div className="igr:space-y-4">
                    <TiersCard s={s} onTab={onTab} />
                    <TopRewards data={data} onTab={onTab} />
                </div>
            </div>
        </div>
    );
}

/** Lo que compran los miembros frente a los demás clientes (90 días): por cliente y su parte de las ventas. */
function MemberRevenue({ s, currency }: { s: LoyaltyStats; currency: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const money = (v: string | number) => formatMoney(v, currency, workspace.locale);
    const num = (v: number) => formatNumber(v, workspace.locale);
    const split = s.revenue_split;
    const lift = memberLift(split);
    if (!split || !lift || (split.members.orders === 0 && split.others.orders === 0)) {
        return (
            <Card>
                <CardHeader>
                    <CardTitle>{t('loyalty.overview.revenueTitle')}</CardTitle>
                    <CardDescription>{t('loyalty.overview.revenueEmpty')}</CardDescription>
                </CardHeader>
            </Card>
        );
    }
    const top = Math.max(lift.member, lift.other, 1);
    const rows = [
        { key: 'members', label: t('loyalty.overview.membersGroup'), per: lift.member, group: split.members, color: 'var(--primary)' },
        { key: 'others', label: t('loyalty.overview.othersGroup'), per: lift.other, group: split.others, color: 'color-mix(in srgb, var(--muted-foreground) 55%, transparent)' },
    ];
    return (
        <Card>
            <CardHeader>
                <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('loyalty.overview.revenueKicker', { days: split.days })}</p>
                <CardTitle className="igr:flex igr:items-center igr:gap-1.5">
                    {lift.ratio !== null && lift.ratio >= 1.05
                        ? t('loyalty.overview.revenueLift', { x: new Intl.NumberFormat(workspace.locale, { maximumFractionDigits: 1 }).format(lift.ratio) })
                        : t('loyalty.overview.revenueTitle')}
                    <HelpTip content={t('loyalty.overview.revenueHelp')} />
                </CardTitle>
                {lift.share !== null ? (
                    <CardDescription>{t('loyalty.overview.revenueShare', { pct: formatPercent(lift.share, workspace.locale, 0), total: money(Number(split.members.revenue)) })}</CardDescription>
                ) : null}
            </CardHeader>
            <CardContent>
                <ul className="igr:space-y-4">
                    {rows.map((r) => (
                        <li key={r.key}>
                            <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-3">
                                <span className="igr:text-support igr:font-medium">{r.label}</span>
                                <span className="igr:text-heading igr:font-semibold igr:tabular-nums">
                                    {money(Math.round(r.per))} <span className="igr:text-caption igr:font-normal igr:text-muted-foreground">{t('loyalty.overview.perCustomer')}</span>
                                </span>
                            </div>
                            <div className="igr:mt-1.5 igr:h-2.5 igr:rounded-full igr:bg-muted">
                                <div className="igr:h-2.5 igr:rounded-full igr:transition-[width] igr:duration-500" style={{ width: `${Math.max(2, (r.per / top) * 100)}%`, background: r.color }} />
                            </div>
                            <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                                {t('loyalty.overview.groupLine', { customers: num(r.group.customers), orders: num(r.group.orders), revenue: money(r.group.revenue) })}
                            </p>
                        </li>
                    ))}
                </ul>
            </CardContent>
        </Card>
    );
}

/** Lo que el programa le debe a los clientes: valor de los puntos sin usar y el saldo a favor. */
function Owed({ s, data }: { s: LoyaltyStats; data: LoyaltyOverview }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const money = (v: string | number) => formatMoney(v, data.currency, workspace.locale);
    const num = (v: number) => formatNumber(v, workspace.locale);
    const rows = [
        {
            key: 'liability',
            label: t('loyalty.overview.liability'),
            value: s.points_liability !== null ? money(s.points_liability) : '—',
            help: s.point_value !== null ? t('loyalty.overview.liabilityHelp', { value: money(s.point_value) }) : t('loyalty.overview.liabilityNoRewards'),
        },
        { key: 'wallet', label: t('loyalty.overview.wallet'), value: money(s.wallet_outstanding), help: t('loyalty.overview.walletHelp') },
        {
            key: 'pending',
            label: t('loyalty.overview.pending'),
            value: `${num(s.points_pending)} ${unitOf(data.program, s.points_pending)}`,
            help: t('loyalty.overview.pendingHelp', { days: data.program.pending_days }),
        },
    ];
    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('loyalty.overview.owedTitle')}</CardTitle>
                <CardDescription>{t('loyalty.overview.owedHelp')}</CardDescription>
            </CardHeader>
            <CardContent>
                <dl className="igr:divide-y igr:rounded-lg igr:bg-muted/50 igr:px-3">
                    {rows.map((r) => (
                        <div key={r.key} className="igr:flex igr:items-center igr:justify-between igr:gap-3 igr:py-2.5">
                            <dt className="igr:flex igr:items-center igr:gap-1 igr:text-support igr:text-muted-foreground">
                                {r.label}
                                <HelpTip content={r.help} label={r.label} />
                            </dt>
                            <dd className="igr:truncate igr:text-body igr:font-semibold igr:tabular-nums">{r.value}</dd>
                        </div>
                    ))}
                </dl>
            </CardContent>
        </Card>
    );
}

function TiersCard({ s, onTab }: { s: LoyaltyStats; onTab?: GoTo }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const num = (v: number) => formatNumber(v, workspace.locale);
    const total = s.by_tier.reduce((a, r) => a + r.members, 0);
    return (
        <Card>
            <CardHeader className="igr:flex-row igr:items-start igr:justify-between igr:gap-3">
                <div className="igr:min-w-0">
                    <CardTitle>{t('loyalty.overview.byTier')}</CardTitle>
                    <CardDescription>{t('loyalty.overview.byTierHelp')}</CardDescription>
                </div>
            </CardHeader>
            <CardContent>
                {s.by_tier.length === 0 ? (
                    <div className="igr:rounded-lg igr:bg-muted/50 igr:p-3 igr:text-support">
                        <p className="igr:text-muted-foreground">{t('loyalty.overview.noTiers')}</p>
                        {onTab ? (
                            <Button variant="link" size="sm" className="igr:mt-1 igr:h-auto igr:p-0" onClick={() => onTab('niveles')}>
                                {t('loyalty.overview.createTiers')}
                                <ArrowRight />
                            </Button>
                        ) : null}
                    </div>
                ) : (
                    <ul className="igr:space-y-3">
                        {[...s.by_tier].reverse().map((r) => {
                            const i = s.by_tier.indexOf(r);
                            const share = total > 0 ? r.members / total : 0;
                            return (
                                <li key={r.id} className="igr:flex igr:items-center igr:gap-3">
                                    <TierMedal index={i} count={s.by_tier.length} size="sm" />
                                    <div className="igr:min-w-0 igr:flex-1">
                                        <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-2 igr:text-support">
                                            <span className="igr:truncate igr:font-medium">{r.name}</span>
                                            <span className="igr:shrink-0 igr:tabular-nums">
                                                {num(r.members)} <span className="igr:text-caption igr:text-muted-foreground">· {formatPercent(share, workspace.locale, 0)}</span>
                                            </span>
                                        </div>
                                        <div className="igr:mt-1 igr:h-1.5 igr:rounded-full igr:bg-muted">
                                            <div className="igr:h-1.5 igr:rounded-full" style={{ width: `${Math.max(1, share * 100)}%`, background: tierColor(i, s.by_tier.length) }} />
                                        </div>
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                )}
            </CardContent>
        </Card>
    );
}

/** Las recompensas que más se canjean (sin datos personales). */
function TopRewards({ data, onTab }: { data: LoyaltyOverview; onTab?: GoTo }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const active = data.rewards.filter((r) => r.status === 'active');
    const sorted = [...active].sort((a, b) => (b.redeemed ?? 0) - (a.redeemed ?? 0)).slice(0, 4);
    const top = Math.max(1, ...sorted.map((r) => r.redeemed ?? 0));
    return (
        <Card>
            <CardHeader className="igr:flex-row igr:items-start igr:justify-between igr:gap-3">
                <div className="igr:min-w-0">
                    <CardTitle>{t('loyalty.overview.topRewards')}</CardTitle>
                    <CardDescription>{t('loyalty.overview.topRewardsHelp')}</CardDescription>
                </div>
                {onTab ? (
                    <Button variant="ghost" size="sm" onClick={() => onTab('recompensas')}>
                        {t('loyalty.overview.seeAll')}
                    </Button>
                ) : null}
            </CardHeader>
            <CardContent>
                {sorted.length === 0 || sorted.every((r) => (r.redeemed ?? 0) === 0) ? (
                    <p className="igr:text-support igr:text-muted-foreground">{sorted.length === 0 ? t('loyalty.rewards.emptyHelp') : t('loyalty.overview.noRedemptions')}</p>
                ) : (
                    <ul className="igr:space-y-2.5">
                        {sorted.map((r) => {
                            const Icon = REWARD_ICON[r.kind].icon;
                            return (
                                <li key={r.id} className="igr:flex igr:items-center igr:gap-2.5 igr:text-support">
                                    <Icon className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                                    <div className="igr:min-w-0 igr:flex-1">
                                        <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-2">
                                            <span className="igr:truncate">{r.name}</span>
                                            <span className="igr:shrink-0 igr:font-medium igr:tabular-nums">{formatNumber(r.redeemed ?? 0, workspace.locale)}</span>
                                        </div>
                                        <div className="igr:mt-1 igr:h-1 igr:rounded-full igr:bg-muted">
                                            <div className="igr:h-1 igr:rounded-full igr:bg-primary/70" style={{ width: `${((r.redeemed ?? 0) / top) * 100}%` }} />
                                        </div>
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                )}
            </CardContent>
        </Card>
    );
}

/** Sin miembros todavía: qué falta para que lleguen y cómo se ve el programa en la tienda. */
function FirstSteps({ data, onTab }: { data: LoyaltyOverview; onTab?: GoTo }) {
    const { t } = useTranslation();
    const active = data.program.status === 'active';
    const steps: ChecklistStep[] = withCurrentStep([
        { key: 'active', title: t('loyalty.overview.start.active'), description: t('loyalty.overview.start.activeHelp'), status: active ? 'done' : 'todo' },
        {
            key: 'rewards',
            title: t('loyalty.overview.start.rewards'),
            description: t('loyalty.overview.start.rewardsHelp'),
            status: data.rewards.some((r) => r.status === 'active') ? 'done' : 'todo',
            action: onTab ? (
                <Button size="sm" variant="outline" onClick={() => onTab('recompensas')}>
                    <Gift />
                    {t('loyalty.overview.start.rewardsCta')}
                </Button>
            ) : undefined,
        },
        {
            key: 'store',
            title: t('loyalty.overview.start.store'),
            description: t('loyalty.overview.start.storeHelp'),
            status: data.storefront.launcher ? 'done' : 'todo',
            action: onTab ? (
                <Button size="sm" variant="outline" onClick={() => onTab('tienda')}>
                    <Store />
                    {t('loyalty.overview.start.storeCta')}
                </Button>
            ) : undefined,
        },
        {
            key: 'tell',
            title: t('loyalty.overview.start.tell'),
            description: t('loyalty.overview.start.tellHelp'),
            status: 'todo',
            action: onTab ? (
                <Button size="sm" variant="outline" onClick={() => onTab('pagina')}>
                    <Megaphone />
                    {t('loyalty.overview.start.tellCta')}
                </Button>
            ) : undefined,
        },
    ]);
    const draft = toProgramDraft(data.program);
    const program = previewProgram({ ...draft, rewards: data.rewards.filter((r) => r.status === 'active'), tiers: toTierDrafts(data.tiers) });
    return (
        <div className="igr:grid igr:items-start igr:gap-5 igr:xl:grid-cols-[minmax(0,1fr)_24rem]">
            <Card>
                <CardHeader>
                    <div className="igr:mb-1 igr:flex igr:size-9 igr:items-center igr:justify-center igr:rounded-lg igr:bg-brand-soft igr:text-primary">
                        <Sparkles className="igr:size-4.5" aria-hidden />
                    </div>
                    <CardTitle>{t(active ? 'loyalty.overview.start.titleActive' : 'loyalty.overview.start.title')}</CardTitle>
                    <CardDescription>{t('loyalty.overview.start.help')}</CardDescription>
                </CardHeader>
                <CardContent>
                    <Checklist steps={steps} showProgress />
                </CardContent>
            </Card>
            <PreviewAside title={t('loyalty.preview.title')} description={t('loyalty.preview.sample')}>
                {({ view, device }) => (
                    <LoyaltyWidgetPreview
                        program={program}
                        names={{ plural: data.program.currency_name, singular: singularOf(data.program) }}
                        position={data.storefront.position}
                        view={view}
                        device={device}
                    />
                )}
            </PreviewAside>
        </div>
    );
}

const SERIES = ['issued', 'redeemed', 'expired'] as const;

/** Puntos por mes (dados, canjeados y vencidos), apilados: la gráfica perezosa de Resultados y su vista de tabla. */
function MonthlyCard({ monthly, name }: { monthly: MonthlyStat[]; name: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const fmt = useFormatters();
    const [asTable, setAsTable] = useState(false);
    const month = (m: string) => fmt.month(m);
    const num = (v: number) => formatNumber(v, workspace.locale);
    const labels = SERIES.map((k) => t(`loyalty.overview.series.${k}`));
    const empty = monthly.every((m) => m.issued === 0 && m.redeemed === 0 && m.expired === 0);

    return (
        <Card className="igr:min-w-0">
            <CardHeader className="igr:flex-row igr:items-start igr:justify-between igr:gap-3">
                <div className="igr:min-w-0">
                    <CardTitle>{t('loyalty.overview.monthly', { name })}</CardTitle>
                    <CardDescription>{t('loyalty.overview.monthlyHelp')}</CardDescription>
                </div>
                <Button variant="ghost" size="sm" onClick={() => setAsTable(!asTable)} aria-pressed={asTable}>
                    {asTable ? <BarChart3 aria-hidden /> : <Table2 aria-hidden />}
                    {asTable ? t('loyalty.overview.showChart') : t('loyalty.overview.showTable')}
                </Button>
            </CardHeader>
            <CardContent>
                {empty ? (
                    <p className="igr:py-10 igr:text-center igr:text-support igr:text-muted-foreground">{t('loyalty.overview.noMovements')}</p>
                ) : asTable ? (
                    <Table>
                        <THead>
                            <TR>
                                <TH>{t('loyalty.overview.month')}</TH>
                                {labels.map((l) => (
                                    <TH key={l} className="igr:text-right">
                                        {l}
                                    </TH>
                                ))}
                            </TR>
                        </THead>
                        <TBody>
                            {monthly.map((m) => (
                                <TR key={m.month}>
                                    <TD>{month(m.month)}</TD>
                                    {SERIES.map((k) => (
                                        <TD key={k} className="igr:text-right igr:tabular-nums">
                                            {num(m[k])}
                                        </TD>
                                    ))}
                                </TR>
                            ))}
                        </TBody>
                    </Table>
                ) : (
                    <div className={cn('igr:min-w-0')}>
                        <StackedBars
                            data={monthly.map((m) => ({ date: `${m.month.slice(0, 7)}-01`, issued: m.issued, redeemed: m.redeemed, expired: m.expired }))}
                            series={SERIES.map((key, i) => ({ key, label: labels[i] ?? key }))}
                            unit="count"
                            granularity="month"
                            fmt={fmt}
                            height={260}
                            ariaLabel={t('loyalty.overview.monthly', { name })}
                        />
                    </div>
                )}
            </CardContent>
        </Card>
    );
}
