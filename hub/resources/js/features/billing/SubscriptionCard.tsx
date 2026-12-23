import { CreditCard } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { Badge, type BadgeProps } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { IconTile } from '@/components/ui/icon-tile';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatDate, formatMoney } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type BillingCycle, type BillingOverview, type PlanInfo, useCancelSubscription, useRefreshSubscription } from './api';
import { GatewayMark } from './GatewayMark';
import { type SubscriptionView, awaitingGateway, canSubscribe, subscriptionLive, subscriptionView } from './model';
import { CancelSubscriptionDialog } from './SubscriptionDialogs';

const TONE: Record<SubscriptionView, BadgeProps['variant'] | null> = {
    offer: null,
    off: null,
    pending: 'warning',
    scheduled: 'success',
    active: 'success',
    retrying: 'warning',
    failed: 'destructive',
    ending_plan: 'secondary',
    to_invoices: 'secondary',
};

/**
 * El cobro automático del plan (0.74.0): qué cobra, cuándo y con qué, qué pasó con el último cobro, y activarlo, cambiar el
 * medio de pago o cancelarlo. No aparece si la plataforma no tiene un medio de pago en línea y tampoco hubo uno.
 */
export function SubscriptionCard({ data, onSubscribe }: { data: BillingOverview; onSubscribe: (plan: PlanInfo, cycle: BillingCycle) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const discard = useCancelSubscription(workspace.id);
    const [cancelling, setCancelling] = useState(false);
    const s = data.subscription ?? null;
    const view = subscriptionView(s);
    const offer = canSubscribe(data, data.plan);
    if (s === null ? !offer : !data.can_manage_billing) return null;

    const plans = data.plan && !data.plans.some((p) => p.id === data.plan?.id) ? [data.plan, ...data.plans] : data.plans;
    const plan = s && view !== 'off' && view !== 'offer' ? (plans.find((p) => p.id === s.plan_id) ?? data.plan) : data.plan;
    const cycle: BillingCycle = s && s.status !== 'cancelled' && s.status !== 'expired' ? s.cycle : (data.account.billing_cycle ?? 'monthly');
    const date = (iso: string | null | undefined) => formatDate(iso, workspace.locale, workspace.timezone);
    const vars = {
        plan: plan?.name ?? '',
        provider: s ? t(`billing.gateway.${s.provider}`) : '',
        amount: s ? formatMoney(s.amount, s.currency, workspace.locale) : '',
        next: date(s?.next_charge_at),
        start: date(s?.start_at),
        apply: date(s?.apply_at),
        end: date(s?.ends_at),
        failed: date(s?.failed_at),
        cancelled: date(s?.cancelled_at),
    };
    // El plan nuevo todavía no rige (bajó de plan): se dice desde cuándo.
    const later = subscriptionLive(s) && s.apply_at !== null && new Date(s.apply_at) > new Date() && data.plan?.id !== s.plan_id;
    const again = view === 'off' || view === 'ending_plan' || view === 'to_invoices';
    const pay = plan !== null && offer ? () => onSubscribe(plan, cycle) : null;

    return (
        <Card>
            <CardContent className="igr:flex igr:flex-wrap igr:items-start igr:gap-4 igr:pt-4 igr:sm:pt-5">
                {/* Con qué se paga, por su logo; el estado lo dice la insignia. */}
                {s && TONE[view] ? <GatewayMark provider={s.provider} /> : <IconTile icon={CreditCard} tone="slate" />}
                <div className="igr:min-w-0 igr:flex-1 igr:basis-64">
                    <h2 className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:text-body igr:font-semibold">
                        {t('billing.auto.title')}
                        {TONE[view] ? <Badge variant={TONE[view]}>{t(`billing.auto.badge.${view}`)}</Badge> : null}
                        {s?.test && TONE[view] ? <Badge variant="warning">{t('billing.subscribe.test')}</Badge> : null}
                    </h2>
                    <p className="igr:mt-1 igr:text-support igr:text-muted-foreground">{t(`billing.auto.${view}`, vars)}</p>
                    {s?.failed_reason && (view === 'failed' || view === 'retrying') ? <p className="igr:mt-1 igr:text-support igr:text-muted-foreground">{t('billing.auto.reason', { reason: s.failed_reason })}</p> : null}
                    {subscriptionLive(s) ? <p className="igr:mt-1 igr:text-support igr:font-medium igr:tabular-nums">{t(`billing.auto.amount_${s.cycle}`, vars)}</p> : null}
                    {later ? <p className="igr:mt-1 igr:text-support igr:text-muted-foreground">{t('billing.auto.later', { ...vars, current: data.plan?.name ?? '' })}</p> : null}
                </div>
                <div className="igr:flex igr:flex-wrap igr:gap-2">
                    {pay && (view === 'offer' || view === 'pending' || again) ? (
                        <Button size="sm" onClick={pay}>
                            {t(view === 'pending' ? 'billing.auto.resume' : again ? 'billing.auto.activateAgain' : 'billing.auto.activate')}
                        </Button>
                    ) : null}
                    {pay && subscriptionLive(s) ? (
                        <Button size="sm" variant={view === 'failed' ? 'default' : 'outline'} onClick={pay}>
                            {t('billing.auto.changeMethod')}
                        </Button>
                    ) : null}
                    {subscriptionLive(s) ? (
                        <Button size="sm" variant="ghost" onClick={() => setCancelling(true)}>
                            {t('billing.auto.cancel')}
                        </Button>
                    ) : null}
                    {view === 'pending' ? (
                        <Button
                            size="sm"
                            variant="ghost"
                            loading={discard.isPending}
                            onClick={() => discard.mutate('invoices', { onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined) })}
                        >
                            {t('billing.auto.discard')}
                        </Button>
                    ) : null}
                </div>
            </CardContent>
            {cancelling && s ? <CancelSubscriptionDialog subscription={s} planName={plan?.name ?? s.plan_id} canEndPlan={data.can_end_plan === true} onClose={() => setCancelling(false)} /> : null}
        </Card>
    );
}

const RETURN_TRIES = 8;

/**
 * Al volver de Mercado Pago o PayPal (`?suscripcion=bsub_…`): consulta la pasarela hasta que confirme (unos 40 segundos) y
 * limpia la dirección. El aviso de la pasarela llega aparte, así que si no alcanza se dice y la pantalla se puede dejar.
 */
export function useGatewayReturn(): boolean {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [params, setParams] = useSearchParams();
    const refresh = useRefreshSubscription(workspace.id);
    const { mutateAsync } = refresh;
    const id = params.get('suscripcion');
    const cancelled = params.get('cancelado') === '1';
    const handled = useRef<string | null>(null);
    // La página se abre de nuevo al volver de la pasarela: empieza consultando.
    const [checking, setChecking] = useState(() => id !== null && !cancelled);

    useEffect(() => {
        if (id === null || handled.current === id) return;
        handled.current = id;
        const next = new URLSearchParams(params);
        next.delete('suscripcion');
        next.delete('cancelado');
        setParams(next, { replace: true });
        if (cancelled) {
            toast.info(t('billing.back.cancelled'));
            return;
        }
        void (async () => {
            for (let i = 0; i < RETURN_TRIES; i++) {
                if (i > 0) await new Promise((r) => setTimeout(r, 5_500));
                try {
                    const { subscription } = await mutateAsync();
                    if (!awaitingGateway(subscription, id)) {
                        if (subscriptionLive(subscription)) toast.success(t('billing.back.active'));
                        setChecking(false);
                        return;
                    }
                } catch {
                    // Sin conexión un momento: el próximo intento lo resuelve.
                }
            }
            toast.info(t('billing.back.waiting'));
            setChecking(false);
        })();
    }, [id, cancelled, params, setParams, mutateAsync, t]);

    return checking;
}
