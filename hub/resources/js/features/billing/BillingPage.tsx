import { Check, Download, ExternalLink, Gauge, Lock, Receipt, RefreshCw, Sparkles } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { IconTile } from '@/components/ui/icon-tile';
import { Textarea } from '@/components/ui/input';
import { ErrorState, PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatDate, formatDateTime, formatMoney, formatNumber, formatPeriod } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type BillingCycle, type BillingOverview, type Invoice, type PlanInfo, invoicePdfUrl, useBilling, useRefreshUsage, useRequestPlan } from './api';
import { LIMIT_ROWS, type LimitCell, alreadySubscribed, annualPrice, bannerText, canSubscribe, billingBanner, comparablePlans, extraClientPrice, invoiceTone, limitCell, planGridClass, planHighlights, planPrice, splitMeters, subscriptionLive, usagePending, visibleCounts } from './model';
import { ReturnCard } from './ReturnCard';
import { SubscriptionCard, useGatewayReturn } from './SubscriptionCard';
import { CancelSubscriptionDialog, SubscribeDialog } from './SubscriptionDialogs';
import { formatMeterValue, UsageMeter } from './UsageMeter';

export function BillingPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useBilling(workspace.id);
    const refresh = useRefreshUsage(workspace.id);

    return (
        <div>
            <PageHeader
                title={t('billing.title')}
                description={t('billing.description')}
                actions={
                    <>
                    <Button asChild variant="ghost" size="sm">
                        <Link to={`/w/${workspace.id}/consumo`}>
                            <Gauge />
                            {t('billing.consumption')}
                        </Link>
                    </Button>
                    <Button
                        variant="outline"
                        size="sm"
                        loading={refresh.isPending}
                        onClick={() =>
                            refresh.mutate(undefined, {
                                onSuccess: () => toast.success(t('billing.refreshed')),
                                onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
                            })
                        }
                    >
                        <RefreshCw />
                        {t('billing.refresh')}
                    </Button>
                    </>
                }
            />
            {query.isError ? (
                <ErrorState error={query.error} onRetry={() => void query.refetch()} />
            ) : query.isPending ? (
                <div aria-busy className="igr:grid igr:gap-6">
                    <div className="igr:grid igr:gap-6 igr:xl:grid-cols-2">
                        <Skeleton className="igr:h-64 igr:rounded-2xl" />
                        <Skeleton className="igr:h-64 igr:rounded-xl igr:max-xl:hidden" />
                    </div>
                    <Skeleton className="igr:h-40 igr:rounded-xl" />
                </div>
            ) : (
                <Overview data={query.data} />
            )}
        </div>
    );
}

function Overview({ data }: { data: BillingOverview }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const locale = workspace.locale;
    const banner = billingBanner(data.account.billing_status, data.account.grace_ends_at, data.account.trial_ends_at);
    const text = banner ? bannerText(banner.kind, data.account.billing_reason) : '';
    const checking = useGatewayReturn();
    const [paying, setPaying] = useState<{ plan: PlanInfo; cycle: BillingCycle } | null>(null);
    const [requesting, setRequesting] = useState<{ plan: PlanInfo; cycle: BillingCycle } | null>(null);

    return (
        <div className="igr:space-y-6">
            {banner ? (
                <Callout tone={banner.tone === 'critical' ? 'danger' : 'warning'} title={t(`${text}.title`)}>
                    {t(`${text}.body`, { date: formatDate(banner.until, locale, workspace.timezone) })}
                </Callout>
            ) : null}
            {checking ? <Callout tone="info">{t('billing.back.checking')}</Callout> : null}
            {/* 0.81.0: un administrador ve el plan y el consumo; el cambio de plan y las facturas son de quien paga. */}
            {data.can_manage_billing ? null : <Callout tone="neutral">{t('billing.readOnly')}</Callout>}

            {/* Como Stripe: el plan y lo que te devolvió lado a lado, el uso contra el tope, los planes y las facturas. */}
            <div className={cn('igr:grid igr:items-stretch igr:gap-6', data.return && 'igr:xl:grid-cols-2')}>
                <PlanCard data={data} />
                {data.return ? <ReturnCard data={data.return} locale={locale} /> : null}
            </div>
            <SubscriptionCard data={data} onSubscribe={(plan, cycle) => setPaying({ plan, cycle })} />
            <UsageCard data={data} />
            {data.can_manage_billing ? <ComparePlans data={data} onSubscribe={(plan, cycle) => setPaying({ plan, cycle })} onRequest={(plan, cycle) => setRequesting({ plan, cycle })} /> : null}
            <div className={cn('igr:grid igr:items-start igr:gap-6', data.invoices !== null && 'igr:xl:grid-cols-[minmax(0,1fr)_22rem]')}>
                {data.invoices !== null ? <InvoicesCard invoices={data.invoices} /> : null}
                <ModulesCard data={data} />
            </div>
            {paying ? (
                <SubscribeDialog
                    key={`${paying.plan.id}-${paying.cycle}`}
                    data={data}
                    plan={paying.plan}
                    cycle={paying.cycle}
                    onClose={() => setPaying(null)}
                    onRequest={
                        paying.plan.id !== data.plan?.id
                            ? () => {
                                  setRequesting(paying);
                                  setPaying(null);
                              }
                            : undefined
                    }
                />
            ) : null}
            <RequestPlanDialog plan={requesting?.plan ?? null} cycle={requesting?.cycle ?? 'monthly'} onClose={() => setRequesting(null)} />
        </div>
    );
}

/**
 * Uso del mes en palabras (0.34.0, A13): «De diciembre de 2026», nunca «Periodo 2026-12». Sin cálculo todavía, lo dice
 * con «Actualizar» en lugar de mostrar ceros; los conteos internos (eventos, tokens) no se muestran y los demás van
 * como una lista simple, sin cajas dentro de la tarjeta.
 */
function UsageCard({ data }: { data: BillingOverview }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const locale = workspace.locale;
    const refresh = useRefreshUsage(workspace.id);
    const { limited, counts } = splitMeters(data.usage.meters);
    const shown = visibleCounts(counts);
    const pending = usagePending(data.usage);
    const update = () =>
        refresh.mutate(undefined, {
            onSuccess: () => toast.success(t('billing.refreshed')),
            onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
        });

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('billing.usage.title')}</CardTitle>
                <CardDescription>
                    {t('billing.usage.description', { period: formatPeriod(data.usage.period, locale) })}
                    {data.usage.computed_at ? ` · ${t('billing.usage.computedAt', { at: formatDateTime(data.usage.computed_at, locale, workspace.timezone) })}` : ''}
                </CardDescription>
            </CardHeader>
            <CardContent className="igr:space-y-5">
                {pending ? (
                    <div className="igr:flex igr:flex-col igr:items-start igr:gap-3 igr:rounded-lg igr:bg-muted/50 igr:p-4 igr:sm:flex-row igr:sm:items-center igr:sm:justify-between">
                        <div className="igr:flex igr:items-center igr:gap-3">
                            <IconTile icon={Gauge} tone="indigo" size="sm" />
                            <p className="igr:text-support">{t('billing.usage.pending')}</p>
                        </div>
                        <Button variant="outline" size="sm" className="igr:shrink-0" loading={refresh.isPending} onClick={update}>
                            <RefreshCw />
                            {t('billing.usage.pendingAction')}
                        </Button>
                    </div>
                ) : limited.length > 0 ? (
                    <div className="igr:grid igr:gap-x-8 igr:gap-y-5 igr:md:grid-cols-2 igr:2xl:grid-cols-3">
                        {limited.map((m) => (
                            <UsageMeter key={m.metric} meter={m} locale={locale} />
                        ))}
                    </div>
                ) : (
                    <p className="igr:text-support igr:text-muted-foreground">{t('billing.usage.noLimits')}</p>
                )}
                {!pending && shown.length > 0 ? (
                    <div>
                        <p className="igr:mb-2 igr:text-support igr:font-medium">{t('billing.usage.counts')}</p>
                        <dl className="igr:grid igr:grid-cols-2 igr:gap-2 igr:sm:grid-cols-3 igr:xl:grid-cols-6">
                            {shown.map((m) => (
                                <div key={m.metric} className="igr:rounded-lg igr:bg-muted/50 igr:px-3.5 igr:py-3">
                                    <dt className="igr:truncate igr:text-caption igr:text-muted-foreground">{t(`billing.metric.${m.metric}`)}</dt>
                                    <dd className="igr:mt-0.5 igr:text-body igr:font-semibold igr:tabular-nums">{formatMeterValue(m.metric, m.value, locale)}</dd>
                                </div>
                            ))}
                        </dl>
                    </div>
                ) : null}
            </CardContent>
        </Card>
    );
}

/** El plan más barato por encima del actual (misma métrica): lo que la persona ve como «siguiente paso». */
function nextPlan(data: BillingOverview): PlanInfo | null {
    const plans = comparablePlans(data.plans, data.plan);
    if (data.plan === null) return null;
    const current = Number(data.plan.price_usd);
    return plans.find((p) => p.id !== data.plan?.id && p.clients_included == null && Number(p.price_usd) > current) ?? null;
}

function PlanCard({ data }: { data: BillingOverview }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const plan = data.plan;
    const status = data.account.billing_status;
    const price = plan ? planPrice(plan, workspace.currency) : null;
    const next = nextPlan(data);
    const annual = data.account.billing_cycle === 'annual';
    const extra = plan ? extraClientPrice(plan, workspace.currency) : null;
    const enabled = data.modules.filter((m) => m.enabled).length;
    const gained = next ? data.modules.filter((m) => !m.enabled && next.modules.includes(m.key)) : [];
    const limitText = (c: LimitCell): string =>
        c.kind === 'unlimited'
            ? t('billing.compare.unlimited')
            : c.kind === 'notIncluded'
              ? t('billing.compare.notIncluded')
              : c.kind === 'platform'
                ? '—'
                : c.kind === 'money'
                  ? formatMoney(c.value, 'USD', workspace.locale)
                  : formatNumber(c.value, workspace.locale);

    return (
        <section className="igr:flex igr:flex-col igr:overflow-hidden igr:rounded-2xl igr:border igr:border-primary/15 igr:hero-surface igr:shadow-sm">
            <div className="igr:flex-1 igr:p-5 igr:sm:p-7">
                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                    <p className="igr:text-caption igr:font-semibold igr:tracking-wide igr:text-brand-soft-foreground igr:uppercase">{t('billing.plan.current')}</p>
                    <Badge variant={status === 'suspended' ? 'destructive' : status === 'grace' ? 'warning' : status === 'trial' ? 'secondary' : 'success'}>{t(`billing.status.${status}`)}</Badge>
                </div>
                <h2 className="igr:mt-1 igr:text-[22px] igr:leading-7 igr:font-semibold igr:tracking-tight">{plan ? plan.name : t('billing.plan.none')}</h2>
                {plan && price ? (
                    <>
                        <p className="igr:mt-2">
                            <span className="igr:text-hero igr:font-semibold igr:tabular-nums">{formatMoney(price.amount, price.currency, workspace.locale)}</span>
                            <span className="igr:text-muted-foreground"> {t('billing.plan.perMonth')}</span>
                        </p>
                        {annual ? (
                            <p className="igr:mt-1 igr:text-support igr:text-muted-foreground">{t('billing.annual.pays', { pct: data.annual_discount_pct ?? 0, total: formatMoney(annualPrice(price.amount, data.annual_discount_pct ?? 0).year, price.currency, workspace.locale) })}</p>
                        ) : null}
                        {data.account.paid_until ? <p className="igr:mt-1 igr:text-support igr:font-medium">{t('billing.annual.paidUntil', { month: formatPeriod(data.account.paid_until, workspace.locale) })}</p> : null}
                        {extra ? <p className="igr:mt-1 igr:text-support igr:text-muted-foreground">{t('billing.plan.extraClient', { count: plan.clients_included ?? 0, price: formatMoney(extra.amount, extra.currency, workspace.locale) })}</p> : null}
                        <ul className="igr:mt-3 igr:flex igr:flex-wrap igr:gap-2 igr:text-caption">
                            <li className="igr:rounded-full igr:bg-card/80 igr:px-2.5 igr:py-1 igr:font-medium igr:ring-1 igr:ring-border/70">
                                {plan.included > 0 ? t(`billing.plan.included_${plan.metric}`, { count: plan.included, n: formatNumber(plan.included, workspace.locale) }) : t(`billing.plan.unlimited_${plan.metric}`)}
                            </li>
                            <li className="igr:rounded-full igr:bg-card/80 igr:px-2.5 igr:py-1 igr:font-medium igr:ring-1 igr:ring-border/70">{t('billing.page.modulesCount', { on: enabled, total: data.modules.length })}</li>
                        </ul>
                        {data.plan_source === 'default' ? <p className="igr:mt-3 igr:text-support igr:text-muted-foreground">{t('billing.plan.defaultHelp')}</p> : null}
                        {/* Los topes del plan, para saber qué incluye sin abrir la comparación. */}
                        <dl className="igr:mt-5 igr:grid igr:grid-cols-2 igr:gap-2">
                            {LIMIT_ROWS.map((row) => (
                                <div key={row} className="igr:rounded-lg igr:bg-card/80 igr:px-3 igr:py-2.5 igr:ring-1 igr:ring-border/60">
                                    <dt className="igr:text-caption igr:text-muted-foreground">{t(`billing.limit.${row}`)}</dt>
                                    <dd className="igr:mt-0.5 igr:text-support igr:font-semibold igr:tabular-nums">{limitText(limitCell(row, plan.limits[row]))}</dd>
                                </div>
                            ))}
                        </dl>
                    </>
                ) : (
                    <p className="igr:mt-2 igr:text-support igr:text-muted-foreground">{t('billing.plan.noneHelp')}</p>
                )}
                {data.pending_request ? (
                    <p className="igr:mt-3 igr:rounded-lg igr:bg-card/80 igr:px-3 igr:py-2 igr:text-support">
                        {t('billing.compare.pending', { plan: data.plans.find((p) => p.id === data.pending_request?.to_plan)?.name ?? data.pending_request.to_plan })}
                    </p>
                ) : null}
            </div>
            {next && gained.length > 0 && data.can_manage_billing ? (
                <div className="igr:flex igr:flex-col igr:gap-3 igr:border-t igr:border-primary/15 igr:bg-card/50 igr:px-5 igr:py-4 igr:sm:flex-row igr:sm:items-center igr:sm:justify-between igr:sm:px-7">
                    <div className="igr:min-w-0">
                        <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-support igr:font-semibold">
                            <Sparkles aria-hidden className="igr:size-4 igr:text-primary" />
                            {t('billing.page.nextTitle', { plan: next.name })}
                        </p>
                        <p className="igr:mt-0.5 igr:truncate igr:text-caption igr:text-muted-foreground">{gained.slice(0, 3).map((m) => t(`billing.module.${m.key}`)).join(' · ')}</p>
                    </div>
                    <Button asChild variant="brand" size="sm" className="igr:shrink-0">
                        <a href="#planes">{t('billing.page.upgrade')}</a>
                    </Button>
                </div>
            ) : null}
        </section>
    );
}

function ModulesCard({ data }: { data: BillingOverview }) {
    const { t } = useTranslation();
    return (
        <Card>
            <CardHeader className="igr:pb-3">
                <CardTitle className="igr:text-body">{t('billing.modules.title')}</CardTitle>
                <CardDescription>{t('billing.modules.description')}</CardDescription>
            </CardHeader>
            <CardContent>
                <ul className={cn('igr:grid igr:gap-x-6 igr:gap-y-2', data.invoices === null ? 'igr:sm:grid-cols-2 igr:lg:grid-cols-3' : 'igr:sm:grid-cols-2 igr:xl:grid-cols-1')}>
                    {[...data.modules].sort((a, b) => Number(b.enabled) - Number(a.enabled)).map((m) => (
                        <li key={m.key} className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                            {m.enabled ? <Check aria-hidden className="igr:size-4 igr:text-success" /> : <Lock aria-hidden className="igr:size-4 igr:text-muted-foreground" />}
                            <span className={m.enabled ? '' : 'igr:text-muted-foreground'}>{t(`billing.module.${m.key}`)}</span>
                            <span className="igr:sr-only">{m.enabled ? t('billing.modules.active') : t('billing.modules.inactive')}</span>
                            {m.enabled && !m.in_plan ? <Badge variant="outline">{t('billing.modules.forced')}</Badge> : null}
                        </li>
                    ))}
                </ul>
            </CardContent>
        </Card>
    );
}

function InvoicesCard({ invoices }: { invoices: Invoice[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('billing.invoices.title')}</CardTitle>
                <CardDescription>{t('billing.invoices.description')}</CardDescription>
            </CardHeader>
            <CardContent>
                {invoices.length === 0 ? (
                    <div className="igr:flex igr:flex-col igr:items-center igr:gap-2 igr:rounded-lg igr:bg-muted/50 igr:px-4 igr:py-8 igr:text-center">
                        <IconTile icon={Receipt} tone="slate" />
                        <p className="igr:text-support igr:font-medium">{t('billing.invoices.empty')}</p>
                        <p className="igr:max-w-sm igr:text-caption igr:text-muted-foreground">{t('billing.invoices.emptyHelp')}</p>
                    </div>
                ) : (
                    <Table>
                        <THead>
                            <TR>
                                <TH>{t('billing.invoices.number')}</TH>
                                <TH>{t('billing.invoices.period')}</TH>
                                <TH className="igr:text-right">{t('billing.invoices.total')}</TH>
                                <TH>{t('billing.invoices.status')}</TH>
                                <TH>{t('billing.invoices.due')}</TH>
                                <TH className="igr:text-right">
                                    <span className="igr:sr-only">{t('billing.invoices.actions')}</span>
                                </TH>
                            </TR>
                        </THead>
                        <TBody>
                            {invoices.map((inv) => (
                                <TR key={inv.id}>
                                    <TD className="igr:font-medium">{inv.number}</TD>
                                    <TD>
                                        {(inv.months ?? 1) > 1 && inv.period_end
                                            ? t('billing.invoices.range', { from: formatPeriod(inv.period, workspace.locale), to: formatPeriod(inv.period_end, workspace.locale) })
                                            : formatPeriod(inv.period, workspace.locale)}
                                    </TD>
                                    <TD className="igr:text-right igr:tabular-nums">{formatMoney(inv.total, inv.currency, workspace.locale)}</TD>
                                    <TD>
                                        <Badge variant={invoiceTone(inv.status)}>{t(`billing.invoiceStatus.${inv.status}`)}</Badge>
                                    </TD>
                                    <TD>{formatDate(inv.due_at, workspace.locale, workspace.timezone)}</TD>
                                    <TD className="igr:text-right">
                                        <div className="igr:flex igr:justify-end igr:gap-1.5">
                                            {inv.payment_url && (inv.status === 'sent' || inv.status === 'overdue') ? (
                                                <Button asChild size="sm">
                                                    <a href={inv.payment_url} target="_blank" rel="noopener noreferrer" aria-label={t('billing.invoices.payFor', { number: inv.number })}>
                                                        <ExternalLink />
                                                        {t('billing.invoices.pay')}
                                                    </a>
                                                </Button>
                                            ) : null}
                                            {inv.has_pdf ? (
                                                <Button asChild size="sm" variant="outline">
                                                    <a href={invoicePdfUrl(workspace.id, inv.id)} download aria-label={t('billing.invoices.pdfFor', { number: inv.number })}>
                                                        <Download />
                                                        {t('billing.invoices.pdf')}
                                                    </a>
                                                </Button>
                                            ) : null}
                                        </div>
                                    </TD>
                                </TR>
                            ))}
                        </TBody>
                    </Table>
                )}
            </CardContent>
        </Card>
    );
}

type OnPlan = (plan: PlanInfo, cycle: BillingCycle) => void;

function ComparePlans({ data, onSubscribe, onRequest }: { data: BillingOverview; onSubscribe: OnPlan; onRequest: OnPlan }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [leaving, setLeaving] = useState(false);
    const sub = data.subscription ?? null;
    const discount = data.annual_discount_pct ?? 0;
    const [cycle, setCycle] = useState<BillingCycle>(discount > 0 ? (data.account.billing_cycle ?? 'monthly') : 'monthly');
    const plans = comparablePlans(data.plans, data.plan);
    const highlights = new Map(planHighlights(plans).map((h) => [h.id, h]));
    if (plans.length === 0) return null;
    const n = (v: number) => formatNumber(v, workspace.locale);
    const cell = (c: LimitCell): string => {
        switch (c.kind) {
            case 'unlimited':
                return t('billing.compare.unlimited');
            case 'notIncluded':
                return t('billing.compare.notIncluded');
            case 'platform':
                return '—';
            case 'money':
                return formatMoney(c.value, 'USD', workspace.locale);
            default:
                return n(c.value);
        }
    };

    // Lo que se puede pagar en línea o pedir: otro plan o, en el mismo, la otra forma de pago. Con un cobro automático que
    // cambia a otro plan más adelante, el de ahora también se puede volver a elegir.
    const changing = subscriptionLive(sub) && sub.plan_id !== data.plan?.id;
    const own = (p: PlanInfo) => data.plan?.id === p.id && !changing && (data.plan_source !== 'assigned' || cycle === (data.account.billing_cycle ?? 'monthly') || Number(p.price_usd) === 0);
    const online = (p: PlanInfo) => canSubscribe(data, p);
    const free = (p: PlanInfo) => Number(p.price_usd) === 0;
    const scheduled = (p: PlanInfo) => data.plan?.id !== p.id && alreadySubscribed(sub, p.id, cycle);
    // Dejar el plan pagado por el gratuito es cancelar el cobro automático y no seguir con el plan.
    const leaves = (p: PlanInfo) => free(p) && subscriptionLive(sub) && data.can_end_plan === true;
    const requested = (p: PlanInfo) => !online(p) && !leaves(p) && data.pending_request?.to_plan === p.id && (data.pending_request.billing_cycle ?? 'monthly') === cycle;
    const shown = (p: PlanInfo) => {
        const price = planPrice(p, workspace.currency);
        const annual = cycle === 'annual' ? annualPrice(price.amount, discount) : null;
        return { month: formatMoney(annual?.month ?? price.amount, price.currency, workspace.locale), year: annual && annual.year > 0 ? formatMoney(annual.year, price.currency, workspace.locale) : null };
    };
    const label = (p: PlanInfo) => {
        if (scheduled(p)) return t('billing.compare.scheduled');
        if (requested(p)) return t('billing.compare.requested');
        const same = data.plan?.id === p.id && !changing;
        if (online(p) || leaves(p)) return same ? t(`billing.annual.pay_${cycle}`) : t(changing && data.plan?.id === p.id ? 'billing.compare.stay' : 'billing.compare.choose');
        return same ? t(`billing.annual.request_${cycle}`) : t('billing.compare.request');
    };
    // El texto del botón se repite en todas las tarjetas: el lector de pantalla oye además de qué plan es (0.81.0).
    const spoken = (p: PlanInfo) => `${label(p)}: ${p.name}`;
    const blocked = (p: PlanInfo) => requested(p) || scheduled(p);
    const pick = (p: PlanInfo) => (leaves(p) ? setLeaving(true) : online(p) ? onSubscribe(p, cycle) : onRequest(p, cycle));

    return (
        <section id="planes" aria-labelledby="planes-titulo" className="igr:@container igr:scroll-mt-6 igr:space-y-4">
            <div className="igr:flex igr:flex-wrap igr:items-end igr:justify-between igr:gap-3">
                <div>
                    <h2 id="planes-titulo" className="igr:text-section igr:font-semibold igr:tracking-tight">
                        {t('billing.compare.title')}
                    </h2>
                    <p className="igr:text-support igr:text-muted-foreground">{t((data.gateways?.length ?? 0) > 0 && data.can_manage_billing ? 'billing.compare.descriptionOnline' : 'billing.compare.description')}</p>
                </div>
                {discount > 0 ? (
                    <div role="group" aria-label={t('billing.annual.label')} className="igr:inline-flex igr:rounded-lg igr:bg-muted igr:p-0.5 igr:text-support">
                        {(['monthly', 'annual'] as const).map((c) => (
                            <button
                                key={c}
                                type="button"
                                aria-pressed={cycle === c}
                                onClick={() => setCycle(c)}
                                className={cn(
                                    'igr:cursor-pointer igr:rounded-md igr:px-3 igr:py-1.5 igr:font-medium igr:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                                    cycle === c ? 'igr:bg-card igr:text-foreground igr:shadow-sm' : 'igr:text-muted-foreground',
                                )}
                            >
                                {t(`billing.annual.${c}`, { pct: discount })}
                            </button>
                        ))}
                    </div>
                ) : null}
            </div>
            <div className={cn('igr:grid igr:gap-3', planGridClass(plans.length))}>
                {plans.map((p) => {
                    const price = shown(p);
                    const current = data.plan?.id === p.id;
                    const extra = extraClientPrice(p, workspace.currency);
                    return (
                        <Card key={p.id} className={cn('igr:flex igr:flex-col igr:p-5', current && 'igr:border-primary igr:bg-brand-soft/30 igr:ring-1 igr:ring-primary/30')}>
                            <div className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                                <h3 className="igr:text-[15px] igr:font-semibold">{p.name}</h3>
                                {current ? <Badge variant="brand">{t('billing.compare.current')}</Badge> : null}
                            </div>
                            <p className="igr:mt-2">
                                <span className="igr:text-figure igr:font-semibold igr:tabular-nums">{price.month}</span>
                                <span className="igr:text-support igr:text-muted-foreground"> {t('billing.plan.perMonth')}</span>
                            </p>
                            {price.year ? <p className="igr:text-caption igr:text-muted-foreground">{t('billing.annual.perYear', { total: price.year })}</p> : null}
                            <p className="igr:mt-1 igr:text-support igr:text-muted-foreground">
                                {p.included > 0 ? t(`billing.plan.included_${p.metric}`, { count: p.included, n: n(p.included) }) : t(`billing.plan.unlimited_${p.metric}`)}
                                {p.clients_included != null ? ` ${t('billing.plan.perClient')}` : ''}
                            </p>
                            {extra ? <p className="igr:mt-1 igr:text-support igr:text-muted-foreground">{t('billing.plan.extraClient', { count: p.clients_included ?? 0, price: formatMoney(extra.amount, extra.currency, workspace.locale) })}</p> : null}
                            <p className="igr:mt-1 igr:text-support igr:text-muted-foreground">
                                {[
                                    p.limits.users ? t('billing.compare.short_users', { count: p.limits.users, n: n(p.limits.users) }) : null,
                                    p.limits.emails ? t('billing.compare.short_emails', { count: p.limits.emails, n: n(p.limits.emails) }) : null,
                                    p.limits.ai_budget_usd ? t('billing.compare.short_ai', { amount: formatMoney(p.limits.ai_budget_usd, 'USD', workspace.locale) }) : null,
                                ]
                                    .filter((x) => x !== null)
                                    .join(' · ')}
                            </p>
                            {p.ai_by_consumption ? <p className="igr:mt-1 igr:text-support igr:text-muted-foreground">{t('billing.plan.aiByConsumption')}</p> : null}
                            <div className="igr:mt-4 igr:flex-1 igr:border-t igr:pt-3">
                                <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">
                                    {highlights.get(p.id)?.previous ? t('billing.page.allOf', { plan: highlights.get(p.id)?.previous }) : t('billing.page.planModules', { count: p.modules.length })}
                                </p>
                                <ul className="igr:mt-2 igr:space-y-1.5 igr:text-support">
                                    {(highlights.get(p.id)?.added ?? []).slice(0, 4).map((key) => (
                                        <li key={key} className="igr:flex igr:gap-2">
                                            <Check aria-hidden className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-success" />
                                            {t(`billing.module.${key}`)}
                                        </li>
                                    ))}
                                    {(highlights.get(p.id)?.added.length ?? 0) > 4 ? (
                                        <li className="igr:pl-6 igr:text-caption igr:text-muted-foreground">{t('billing.page.andMore', { count: (highlights.get(p.id)?.added.length ?? 0) - 4 })}</li>
                                    ) : null}
                                </ul>
                            </div>
                            {data.can_manage_billing && !own(p) ? (
                                <Button className="igr:mt-4" size="sm" variant={blocked(p) ? 'secondary' : 'outline'} aria-label={spoken(p)} disabled={blocked(p)} onClick={() => pick(p)}>
                                    {label(p)}
                                </Button>
                            ) : null}
                        </Card>
                    );
                })}
            </div>
            <details className="igr:rounded-xl igr:border igr:bg-card">
                <summary className="igr:cursor-pointer igr:rounded-xl igr:px-5 igr:py-3 igr:text-support igr:font-medium igr:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring">{t('billing.page.compareAll')}</summary>
                <div className="igr:border-t">
                <Table>
                    <THead>
                        <TR>
                            <TH>
                                <span className="igr:sr-only">{t('billing.compare.feature')}</span>
                            </TH>
                            {plans.map((p) => (
                                <TH key={p.id} className="igr:min-w-36">
                                    <div className="igr:flex igr:flex-col igr:gap-1">
                                        <span className="igr:text-foreground">{p.name}</span>
                                        {data.plan?.id === p.id ? <Badge className="igr:w-fit">{t('billing.compare.current')}</Badge> : null}
                                    </div>
                                </TH>
                            ))}
                        </TR>
                    </THead>
                    <TBody>
                        <TR>
                            <TD className="igr:text-muted-foreground">{t('billing.compare.price')}</TD>
                            {plans.map((p) => (
                                <TD key={p.id} className="igr:tabular-nums igr:font-medium">
                                    {shown(p).month}
                                </TD>
                            ))}
                        </TR>
                        <TR>
                            <TD className="igr:text-muted-foreground">{t('billing.compare.volume')}</TD>
                            {plans.map((p) => (
                                <TD key={p.id} className="igr:tabular-nums">
                                    {p.included > 0 ? t(`billing.compare.volume_${p.metric}`, { count: p.included, n: n(p.included) }) : t('billing.compare.unlimited')}
                                </TD>
                            ))}
                        </TR>
                        {LIMIT_ROWS.map((row) => (
                            <TR key={row}>
                                <TD className="igr:text-muted-foreground">{t(`billing.limit.${row}`)}</TD>
                                {plans.map((p) => (
                                    <TD key={p.id} className="igr:tabular-nums">
                                        {cell(limitCell(row, p.limits[row]))}
                                    </TD>
                                ))}
                            </TR>
                        ))}
                        {data.modules.map((m) => (
                            <TR key={m.key}>
                                <TD className="igr:text-muted-foreground">{t(`billing.module.${m.key}`)}</TD>
                                {plans.map((p) => (
                                    <TD key={p.id}>
                                        {p.modules.includes(m.key) ? (
                                            <>
                                                <Check aria-hidden className="igr:size-4 igr:text-success" />
                                                <span className="igr:sr-only">{t('billing.compare.included')}</span>
                                            </>
                                        ) : (
                                            <span className="igr:text-muted-foreground" aria-label={t('billing.compare.notIncluded')}>
                                                —
                                            </span>
                                        )}
                                    </TD>
                                ))}
                            </TR>
                        ))}
                        {data.can_manage_billing ? (
                            <TR>
                                <TD />
                                {plans.map((p) => (
                                    <TD key={p.id}>
                                        {own(p) ? null : (
                                            <Button size="sm" variant={blocked(p) ? 'secondary' : 'outline'} aria-label={spoken(p)} disabled={blocked(p)} onClick={() => pick(p)}>
                                                {label(p)}
                                            </Button>
                                        )}
                                    </TD>
                                ))}
                            </TR>
                        ) : null}
                    </TBody>
                </Table>
                </div>
            </details>
            {leaving && sub ? (
                <CancelSubscriptionDialog subscription={sub} planName={data.plans.find((p) => p.id === sub.plan_id)?.name ?? data.plan?.name ?? ''} canEndPlan initial="plan" onClose={() => setLeaving(false)} />
            ) : null}
        </section>
    );
}

function RequestPlanDialog({ plan, cycle, onClose }: { plan: PlanInfo | null; cycle: BillingCycle; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const request = useRequestPlan(workspace.id);
    const [note, setNote] = useState('');

    return (
        <Dialog open={plan !== null} onOpenChange={(open) => (!open ? onClose() : undefined)}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>
                        {t('billing.compare.dialogTitle', {
                            plan: plan?.name ?? '',
                        })}
                    </DialogTitle>
                    <DialogDescription>
                        {t('billing.compare.dialogBody')}
                        {cycle === 'annual' ? ` ${t('billing.annual.dialog')}` : ''}
                    </DialogDescription>
                </DialogHeader>
                <label className="igr:space-y-1.5 igr:text-sm">
                    <span className="igr:font-medium">{t('billing.compare.note')}</span>
                    <Textarea value={note} maxLength={500} rows={3} onChange={(e) => setNote(e.target.value)} />
                </label>
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button
                        loading={request.isPending}
                        onClick={() =>
                            plan &&
                            request.mutate(
                                {
                                    plan_id: plan.id,
                                    billing_cycle: cycle,
                                    ...(note.trim() !== '' ? { note: note.trim() } : {}),
                                },
                                {
                                    onSuccess: () => {
                                        toast.success(t('billing.compare.sent'));
                                        setNote('');
                                        onClose();
                                    },
                                    onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
                                },
                            )
                        }
                    >
                        {t('billing.compare.send')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
