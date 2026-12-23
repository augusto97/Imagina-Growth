import { CreditCard, RefreshCw } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Badge, type BadgeProps } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROWS, CardContent, CardHeading } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { GatewayName } from '@/features/billing/GatewayMark';
import { subscriptionLive, subscriptionView } from '@/features/billing/model';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatDate, formatDateTime, formatMoney } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { type PlatformPayment, type PlatformSubscription, monthlyRecurring, useCollections, useReviewPayment, useSubscriptionAction } from './collections';
import { moneyLine } from './summary';

const PAYMENT_TONE: Record<PlatformPayment['status'], BadgeProps['variant']> = { approved: 'success', pending: 'secondary', rejected: 'destructive', reversed: 'outline' };

/** Plataforma → Cobros (0.74.0): quién paga solo y cuándo le cobran, los pagos por revisar y los últimos en línea. */
export function CollectionsTab() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useCollections();
    const [stopping, setStopping] = useState<PlatformSubscription | null>(null);
    const act = useSubscriptionAction();
    const review = useReviewPayment();
    const phone = useMedia(PHONE_QUERY);
    const fail = (e: unknown) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined);

    if (blockedByError(query)) return <ErrorState error={query.error} onRetry={() => void query.refetch()} />;
    if (query.isPending) return <Skeleton className="igr:h-64" />;
    const data = query.data;
    const settings = (
        <Button asChild variant="outline" size="sm">
            <Link to="?pestana=ajustes&seccion=payments">{t('platform.collections.settings')}</Link>
        </Button>
    );
    if (data.gateways.length === 0 && data.subscriptions.length === 0 && data.payments.length === 0) {
        return <EmptyState icon={CreditCard} title={t('platform.collections.off')} description={t('platform.collections.offHelp')} action={settings} />;
    }
    const recurring = moneyLine(monthlyRecurring(data.subscriptions));
    const props = (s: PlatformSubscription): SubscriptionProps => ({
        s,
        locale: workspace.locale,
        syncing: act.isPending && act.variables.id === s.id && act.variables.action === 'sync',
        onSync: () => act.mutate({ id: s.id, action: 'sync' }, { onSuccess: () => toast.success(t('platform.collections.synced')), onError: fail }),
        onCancel: () => setStopping(s),
    });

    return (
        <div className="igr:space-y-4">
            <StaleLine query={query} />
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-3">
                <p className="igr:text-body">
                    <span className="igr:font-medium">{t('platform.collections.count', { count: data.subscriptions.filter((s) => subscriptionLive(s)).length })}</span>
                    {recurring ? <span className="igr:text-muted-foreground"> · {t('platform.collections.recurring', { total: recurring })}</span> : null}
                </p>
                {settings}
            </div>

            {data.review.length > 0 ? (
                <Card className="igr:border-warning-line">
                    <CardHeading title={t('platform.collections.review.title')} description={t('platform.collections.review.help')} />
                    <CardContent>
                        <ul className="igr:divide-y">
                            {data.review.map((p) => (
                                <li key={p.id} className="igr:flex igr:flex-wrap igr:items-center igr:gap-3 igr:py-3 igr:first:pt-0 igr:last:pb-0">
                                    <div className="igr:min-w-0 igr:flex-1 igr:basis-64 igr:text-body">
                                        <p className="igr:font-medium">
                                            {formatMoney(p.amount, p.currency, workspace.locale)} · {p.account ?? '—'}
                                            {p.invoice ? <span className="igr:font-normal igr:text-muted-foreground"> · {p.invoice}</span> : null}
                                        </p>
                                        <p className="igr:text-muted-foreground">{p.review ? t(`platform.collections.review.${p.review}`, { refunded: formatMoney(p.refunded ?? 0, p.currency, workspace.locale) }) : null}</p>
                                        <p className="igr:text-caption igr:break-all igr:text-muted-foreground">
                                            {t('platform.collections.reference', { provider: t(`billing.gateway.${p.provider}`), id: p.reference })}
                                        </p>
                                    </div>
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        loading={review.isPending && review.variables === p.id}
                                        onClick={() => review.mutate(p.id, { onSuccess: () => toast.success(t('platform.saved')), onError: fail })}
                                    >
                                        {t('platform.collections.review.done')}
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    </CardContent>
                </Card>
            ) : null}

            <Card className="igr:overflow-hidden">
                <CardHeading title={t('platform.collections.subscriptions')} description={t('platform.collections.subscriptionsHelp')} />
                {data.subscriptions.length === 0 ? (
                    <CardContent className="igr:text-support igr:text-muted-foreground">{t('platform.collections.none')}</CardContent>
                ) : phone ? (
                    <ul aria-label={t('platform.collections.subscriptions')} className={CARD_ROWS}>
                        {data.subscriptions.map((s) => (
                            <SubscriptionItem key={s.id} {...props(s)} />
                        ))}
                    </ul>
                ) : (
                    <Table aria-label={t('platform.collections.subscriptions')}>
                        <THead>
                            <TR>
                                <TH>{t('platform.accounts.account')}</TH>
                                <TH>{t('platform.accounts.plan')}</TH>
                                <TH className="igr:text-right">{t('platform.collections.amount')}</TH>
                                <TH>{t('billing.invoices.status')}</TH>
                                <TH>{t('platform.collections.next')}</TH>
                                <TH>
                                    <span className="igr:sr-only">{t('platform.accounts.actions')}</span>
                                </TH>
                            </TR>
                        </THead>
                        <TBody>
                            {data.subscriptions.map((s) => (
                                <SubscriptionRow key={s.id} {...props(s)} />
                            ))}
                        </TBody>
                    </Table>
                )}
            </Card>

            <Card className="igr:overflow-hidden">
                <CardHeading title={t('platform.collections.payments')} description={t('platform.collections.paymentsHelp')} />
                {data.payments.length === 0 ? (
                    <CardContent className="igr:text-support igr:text-muted-foreground">{t('platform.collections.noPayments')}</CardContent>
                ) : phone ? (
                    <ul aria-label={t('platform.collections.payments')} className={CARD_ROWS}>
                        {data.payments.map((p) => (
                            <li key={p.id} className="igr:flex igr:items-start igr:justify-between igr:gap-3 igr:px-4 igr:py-3 igr:text-support">
                                <div className="igr:min-w-0 igr:flex-1">
                                    <p className="igr:font-medium igr:break-words">{p.account ?? '—'}</p>
                                    <p className="igr:text-caption igr:text-muted-foreground">
                                        {[p.invoice, formatDateTime(p.paid_at ?? p.created_at, workspace.locale, workspace.timezone)].filter(Boolean).join(' · ')}
                                    </p>
                                    <div className="igr:text-caption igr:text-muted-foreground">
                                        <PaymentGateway payment={p} />
                                    </div>
                                </div>
                                <div className="igr:shrink-0 igr:space-y-1 igr:text-right">
                                    <PaymentAmount payment={p} locale={workspace.locale} />
                                    <PaymentStatus payment={p} />
                                </div>
                            </li>
                        ))}
                    </ul>
                ) : (
                    <Table aria-label={t('platform.collections.payments')}>
                        <THead>
                            <TR>
                                <TH>{t('platform.requests.date')}</TH>
                                <TH>{t('platform.accounts.account')}</TH>
                                <TH>{t('platform.collections.invoice')}</TH>
                                <TH className="igr:text-right">{t('billing.invoices.total')}</TH>
                                <TH>{t('platform.collections.with')}</TH>
                                <TH>{t('billing.invoices.status')}</TH>
                            </TR>
                        </THead>
                        <TBody>
                            {data.payments.map((p) => (
                                <TR key={p.id}>
                                    <TD className="igr:whitespace-nowrap">{formatDateTime(p.paid_at ?? p.created_at, workspace.locale, workspace.timezone)}</TD>
                                    <TD className="igr:font-medium">{p.account ?? '—'}</TD>
                                    <TD>{p.invoice ?? '—'}</TD>
                                    <TD className="igr:text-right">
                                        <PaymentAmount payment={p} locale={workspace.locale} />
                                    </TD>
                                    <TD>
                                        <PaymentGateway payment={p} />
                                    </TD>
                                    <TD>
                                        <PaymentStatus payment={p} />
                                    </TD>
                                </TR>
                            ))}
                        </TBody>
                    </Table>
                )}
            </Card>

            <ConfirmDialog
                open={stopping !== null}
                onOpenChange={(o) => (!o ? setStopping(null) : undefined)}
                title={t('platform.collections.cancelTitle', { account: stopping?.account ?? '' })}
                description={t('platform.collections.cancelBody', { provider: stopping ? t(`billing.gateway.${stopping.provider}`) : '' })}
                confirmLabel={t('platform.collections.cancelConfirm')}
                cancelLabel={t('billing.unsubscribe.keep')}
                tone="danger"
                loading={act.isPending && act.variables.action === 'cancel'}
                onConfirm={() =>
                    stopping &&
                    act.mutate(
                        { id: stopping.id, action: 'cancel' },
                        {
                            onSuccess: () => {
                                toast.success(t('platform.saved'));
                                setStopping(null);
                            },
                            onError: fail,
                        },
                    )
                }
            />
        </div>
    );
}

function PaymentAmount({ payment: p, locale }: { payment: PlatformPayment; locale: string }) {
    const { t } = useTranslation();
    return (
        <div className="igr:tabular-nums">
            {formatMoney(p.amount, p.currency, locale)}
            {p.refunded && p.status === 'approved' ? (
                <div className="igr:text-caption igr:text-muted-foreground">{t('platform.collections.refunded', { amount: formatMoney(p.refunded, p.currency, locale) })}</div>
            ) : null}
        </div>
    );
}

function PaymentGateway({ payment: p }: { payment: PlatformPayment }) {
    const { t } = useTranslation();
    return (
        <>
            <GatewayName provider={p.provider} name={t(`billing.gateway.${p.provider}`)} />
            {p.kind === 'charge' ? <span className="igr:text-muted-foreground"> · {t('platform.collections.auto')}</span> : null}
        </>
    );
}

function PaymentStatus({ payment: p }: { payment: PlatformPayment }) {
    const { t } = useTranslation();
    return (
        <span className="igr:inline-flex igr:flex-wrap igr:justify-end igr:gap-1.5">
            <Badge variant={PAYMENT_TONE[p.status]}>{t(`platform.collections.paymentStatus.${p.status}`)}</Badge>
            {p.test ? <Badge variant="warning">{t('billing.subscribe.test')}</Badge> : null}
        </span>
    );
}

interface SubscriptionProps {
    s: PlatformSubscription;
    locale: string;
    syncing: boolean;
    onSync: () => void;
    onCancel: () => void;
}

function SubscriptionPlan({ s }: Pick<SubscriptionProps, 's'>) {
    const { t } = useTranslation();
    return (
        <>
            {s.plan}
            {s.businesses > 1 ? <span className="igr:text-muted-foreground"> × {s.businesses}</span> : null}
            <div className="igr:text-caption igr:text-muted-foreground">
                <GatewayName provider={s.provider} name={t(`billing.gateway.${s.provider}`)} />
            </div>
        </>
    );
}

function SubscriptionAmount({ s, locale }: Pick<SubscriptionProps, 's' | 'locale'>) {
    const { t } = useTranslation();
    return (
        <div className="igr:tabular-nums">
            {formatMoney(s.amount, s.currency, locale)}
            <div className="igr:text-caption igr:text-muted-foreground">{t(`billing.subscribe.each_${s.cycle}`)}</div>
        </div>
    );
}

/** Cómo va: el estado, si es de prueba y, debajo, por qué no cobra o hasta cuándo. */
function SubscriptionStatus({ s, locale }: Pick<SubscriptionProps, 's' | 'locale'>) {
    const { t } = useTranslation();
    const live = subscriptionLive(s);
    const view = subscriptionView(s);
    const status = view === 'off' ? 'to_invoices' : view === 'offer' ? 'pending' : view;
    return (
        <>
            <Badge variant={view === 'failed' ? 'destructive' : view === 'retrying' || view === 'pending' ? 'warning' : live ? 'success' : 'outline'}>{t(`billing.auto.badge.${status}`)}</Badge>
            {s.test ? <Badge variant="warning" className="igr:ml-1.5">{t('billing.subscribe.test')}</Badge> : null}
            {s.stopping ? <div className="igr:mt-0.5 igr:text-caption igr:text-warning">{t('platform.collections.stopping')}</div> : null}
            {s.missing_since ? <div className="igr:mt-0.5 igr:text-caption igr:text-destructive">{t('platform.collections.missing', { date: formatDate(s.missing_since, locale) })}</div> : null}
            {s.failed_at && live && s.status === 'past_due' ? <div className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground">{t('platform.collections.failedAt', { date: formatDate(s.failed_at, locale) })}{s.failed_reason ? `: ${s.failed_reason}` : ''}</div> : null}
        </>
    );
}

function useNextCharge({ s, locale }: Pick<SubscriptionProps, 's' | 'locale'>): string {
    const { t } = useTranslation();
    if (subscriptionLive(s)) return formatDate(s.next_charge_at, locale);
    return s.status === 'cancelled' && s.ends_at ? t('platform.collections.paidUntil', { date: formatDate(s.ends_at, locale) }) : '—';
}

function SubscriptionActions({ s, syncing, onSync, onCancel }: Omit<SubscriptionProps, 'locale'>) {
    const { t } = useTranslation();
    return (
        <div className="igr:flex igr:gap-1.5 igr:md:justify-end">
            <Button size="sm" variant="outline" loading={syncing} onClick={onSync}>
                <RefreshCw />
                {t('platform.collections.sync')}
            </Button>
            {subscriptionLive(s) || s.status === 'pending' ? (
                <Button size="sm" variant="ghost" onClick={onCancel}>
                    {t('common.cancel')}
                </Button>
            ) : null}
        </div>
    );
}

function SubscriptionRow(props: SubscriptionProps) {
    const next = useNextCharge(props);
    return (
        <TR>
            <TD className="igr:font-medium">{props.s.account ?? '—'}</TD>
            <TD>
                <SubscriptionPlan s={props.s} />
            </TD>
            <TD className="igr:text-right">
                <SubscriptionAmount s={props.s} locale={props.locale} />
            </TD>
            <TD>
                <SubscriptionStatus s={props.s} locale={props.locale} />
            </TD>
            <TD className="igr:whitespace-nowrap">{next}</TD>
            <TD>
                <SubscriptionActions {...props} />
            </TD>
        </TR>
    );
}

/** Un cobro automático en el celular: quién y cuánto arriba, cómo va y cuándo cobra debajo, y sus dos acciones. */
function SubscriptionItem(props: SubscriptionProps) {
    const { t } = useTranslation();
    const next = useNextCharge(props);
    const { s, locale } = props;
    return (
        <li className="igr:space-y-2 igr:px-4 igr:py-3 igr:text-support">
            <div className="igr:flex igr:items-start igr:justify-between igr:gap-3">
                <div className="igr:min-w-0 igr:flex-1">
                    <p className="igr:font-medium igr:break-words">{s.account ?? '—'}</p>
                    <SubscriptionPlan s={s} />
                </div>
                <div className="igr:shrink-0 igr:text-right">
                    <SubscriptionAmount s={s} locale={locale} />
                </div>
            </div>
            <div>
                <SubscriptionStatus s={s} locale={locale} />
            </div>
            {next !== '—' ? (
                <p className="igr:text-caption igr:text-muted-foreground">
                    {subscriptionLive(s) ? `${t('platform.collections.next')}: ` : ''}
                    {next}
                </p>
            ) : null}
            <SubscriptionActions {...props} />
        </li>
    );
}
