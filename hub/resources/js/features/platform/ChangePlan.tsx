import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Select } from '@/components/ui/input';
import type { BillingCycle } from '@/features/billing/api';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatDate, formatMoney, formatPeriod } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type PlatformAccount, type PlatformPlan, useAssignPlan } from './api';

const CYCLES: readonly BillingCycle[] = ['monthly', 'annual'];

/** El plan y la forma de pago en palabras: «Pro · Mes a mes». */
export function usePlanText(plans: readonly PlatformPlan[]) {
    const { t } = useTranslation();
    const none = (id: string | null) => id === null || plans.find((p) => p.id === id)?.no_plan === true;
    const name = (id: string | null) => (none(id) ? t('platform.accounts.noPlanShort') : (plans.find((p) => p.id === id)?.name ?? id ?? ''));
    return { name, full: (a: PlatformAccount) => (none(a.plan_id) ? name(null) : `${name(a.plan_id)} · ${t(`platform.accounts.cycle_${a.billing_cycle}`)}`) };
}

/** Lo que hay que saber del pago: cobro automático (o que falló) y hasta cuándo está pagado el año. */
export function PlanPaymentNote({ account: a }: { account: PlatformAccount }) {
    const { t } = useTranslation();
    const { locale } = useWorkspace().workspace;
    const failed = a.subscription?.status === 'past_due';
    return (
        <>
            {a.subscription ? (
                <p className={failed ? 'igr:text-destructive' : 'igr:text-muted-foreground'}>
                    {t(failed ? 'platform.accounts.autoFailed' : 'platform.accounts.auto', {
                        provider: t(`billing.gateway.${a.subscription.provider}`),
                        amount: formatMoney(a.subscription.amount, a.subscription.currency, locale),
                        date: formatDate(a.subscription.next_charge_at, locale),
                    })}
                </p>
            ) : null}
            {a.paid_until ? <p className="igr:text-muted-foreground">{t('platform.accounts.paidUntil', { month: formatPeriod(a.paid_until, locale) })}</p> : null}
        </>
    );
}

/**
 * Cambiar el plan de un cliente (0.84.0): se elige y se confirma. Antes eran dos desplegables en cada fila de la lista, que se movían
 * con la rueda del mouse o un toque sin querer y le cambiaban el plan a un cliente en el acto.
 */
export function ChangePlanDialog({ account, plans, onClose }: { account: PlatformAccount; plans: readonly PlatformPlan[]; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const assign = useAssignPlan();
    const saved = plans.find((p) => p.id === account.plan_id)?.no_plan === true ? '' : (account.plan_id ?? '');
    const [plan, setPlan] = useState(saved);
    const [cycle, setCycle] = useState<BillingCycle>(account.billing_cycle);
    const changed = plan !== saved || (plan !== '' && cycle !== account.billing_cycle);
    const auto = account.subscription ?? null;
    const save = () =>
        assign.mutate(
            { account: account.id, plan_id: plan === '' ? null : plan, ...(plan === '' ? {} : { billing_cycle: cycle }) },
            {
                onSuccess: () => {
                    toast.success(t('platform.saved'));
                    onClose();
                },
                onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
            },
        );
    return (
        <Dialog open onOpenChange={(o) => (!o ? onClose() : undefined)}>
            <DialogContent className="igr:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t('platform.accounts.planOf', { account: account.name })}</DialogTitle>
                </DialogHeader>
                <div className="igr:space-y-4">
                    <Field label={t('platform.accounts.plan')} hint={plan === '' ? t('platform.accounts.noPlanHelp') : undefined}>
                        {(field) => (
                            <Select {...field} value={plan} onChange={(e) => setPlan(e.target.value)}>
                                <option value="">{t('platform.accounts.noPlanShort')}</option>
                                {plans
                                    .filter((p) => p.no_plan !== true && (!p.archived || p.id === account.plan_id))
                                    .map((p) => (
                                        <option key={p.id} value={p.id}>
                                            {p.public ? p.name : `${p.name} (${t('platform.accounts.internal')})`}
                                        </option>
                                    ))}
                            </Select>
                        )}
                    </Field>
                    {plan !== '' ? (
                        <Field label={t('platform.accounts.cycle')}>
                            {(field) => (
                                <Select {...field} value={cycle} onChange={(e) => setCycle(e.target.value as BillingCycle)}>
                                    {CYCLES.map((c) => (
                                        <option key={c} value={c}>
                                            {t(`platform.accounts.cycle_${c}`)}
                                        </option>
                                    ))}
                                </Select>
                            )}
                        </Field>
                    ) : null}
                    {auto ? (
                        <Callout tone="warning" title={t('platform.accounts.autoChangeTitle')}>
                            {t('platform.accounts.autoChange', {
                                provider: t(`billing.gateway.${auto.provider}`),
                                amount: formatMoney(auto.amount, auto.currency, workspace.locale),
                            })}
                        </Callout>
                    ) : null}
                </div>
                <DialogFooter>
                    <Button variant="ghost" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button onClick={save} loading={assign.isPending} disabled={!changed}>
                        {t('platform.accounts.changePlan')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
