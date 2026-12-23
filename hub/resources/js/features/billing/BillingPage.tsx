import { Gauge } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ErrorState, PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { blockedByError } from '@/lib/staleQuery';
import { type BillingCycle, type BillingOverview, type PlanInfo, useBilling } from './api';
import { ComparePlans } from './ComparePlans';
import { BillingAlerts, InvoicesCard } from './Invoices';
import { canKeep, canSubscribe, returnWorthShowing, trialNotice } from './model';
import { PlanHero } from './PlanHero';
import { RequestPlanDialog } from './RequestPlanDialog';
import { ReturnCard } from './ReturnCard';
import { SubscriptionCard, useGatewayReturn } from './SubscriptionCard';
import { SubscribeDialog } from './SubscriptionDialogs';
import { UsageCard } from './UsageCard';

export function BillingPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useBilling(workspace.id);

    return (
        <div>
            <PageHeader
                title={t('billing.title')}
                description={t('billing.description')}
                actions={
                    <Button asChild variant="ghost" size="sm">
                        <Link to={`/w/${workspace.id}/consumo`}>
                            <Gauge />
                            {t('billing.consumption')}
                        </Link>
                    </Button>
                }
            />
            <StaleLine query={query} />
            {blockedByError(query) ? (
                <ErrorState error={query.error} onRetry={() => void query.refetch()} />
            ) : query.isPending ? (
                <div aria-busy className="igr:space-y-6">
                    <Skeleton className="igr:h-72 igr:rounded-xl" />
                    <Skeleton className="igr:h-40 igr:rounded-xl" />
                </div>
            ) : (
                <Overview data={query.data} />
            )}
        </div>
    );
}

interface Choice {
    plan: PlanInfo;
    cycle: BillingCycle;
}

function Overview({ data }: { data: BillingOverview }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const checking = useGatewayReturn();
    const [paying, setPaying] = useState<Choice | null>(null);
    const [requesting, setRequesting] = useState<Choice | null>(null);
    const plan = data.plan;
    const cycle = data.account.billing_cycle ?? 'monthly';
    // Quedarse con el plan de la prueba (0.84.0): en línea se paga; si no, se pide. Va en el aviso si lo hay y, si no, en el plan.
    const keep =
        plan !== null && canKeep(data) ? <Button onClick={() => (canSubscribe(data, plan) ? setPaying : setRequesting)({ plan, cycle })}>{t('billing.plan.keep')}</Button> : null;
    const inNotice = trialNotice(data);
    const back = data.return && returnWorthShowing(data.return) ? data.return : null;

    return (
        <div className="igr:space-y-6">
            <BillingAlerts data={data} keep={keep} />
            {checking ? <Callout tone="info">{t('billing.back.checking')}</Callout> : null}
            {/* 0.81.0: un administrador ve el plan y el consumo; el cambio de plan y las facturas son de quien paga. */}
            {data.can_manage_billing ? null : <Callout tone="neutral">{t('billing.readOnly')}</Callout>}

            <div className={cn('igr:grid igr:items-stretch igr:gap-6', back && 'igr:xl:grid-cols-2')}>
                <PlanHero data={data} keep={inNotice ? null : keep} />
                {back ? <ReturnCard data={back} locale={workspace.locale} /> : null}
            </div>
            <SubscriptionCard data={data} onSubscribe={(p, c) => setPaying({ plan: p, cycle: c })} />
            <UsageCard data={data} />
            {data.can_manage_billing ? <ComparePlans data={data} onSubscribe={(p, c) => setPaying({ plan: p, cycle: c })} onRequest={(p, c) => setRequesting({ plan: p, cycle: c })} /> : null}
            {data.invoices !== null ? <InvoicesCard invoices={data.invoices} /> : null}
            {paying ? (
                <SubscribeDialog
                    key={`${paying.plan.id}-${paying.cycle}`}
                    data={data}
                    plan={paying.plan}
                    cycle={paying.cycle}
                    onClose={() => setPaying(null)}
                    onRequest={
                        // Otro plan, o el mismo en la prueba, también se puede pedir sin pagarlo en línea.
                        paying.plan.id !== plan?.id || canKeep(data)
                            ? () => {
                                  setRequesting(paying);
                                  setPaying(null);
                              }
                            : undefined
                    }
                />
            ) : null}
            {requesting ? <RequestPlanDialog key={`${requesting.plan.id}-${requesting.cycle}`} plan={requesting.plan} cycle={requesting.cycle} keep={requesting.plan.id === plan?.id && canKeep(data)} onClose={() => setRequesting(null)} /> : null}
        </div>
    );
}
