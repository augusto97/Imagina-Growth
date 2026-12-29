import { Check } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Fold } from '@/components/ui/fold';
import { SegmentedControl } from '@/components/ui/segmented';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber } from '@/lib/format';
import { plusTax } from '@/lib/plusTax';
import type { BillingCycle, BillingOverview, PlanInfo } from './api';
import { LIMIT_ROWS, alreadySubscribed, annualPrice, asksToKeep, canKeep, canSubscribe, comparablePlans, extraClientPrice, limitCell, nextPlan, planGridClass, planHighlights, planPrice, subscriptionLive } from './model';
import { useLimitText } from './PlanHero';
import { CancelSubscriptionDialog } from './SubscriptionDialogs';

export type OnPlan = (plan: PlanInfo, cycle: BillingCycle) => void;

/** Los planes lado a lado, con lo que suma cada uno, y la comparación completa plegada. Lleno, solo el botón del siguiente paso. */
export function ComparePlans({ data, onSubscribe, onRequest }: { data: BillingOverview; onSubscribe: OnPlan; onRequest: OnPlan }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [leaving, setLeaving] = useState(false);
    const cell = useLimitText();
    const sub = data.subscription ?? null;
    const discount = data.annual_discount_pct ?? 0;
    const [cycle, setCycle] = useState<BillingCycle>(discount > 0 ? (data.account.billing_cycle ?? 'monthly') : 'monthly');
    const plans = comparablePlans(data.plans, data.plan);
    const highlights = new Map(planHighlights(plans).map((h) => [h.id, h]));
    if (plans.length === 0) return null;
    const n = (v: number) => formatNumber(v, workspace.locale);

    // Lo que se puede pagar en línea o pedir: otro plan o, en el mismo, la otra forma de pago. Con un cobro automático que
    // cambia a otro plan más adelante, el de ahora también se puede volver a elegir.
    const changing = subscriptionLive(sub) && sub.plan_id !== data.plan?.id;
    // En la prueba, el plan que se está probando también se elige: es quedarse con él (0.84.0).
    const keeps = (p: PlanInfo) => data.plan?.id === p.id && canKeep(data);
    const own = (p: PlanInfo) =>
        data.plan?.id === p.id && !changing && !keeps(p) && (asksToKeep(data) || data.plan_source !== 'assigned' || cycle === (data.account.billing_cycle ?? 'monthly') || Number(p.price_usd) === 0);
    const online = (p: PlanInfo) => canSubscribe(data, p);
    const free = (p: PlanInfo) => Number(p.price_usd) === 0;
    const scheduled = (p: PlanInfo) => data.plan?.id !== p.id && alreadySubscribed(sub, p.id, cycle);
    // Dejar el plan pagado por el gratuito es cancelar el cobro automático y no seguir con el plan.
    const leaves = (p: PlanInfo) => free(p) && subscriptionLive(sub) && data.can_end_plan === true;
    const requested = (p: PlanInfo) => !online(p) && !leaves(p) && data.pending_request?.to_plan === p.id && (data.pending_request.billing_cycle ?? 'monthly') === cycle;
    const shown = (p: PlanInfo) => {
        const price = planPrice(p, workspace.currency);
        const annual = cycle === 'annual' ? annualPrice(price.amount, discount) : null;
        return { month: formatMoney(annual?.month ?? price.amount, price.currency, workspace.locale), year: annual && annual.year > 0 ? plusTax(formatMoney(annual.year, price.currency, workspace.locale), p.plus_tax) : null, taxed: p.plus_tax === true && Number(price.amount) > 0 };
    };
    const label = (p: PlanInfo) => {
        if (scheduled(p)) return t('billing.compare.scheduled');
        if (requested(p)) return t('billing.compare.requested');
        if (keeps(p)) return t('billing.plan.keep');
        const same = data.plan?.id === p.id && !changing;
        if (online(p) || leaves(p)) return same ? t(`billing.annual.pay_${cycle}`) : t(changing && data.plan?.id === p.id ? 'billing.compare.stay' : 'billing.compare.choose');
        return same ? t(`billing.annual.request_${cycle}`) : t('billing.compare.request');
    };
    const blocked = (p: PlanInfo) => requested(p) || scheduled(p);
    const pick = (p: PlanInfo) => (leaves(p) ? setLeaving(true) : online(p) ? onSubscribe(p, cycle) : onRequest(p, cycle));
    const step = canKeep(data) ? data.plan?.id : nextPlan(data)?.id;
    // El texto del botón se repite en todas las tarjetas: el lector de pantalla oye además de qué plan es (0.81.0).
    const button = (p: PlanInfo, main: boolean, className?: string) =>
        data.can_manage_billing && !own(p) ? (
            <Button className={className} size="sm" variant={blocked(p) ? 'secondary' : main ? 'default' : 'outline'} aria-label={`${label(p)}: ${p.name}`} disabled={blocked(p)} onClick={() => pick(p)}>
                {label(p)}
            </Button>
        ) : null;

    return (
        <section id="planes" aria-labelledby="planes-titulo" className="igr:@container igr:scroll-mt-6 igr:space-y-4">
            <div className="igr:flex igr:flex-wrap igr:items-end igr:justify-between igr:gap-3">
                <div>
                    <h2 id="planes-titulo" className="igr:text-section igr:font-semibold igr:tracking-tight">
                        {t('billing.compare.title')}
                    </h2>
                    <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{t((data.gateways?.length ?? 0) > 0 && data.can_manage_billing ? 'billing.compare.descriptionOnline' : 'billing.compare.description')}</p>
                </div>
                {discount > 0 ? (
                    <SegmentedControl
                        label={t('billing.annual.label')}
                        value={cycle}
                        onChange={setCycle}
                        options={(['monthly', 'annual'] as const).map((c) => ({ value: c, label: t(`billing.annual.${c}`, { pct: discount }) }))}
                    />
                ) : null}
            </div>
            <div className={cn('igr:grid igr:gap-3', planGridClass(plans.length))}>
                {plans.map((p) => {
                    const price = shown(p);
                    const current = data.plan?.id === p.id;
                    const extra = extraClientPrice(p, workspace.currency);
                    const plus = highlights.get(p.id);
                    const added = plus?.added ?? [];
                    return (
                        <Card key={p.id} className={cn('igr:flex igr:flex-col igr:p-4 igr:sm:p-5', current && 'igr:border-primary/50')}>
                            <div className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                                <h3 className="igr:text-body igr:font-semibold">{p.name}</h3>
                                {current ? <Badge variant="brand">{t('billing.compare.current')}</Badge> : null}
                            </div>
                            <p className="igr:mt-2">
                                <span className="igr:text-figure igr:font-semibold igr:tabular-nums">{price.month}</span>
                                <span className="igr:text-support igr:text-muted-foreground"> {t(price.taxed ? 'billing.plan.perMonthTax' : 'billing.plan.perMonth')}</span>
                            </p>
                            {price.year ? <p className="igr:text-caption igr:text-muted-foreground">{t('billing.annual.perYear', { total: price.year })}</p> : null}
                            <div className="igr:mt-1.5 igr:space-y-1 igr:text-support igr:text-muted-foreground">
                                <p>
                                    {p.included > 0 ? t(`billing.plan.included_${p.metric}`, { count: p.included, n: n(p.included) }) : t(`billing.plan.unlimited_${p.metric}`)}
                                    {p.clients_included != null ? ` ${t('billing.plan.perClient')}` : ''}
                                </p>
                                {extra ? <p>{t('billing.plan.extraClient', { count: p.clients_included ?? 0, price: plusTax(formatMoney(extra.amount, extra.currency, workspace.locale), p.plus_tax, extra.amount) })}</p> : null}
                                <p>
                                    {[
                                        p.limits.users ? t('billing.compare.short_users', { count: p.limits.users, n: n(p.limits.users) }) : null,
                                        p.limits.emails ? t('billing.compare.short_emails', { count: p.limits.emails, n: n(p.limits.emails) }) : null,
                                        p.limits.ai_budget_usd ? t('billing.compare.short_ai', { amount: formatMoney(p.limits.ai_budget_usd, 'USD', workspace.locale) }) : null,
                                    ]
                                        .filter((x) => x !== null)
                                        .join(' · ')}
                                </p>
                                {p.ai_by_consumption ? <p>{t('billing.plan.aiByConsumption')}</p> : null}
                            </div>
                            <div className="igr:mt-4 igr:flex-1 igr:border-t igr:pt-3">
                                <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">
                                    {plus?.previous ? t('billing.page.allOf', { plan: plus.previous }) : t('billing.page.planModules', { count: p.modules.length })}
                                </p>
                                <ul className="igr:mt-2 igr:space-y-1.5 igr:text-support">
                                    {added.slice(0, 4).map((key) => (
                                        <li key={key} className="igr:flex igr:gap-2">
                                            <Check aria-hidden className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-success-icon" />
                                            {t(`billing.module.${key}`)}
                                        </li>
                                    ))}
                                    {added.length > 4 ? <li className="igr:pl-6 igr:text-caption igr:text-muted-foreground">{t('billing.page.andMore', { count: added.length - 4 })}</li> : null}
                                </ul>
                            </div>
                            {button(p, p.id === step, 'igr:mt-4')}
                        </Card>
                    );
                })}
            </div>
            <Card className="igr:overflow-hidden">
                <Fold label={t('billing.page.compareAll')}>
                    <div className="igr:border-t">
                        <Table aria-label={t('billing.compare.title')}>
                            <THead>
                                <TR>
                                    <TH>
                                        <span className="igr:sr-only">{t('billing.compare.feature')}</span>
                                    </TH>
                                    {plans.map((p) => (
                                        <TH key={p.id} className="igr:min-w-36">
                                            <span className="igr:block igr:text-foreground">{p.name}</span>
                                            {data.plan?.id === p.id ? <span className="igr:block igr:text-caption igr:font-normal igr:text-muted-foreground">{t('billing.compare.current')}</span> : null}
                                        </TH>
                                    ))}
                                </TR>
                            </THead>
                            <TBody>
                                <TR>
                                    <TD className="igr:text-muted-foreground">{t('billing.compare.price')}</TD>
                                    {plans.map((p) => (
                                        <TD key={p.id} className="igr:font-medium igr:tabular-nums">
                                            {plusTax(shown(p).month, shown(p).taxed)}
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
                                                        <Check aria-hidden className="igr:size-4 igr:text-success-icon" />
                                                        <span className="igr:sr-only">{t('billing.compare.included')}</span>
                                                    </>
                                                ) : (
                                                    <>
                                                        <span aria-hidden className="igr:text-muted-foreground/60">
                                                            —
                                                        </span>
                                                        <span className="igr:sr-only">{t('billing.compare.notIncluded')}</span>
                                                    </>
                                                )}
                                            </TD>
                                        ))}
                                    </TR>
                                ))}
                                {data.can_manage_billing ? (
                                    <TR>
                                        <TD />
                                        {plans.map((p) => (
                                            <TD key={p.id}>{button(p, false)}</TD>
                                        ))}
                                    </TR>
                                ) : null}
                            </TBody>
                        </Table>
                    </div>
                </Fold>
            </Card>
            {leaving && sub ? (
                <CancelSubscriptionDialog subscription={sub} planName={data.plans.find((p) => p.id === sub.plan_id)?.name ?? data.plan?.name ?? ''} canEndPlan initial="plan" onClose={() => setLeaving(false)} />
            ) : null}
        </section>
    );
}
