import { Check, Download, ExternalLink, Gauge, Lock, RefreshCw, Sparkles } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Textarea } from '@/components/ui/input';
import { ErrorState, PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatDate, formatDateTime, formatMoney, formatNumber, formatPeriod } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type BillingOverview, type Invoice, type PlanInfo, invoicePdfUrl, useBilling, useRefreshUsage, useRequestPlan } from './api';
import { LIMIT_ROWS, type LimitCell, billingBanner, comparablePlans, limitCell, planGridClass, planPrice, splitMeters, usagePending, visibleCounts } from './model';
import { ReturnCard } from './ReturnCard';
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
                <div className="igr:grid igr:gap-3 igr:md:grid-cols-2">
                    <Skeleton className="igr:h-40" />
                    <Skeleton className="igr:h-40" />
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

    return (
        <div className="igr:space-y-6">
            {banner ? (
                <Callout tone={banner.tone === 'critical' ? 'danger' : 'warning'} title={t(`billing.banner.${banner.kind}.title`)}>
                    {t(`billing.banner.${banner.kind}.body`, { date: formatDate(banner.until, locale, workspace.timezone) })}
                </Callout>
            ) : null}

            <PlanCard data={data} />
            {data.return ? <ReturnCard data={data.return} locale={locale} /> : null}
            <UsageCard data={data} />
            <ComparePlans data={data} />
            <ModulesCard data={data} />
            {data.invoices !== null ? <InvoicesCard invoices={data.invoices} /> : null}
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
                    <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1 igr:text-support igr:text-muted-foreground">
                        {t('billing.usage.pending')}
                        <Button variant="link" size="sm" className="igr:h-auto igr:p-0" loading={refresh.isPending} onClick={update}>
                            {t('billing.usage.pendingAction')}
                        </Button>
                    </p>
                ) : limited.length > 0 ? (
                    <div className="igr:grid igr:gap-x-8 igr:gap-y-5 igr:md:grid-cols-2">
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
                        <dl className="igr:grid igr:grid-cols-2 igr:gap-x-6 igr:gap-y-2 igr:sm:grid-cols-3">
                            {shown.map((m) => (
                                <div key={m.metric} className="igr:flex igr:items-baseline igr:justify-between igr:gap-2 igr:text-support">
                                    <dt className="igr:truncate igr:text-muted-foreground">{t(`billing.metric.${m.metric}`)}</dt>
                                    <dd className="igr:font-semibold igr:tabular-nums">{formatMeterValue(m.metric, m.value, locale)}</dd>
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
    return plans.find((p) => p.id !== data.plan?.id && Number(p.price_usd) > current) ?? null;
}

function PlanCard({ data }: { data: BillingOverview }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const plan = data.plan;
    const status = data.account.billing_status;
    const price = plan ? planPrice(plan, workspace.currency) : null;
    const next = nextPlan(data);
    const enabled = data.modules.filter((m) => m.enabled).length;
    const gained = next ? data.modules.filter((m) => !m.enabled && next.modules.includes(m.key)) : [];

    return (
        <section className="igr:overflow-hidden igr:rounded-2xl igr:border igr:border-primary/15 igr:hero-surface igr:shadow-sm">
            <div className="igr:grid igr:gap-6 igr:p-5 igr:sm:p-7 igr:lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
                <div className="igr:min-w-0">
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
                            <p className="igr:mt-1 igr:text-support igr:text-muted-foreground">
                                {plan.included > 0 ? t(`billing.plan.included_${plan.metric}`, { count: plan.included, n: formatNumber(plan.included, workspace.locale) }) : t(`billing.plan.unlimited_${plan.metric}`)}
                                {' · '}
                                {t('billing.page.modulesCount', { on: enabled, total: data.modules.length })}
                            </p>
                            {data.plan_source === 'default' ? <p className="igr:mt-2 igr:text-support igr:text-muted-foreground">{t('billing.plan.defaultHelp')}</p> : null}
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
                {next && gained.length > 0 ? (
                    <div className="igr:border-t igr:border-primary/15 igr:pt-5 igr:lg:border-t-0 igr:lg:border-l igr:lg:pt-0 igr:lg:pl-6">
                        <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-support igr:font-semibold">
                            <Sparkles aria-hidden className="igr:size-4 igr:text-primary" />
                            {t('billing.page.nextTitle', { plan: next.name })}
                        </p>
                        <p className="igr:mt-1 igr:text-support igr:text-muted-foreground">
                            {next.included > 0 ? t(`billing.plan.included_${next.metric}`, { count: next.included, n: formatNumber(next.included, workspace.locale) }) : t(`billing.plan.unlimited_${next.metric}`)}
                        </p>
                        <ul className="igr:mt-3 igr:space-y-1 igr:text-support">
                            {gained.slice(0, 4).map((m) => (
                                <li key={m.key} className="igr:flex igr:gap-2">
                                    <Check aria-hidden className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-success" />
                                    {t(`billing.module.${m.key}`)}
                                </li>
                            ))}
                        </ul>
                        <Button asChild className="igr:mt-4" variant="brand">
                            <a href="#planes">{t('billing.page.upgrade')}</a>
                        </Button>
                    </div>
                ) : null}
            </div>
        </section>
    );
}

function ModulesCard({ data }: { data: BillingOverview }) {
    const { t } = useTranslation();
    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('billing.modules.title')}</CardTitle>
                <CardDescription>{t('billing.modules.description')}</CardDescription>
            </CardHeader>
            <CardContent>
                <ul className="igr:grid igr:gap-x-6 igr:gap-y-2 igr:sm:grid-cols-2 igr:lg:grid-cols-3">
                    {data.modules.map((m) => (
                        <li key={m.key} className="igr:flex igr:items-center igr:gap-2 igr:text-sm">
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
    const tone = (s: Invoice['status']) => (s === 'paid' ? 'success' : s === 'overdue' ? 'destructive' : s === 'void' ? 'outline' : 'secondary');

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('billing.invoices.title')}</CardTitle>
            </CardHeader>
            <CardContent>
                {invoices.length === 0 ? (
                    <p className="igr:text-support igr:text-muted-foreground">{t('billing.invoices.empty')}</p>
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
                                    <TD>{formatPeriod(inv.period, workspace.locale)}</TD>
                                    <TD className="igr:text-right igr:tabular-nums">{formatMoney(inv.total, inv.currency, workspace.locale)}</TD>
                                    <TD>
                                        <Badge variant={tone(inv.status)}>{t(`billing.invoiceStatus.${inv.status}`)}</Badge>
                                    </TD>
                                    <TD>{formatDate(inv.due_at, workspace.locale, workspace.timezone)}</TD>
                                    <TD className="igr:text-right">
                                        <div className="igr:flex igr:justify-end igr:gap-1.5">
                                            {inv.payment_url && (inv.status === 'sent' || inv.status === 'overdue') ? (
                                                <Button asChild size="sm">
                                                    <a href={inv.payment_url} target="_blank" rel="noopener noreferrer">
                                                        <ExternalLink />
                                                        {t('billing.invoices.pay')}
                                                    </a>
                                                </Button>
                                            ) : null}
                                            {inv.has_pdf ? (
                                                <Button asChild size="sm" variant="outline">
                                                    <a href={invoicePdfUrl(workspace.id, inv.id)} download>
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

function ComparePlans({ data }: { data: BillingOverview }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [target, setTarget] = useState<PlanInfo | null>(null);
    const plans = comparablePlans(data.plans, data.plan);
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

    return (
        <section id="planes" aria-labelledby="planes-titulo" className="igr:@container igr:scroll-mt-6 igr:space-y-4">
            <div>
                <h2 id="planes-titulo" className="igr:text-section igr:font-semibold igr:tracking-tight">
                    {t('billing.compare.title')}
                </h2>
                <p className="igr:text-support igr:text-muted-foreground">{t('billing.compare.description')}</p>
            </div>
            <div className={cn('igr:grid igr:gap-3', planGridClass(plans.length))}>
                {plans.map((p) => {
                    const price = planPrice(p, workspace.currency);
                    const current = data.plan?.id === p.id;
                    const requested = data.pending_request?.to_plan === p.id;
                    return (
                        <Card key={p.id} className={cn('igr:flex igr:flex-col igr:p-4', current && 'igr:border-primary igr:ring-1 igr:ring-primary/30')}>
                            <div className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                                <h3 className="igr:text-[15px] igr:font-semibold">{p.name}</h3>
                                {current ? <Badge variant="brand">{t('billing.compare.current')}</Badge> : null}
                            </div>
                            <p className="igr:mt-2">
                                <span className="igr:text-figure igr:font-semibold igr:tabular-nums">{formatMoney(price.amount, price.currency, workspace.locale)}</span>
                                <span className="igr:text-support igr:text-muted-foreground"> {t('billing.plan.perMonth')}</span>
                            </p>
                            <p className="igr:mt-1 igr:text-support igr:text-muted-foreground">
                                {p.included > 0 ? t(`billing.plan.included_${p.metric}`, { count: p.included, n: n(p.included) }) : t(`billing.plan.unlimited_${p.metric}`)}
                            </p>
                            <p className="igr:mt-3 igr:flex-1 igr:text-support">{t('billing.page.planModules', { count: p.modules.length })}</p>
                            {data.can_manage_billing && !current ? (
                                <Button className="igr:mt-4" size="sm" variant={requested ? 'secondary' : 'outline'} disabled={requested} onClick={() => setTarget(p)}>
                                    {requested ? t('billing.compare.requested') : t('billing.compare.request')}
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
                            {plans.map((p) => {
                                const price = planPrice(p, workspace.currency);
                                return (
                                    <TD key={p.id} className="igr:tabular-nums igr:font-medium">
                                        {formatMoney(price.amount, price.currency, workspace.locale)}
                                    </TD>
                                );
                            })}
                        </TR>
                        <TR>
                            <TD className="igr:text-muted-foreground">{t(`billing.metric.${plans[0]?.metric ?? 'orders'}`)}</TD>
                            {plans.map((p) => (
                                <TD key={p.id} className="igr:tabular-nums">
                                    {cell(limitCell('included', p.included))}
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
                                        {data.plan?.id === p.id ? null : (
                                            <Button
                                                size="sm"
                                                variant={data.pending_request?.to_plan === p.id ? 'secondary' : 'outline'}
                                                disabled={data.pending_request?.to_plan === p.id}
                                                onClick={() => setTarget(p)}
                                            >
                                                {data.pending_request?.to_plan === p.id ? t('billing.compare.requested') : t('billing.compare.request')}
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
            <RequestPlanDialog plan={target} onClose={() => setTarget(null)} />
        </section>
    );
}

function RequestPlanDialog({ plan, onClose }: { plan: PlanInfo | null; onClose: () => void }) {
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
                    <DialogDescription>{t('billing.compare.dialogBody')}</DialogDescription>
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
