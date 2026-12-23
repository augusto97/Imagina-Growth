import { ShieldCheck } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ChoiceCard } from '@/components/ui/choice-card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatDate, formatMoney } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { type BillingCycle, type BillingOverview, type CancelMode, type GatewayKey, type PlanInfo, type Subscription, type SubscriptionOption, useCancelSubscription, useStartSubscription, useSubscriptionQuote } from './api';
import { GatewayMark, GatewayName } from './GatewayMark';
import { quoteFacts } from './model';

/**
 * Pagar un plan con cobro automático (0.74.0, modulos.md M21): con qué se paga, cuánto, cuándo se cobra y qué pasa con lo
 * que ya pagó. Los valores los calcula el hub (`QuoteSubscription`) y el pago se autoriza en la página de la pasarela.
 */
export function SubscribeDialog({ data, plan, cycle, onClose, onRequest }: { data: BillingOverview; plan: PlanInfo; cycle: BillingCycle; onClose: () => void; onRequest?: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const locale = workspace.locale;
    const quote = useSubscriptionQuote(workspace.id, plan.id, cycle);
    const start = useStartSubscription(workspace.id);
    const [picked, setPicked] = useState<GatewayKey | null>(null);
    const [email, setEmail] = useState('');
    const [leaving, setLeaving] = useState(false);
    const options = quote.data?.options ?? [];
    const option = options.find((o) => o.provider === picked) ?? options[0];
    const changes = data.plan?.id !== plan.id;
    const emailError = isApiError(start.error) ? start.error.fieldErrors.payer_email : undefined;
    const needsEmail = option?.provider === 'mercadopago';

    const submit = () => {
        if (!option) return;
        start.mutate(
            { plan_id: plan.id, cycle: option.cycle, provider: option.provider, amount: option.amount, ...(needsEmail ? { payer_email: email.trim() } : {}) },
            {
                onSuccess: (r) => {
                    setLeaving(true);
                    window.location.assign(r.url);
                },
                onError: (e) => {
                    if (isApiError(e) && e.fieldErrors.payer_email) return;
                    toast.error(t('billing.subscribe.failed'), isApiError(e) ? e.message : undefined);
                    if (isApiError(e) && e.status === 409) void quote.refetch();
                },
            },
        );
    };

    return (
        <Dialog open onOpenChange={(open) => (!open ? onClose() : undefined)}>
            <DialogContent className="igr:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t(changes ? 'billing.subscribe.changeTitle' : 'billing.subscribe.title', { plan: plan.name })}</DialogTitle>
                    <DialogDescription>{t('billing.subscribe.intro')}</DialogDescription>
                </DialogHeader>
                {blockedByError(quote) ? (
                    <ErrorState error={quote.error} onRetry={() => void quote.refetch()} />
                ) : quote.isPending ? (
                    <div aria-busy className="igr:space-y-3">
                        <Skeleton className="igr:h-16" />
                        <Skeleton className="igr:h-28" />
                    </div>
                ) : option === undefined ? (
                    <Callout tone="info">{t('billing.subscribe.unavailable')}</Callout>
                ) : (
                    <form
                        id="suscribirse"
                        noValidate
                        className="igr:space-y-4"
                        onSubmit={(e) => {
                            e.preventDefault();
                            submit();
                        }}
                    >
                        {options.length > 1 ? (
                            <fieldset className="igr:space-y-2">
                                <legend className="igr:mb-2 igr:text-support igr:font-medium">{t('billing.subscribe.how')}</legend>
                                <div className="igr:grid igr:gap-2 igr:sm:grid-cols-2">
                                    {options.map((o) => (
                                        <ChoiceCard
                                            key={o.provider}
                                            name="pasarela"
                                            value={o.provider}
                                            size="sm"
                                            checked={o.provider === option.provider}
                                            onChange={() => setPicked(o.provider)}
                                            leading={<GatewayMark provider={o.provider} size="sm" />}
                                            title={o.label}
                                            description={t(`billing.subscribe.with.${o.provider}`)}
                                            badge={o.test ? <Badge variant="warning">{t('billing.subscribe.test')}</Badge> : undefined}
                                        />
                                    ))}
                                </div>
                            </fieldset>
                        ) : null}
                        <QuoteSummary option={option} changes={changes} current={data.plan?.name ?? null} locale={locale} timezone={workspace.timezone} currency={workspace.currency} single={options.length === 1} />
                        {needsEmail ? (
                            <div className="igr:space-y-1.5">
                                <Label htmlFor="payer-email">{t('billing.subscribe.email')}</Label>
                                <Input
                                    id="payer-email"
                                    type="email"
                                    autoComplete="email"
                                    value={email}
                                    aria-invalid={emailError ? true : undefined}
                                    aria-describedby="payer-email-help"
                                    onChange={(e) => {
                                        setEmail(e.target.value);
                                        if (start.isError) start.reset();
                                    }}
                                />
                                <p id="payer-email-help" className="igr:text-caption igr:text-muted-foreground">
                                    {t('billing.subscribe.emailHelp')}
                                </p>
                                <FieldError message={emailError} />
                            </div>
                        ) : null}
                        <p className="igr:flex igr:items-start igr:gap-2 igr:text-caption igr:text-muted-foreground">
                            <ShieldCheck aria-hidden className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-success-icon" />
                            {t('billing.subscribe.safe', { provider: option.label })}
                        </p>
                    </form>
                )}
                <DialogFooter>
                    {onRequest ? (
                        <Button type="button" variant="link" className="igr:mr-auto igr:px-0 igr:max-sm:w-full igr:max-sm:justify-start" onClick={onRequest}>
                            {t('billing.subscribe.request')}
                        </Button>
                    ) : null}
                    <Button type="button" variant="outline" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    {option ? (
                        <Button type="submit" form="suscribirse" loading={start.isPending || leaving} disabled={needsEmail && email.trim() === ''}>
                            {t('billing.subscribe.continue', { provider: option.label })}
                        </Button>
                    ) : null}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function QuoteSummary({ option, changes, current, locale, timezone, currency, single }: { option: SubscriptionOption; changes: boolean; current: string | null; locale: string; timezone: string; currency: string; single: boolean }) {
    const { t } = useTranslation();
    const money = (v: string | number) => formatMoney(v, option.currency, locale);
    const date = (iso: string | null) => formatDate(iso, locale, timezone);
    const several = option.lines.length > 1 || (option.lines[0]?.quantity ?? 1) > 1;

    return (
        <div className="igr:rounded-xl igr:border igr:bg-muted/40 igr:p-4">
            <p className="igr:flex igr:flex-wrap igr:items-baseline igr:gap-x-2">
                <span className="igr:text-figure igr:font-semibold igr:tabular-nums">{money(option.amount)}</span>
                <span className="igr:text-support igr:text-muted-foreground">{t(`billing.subscribe.each_${option.cycle}`)}</span>
                {single ? (
                    <span className="igr:ml-auto igr:flex igr:items-center igr:gap-1.5 igr:text-support igr:font-medium">
                        <GatewayName provider={option.provider} name={option.label} />
                        {option.test ? <Badge variant="warning">{t('billing.subscribe.test')}</Badge> : null}
                    </span>
                ) : null}
            </p>
            {several ? (
                <ul className="igr:mt-2 igr:space-y-0.5 igr:text-caption igr:text-muted-foreground">
                    {option.lines.map((l) => (
                        <li key={l.concept} className="igr:flex igr:justify-between igr:gap-3">
                            <span>{l.quantity > 1 ? t('billing.subscribe.line', { concept: l.concept, count: l.quantity }) : l.concept}</span>
                            <span className="igr:tabular-nums">{money(Number(l.unit_price) * l.quantity)}</span>
                        </li>
                    ))}
                </ul>
            ) : null}
            <ul className="igr:mt-3 igr:list-disc igr:space-y-1 igr:border-t igr:pt-3 igr:pl-4 igr:text-support">
                {quoteFacts(option, changes, currency).map((fact) => (
                    <li key={fact}>
                        {fact === 'charge_later'
                            ? t(`billing.subscribe.fact.charge_later_${option.paid_by ?? 'invoice'}`, { date: date(option.start_at) })
                            : t(`billing.subscribe.fact.${fact}`, {
                                  plan: option.plan,
                                  provider: option.label,
                                  current: current ?? '',
                                  date: date(option.apply_at),
                                  amount: option.adjustment !== null ? money(option.adjustment) : '',
                              })}
                    </li>
                ))}
            </ul>
        </div>
    );
}

/** Cancelar el cobro automático: seguir con el plan pagando cada factura, o dejar el plan cuando termine lo pagado. */
export function CancelSubscriptionDialog({ subscription, planName, canEndPlan, initial = 'invoices', onClose }: { subscription: Subscription; planName: string; canEndPlan: boolean; initial?: CancelMode; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const cancel = useCancelSubscription(workspace.id);
    const [mode, setMode] = useState<CancelMode>(canEndPlan ? initial : 'invoices');
    const until = subscription.status === 'active' ? subscription.next_charge_at : null;
    const date = formatDate(until, workspace.locale, workspace.timezone);

    return (
        <ConfirmDialog
            open
            onOpenChange={(o) => (!o ? onClose() : undefined)}
            title={t('billing.unsubscribe.title')}
            description={t(until ? 'billing.unsubscribe.body' : 'billing.unsubscribe.bodyNow', { provider: t(`billing.gateway.${subscription.provider}`), date })}
            confirmLabel={t(mode === 'plan' ? 'billing.unsubscribe.confirmPlan' : 'billing.unsubscribe.confirm')}
            cancelLabel={t('billing.unsubscribe.keep')}
            tone="danger"
            loading={cancel.isPending}
            onConfirm={() =>
                cancel.mutate(mode, {
                    onSuccess: () => {
                        toast.success(t('billing.unsubscribe.done'));
                        onClose();
                    },
                    onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
                })
            }
        >
            {canEndPlan ? (
                <fieldset className="igr:space-y-2">
                    <legend className="igr:sr-only">{t('billing.unsubscribe.title')}</legend>
                    {(['invoices', 'plan'] as const).map((m) => (
                        <ChoiceCard
                            key={m}
                            name="cancelar"
                            value={m}
                            size="sm"
                            checked={mode === m}
                            onChange={() => setMode(m)}
                            title={t(`billing.unsubscribe.${m}.title`, { plan: planName })}
                            description={t(until ? `billing.unsubscribe.${m}.body` : `billing.unsubscribe.${m}.bodyNow`, { plan: planName, date })}
                        />
                    ))}
                </fieldset>
            ) : null}
        </ConfirmDialog>
    );
}
