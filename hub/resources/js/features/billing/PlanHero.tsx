import { Check, Clock, Lock } from 'lucide-react';
import { type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { HeroCard } from '@/components/ui/hero-card';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDate, formatMoney, formatNumber, formatPeriod } from '@/lib/format';
import { plusTax } from '@/lib/plusTax';
import type { BillingOverview } from './api';
import { LIMIT_ROWS, type LimitCell, annualPrice, asksToKeep, extraClientPrice, limitCell, nextPlan, planPrice, trialNotice } from './model';

/** Un tope del plan en palabras. */
export function useLimitText(): (c: LimitCell) => string {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (c) => {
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
                return formatNumber(c.value, workspace.locale);
        }
    };
}

const STATUS_TONE = { suspended: 'destructive', grace: 'warning', trial: 'secondary' } as const;

/**
 * El plan de ahora: la única superficie oscura de la pantalla (0.84.0, rediseno-v5 §2). Cuánto cuesta, hasta dónde llega y el siguiente
 * paso; lo que incluye, función por función, se abre con «Ver qué incluye» en vez de repetir la comparación de abajo.
 */
export function PlanHero({ data, keep }: { data: BillingOverview; keep: ReactNode }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const limitText = useLimitText();
    const [included, setIncluded] = useState(false);
    const plan = data.plan;
    const { billing_status: status, trial_ends_at: trialEnds, paid_until: paidUntil } = data.account;
    const price = plan ? planPrice(plan, workspace.currency) : null;
    const next = data.can_manage_billing ? nextPlan(data) : null;
    const gained = next ? data.modules.filter((m) => !m.enabled && next.modules.includes(m.key)) : [];
    const extra = plan ? extraClientPrice(plan, workspace.currency) : null;
    const money = (amount: string | number, currency: string) => formatMoney(amount, currency, workspace.locale);
    const asked = data.pending_request;
    // Sin plan no hay precio que mostrar: «$0» se leía como un plan gratis (0.98.0).
    const costs = price !== null && data.no_plan !== true;

    return (
        <HeroCard
            tone="ink"
            asideWhenRoom
            className="igr:h-full"
            eyebrow={
                <span className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                    {t('billing.plan.current')}
                    {status === 'active' ? null : (
                        <Badge variant={STATUS_TONE[status]}>
                            {/* Con el aviso de arriba, la fecha ya está dicha. */}
                            {status === 'trial' && trialEnds && !trialNotice(data) ? t('billing.plan.trialUntil', { date: formatDate(trialEnds, workspace.locale, workspace.timezone) }) : t(`billing.status.${status}`)}
                        </Badge>
                    )}
                </span>
            }
            title={plan && data.no_plan !== true ? plan.name : t('billing.plan.none')}
            value={
                costs ? (
                    <>
                        {money(price.amount, price.currency)} <span className="igr:text-body igr:font-normal igr:tracking-normal igr:text-muted-foreground">{t(plan?.plus_tax && Number(price.amount) > 0 ? 'billing.plan.perMonthTax' : 'billing.plan.perMonth')}</span>
                    </>
                ) : undefined
            }
            description={
                plan && data.no_plan === true ? (
                    t('billing.plan.defaultHelp')
                ) : plan && price ? (
                    <>
                        <Line>{plan.included > 0 ? t(`billing.plan.included_${plan.metric}`, { count: plan.included, n: formatNumber(plan.included, workspace.locale) }) : t(`billing.plan.unlimited_${plan.metric}`)}</Line>
                        {extra ? <Line>{t('billing.plan.extraClient', { count: plan.clients_included ?? 0, price: plusTax(money(extra.amount, extra.currency), plan.plus_tax, extra.amount) })}</Line> : null}
                        {data.account.billing_cycle === 'annual' ? (
                            <Line>{t('billing.annual.pays', { pct: data.annual_discount_pct ?? 0, total: plusTax(money(annualPrice(price.amount, data.annual_discount_pct ?? 0).year, price.currency), plan.plus_tax, price.amount) })}</Line>
                        ) : null}
                        {paidUntil ? <Line>{t('billing.annual.paidUntil', { month: formatPeriod(paidUntil, workspace.locale) })}</Line> : null}
                    </>
                ) : (
                    t('billing.plan.noneHelp')
                )
            }
            actions={
                <>
                    {keep}
                    {next ? (
                        <Button asChild variant={keep ? 'outline' : 'default'}>
                            <a href="#planes">{t('billing.page.upgrade')}</a>
                        </Button>
                    ) : null}
                    {data.modules.length > 0 ? (
                        <Button variant={keep || next ? 'ghost' : 'outline'} onClick={() => setIncluded(true)}>
                            {t('billing.page.included')}
                        </Button>
                    ) : null}
                </>
            }
        >
            {plan ? (
                <dl className="igr:mt-1 igr:grid igr:grid-cols-2 igr:gap-x-6 igr:gap-y-3 igr:border-t igr:pt-4 igr:@2xl:grid-cols-4">
                    {LIMIT_ROWS.map((row) => (
                        <div key={row} className="igr:min-w-0">
                            <dt className="igr:text-caption igr:text-muted-foreground">{t(`billing.limit.${row}`)}</dt>
                            <dd className="igr:mt-0.5 igr:text-body igr:font-semibold igr:tabular-nums">{limitText(limitCell(row, plan.limits[row]))}</dd>
                        </div>
                    ))}
                </dl>
            ) : null}
            {next && gained.length > 0 ? (
                <p className="igr:mt-4 igr:text-support igr:text-muted-foreground">
                    <span className="igr:font-medium igr:text-foreground">{t('billing.page.nextTitle', { plan: next.name })}</span> {gained.slice(0, 3).map((m) => t(`billing.module.${m.key}`)).join(', ')}
                </p>
            ) : null}
            {asked ? (
                <p className="igr:mt-4 igr:flex igr:items-start igr:gap-2 igr:text-support">
                    <Clock aria-hidden className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" />
                    {t(asksToKeep(data) ? 'billing.compare.pendingKeep' : 'billing.compare.pending', { plan: [...data.plans, ...(plan ? [plan] : [])].find((p) => p.id === asked.to_plan)?.name ?? asked.to_plan })}
                </p>
            ) : null}
            <IncludedDialog data={data} open={included} onOpenChange={setIncluded} />
        </HeroCard>
    );
}

function Line({ children }: { children: ReactNode }) {
    return <span className="igr:block">{children}</span>;
}

/** Lo que trae el plan y lo que no, función por función. */
function IncludedDialog({ data, open, onOpenChange }: { data: BillingOverview; open: boolean; onOpenChange: (open: boolean) => void }) {
    const { t } = useTranslation();
    const on = data.modules.filter((m) => m.enabled);
    const off = data.modules.filter((m) => !m.enabled);
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('billing.page.includedTitle')}</DialogTitle>
                    <DialogDescription>{data.plan ? t('billing.page.includedHelp', { plan: data.plan.name }) : t('billing.plan.noneHelp')}</DialogDescription>
                </DialogHeader>
                <div className="igr:grid igr:gap-5 igr:sm:grid-cols-2">
                    {[
                        { label: t('billing.compare.included'), rows: on, icon: <Check aria-hidden className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-success-icon" /> },
                        { label: t('billing.compare.notIncluded'), rows: off, icon: <Lock aria-hidden className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" /> },
                    ].map((group) =>
                        group.rows.length > 0 ? (
                            <div key={group.label}>
                                <p className="igr:text-support igr:font-semibold">{group.label}</p>
                                <ul aria-label={group.label} className="igr:mt-2 igr:space-y-2 igr:text-support">
                                    {group.rows.map((m) => (
                                        <li key={m.key} className="igr:flex igr:items-start igr:gap-2">
                                            {group.icon}
                                            <span className={m.enabled ? undefined : 'igr:text-muted-foreground'}>
                                                {t(`billing.module.${m.key}`)}
                                                {m.enabled && !m.in_plan ? <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('billing.modules.forced')}</span> : null}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        ) : null,
                    )}
                </div>
            </DialogContent>
        </Dialog>
    );
}
