import { CreditCard, RefreshCw } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge, type BadgeProps } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { subscriptionLive, subscriptionView } from '@/features/billing/model';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatDate, formatDateTime, formatMoney } from '@/lib/format';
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
    const fail = (e: unknown) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined);

    if (query.isError) return <ErrorState error={query.error} onRetry={() => void query.refetch()} />;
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

    return (
        <div className="igr:space-y-4">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-3">
                <p className="igr:text-sm">
                    <span className="igr:font-medium">{t('platform.collections.count', { count: data.subscriptions.filter((s) => subscriptionLive(s)).length })}</span>
                    {recurring ? <span className="igr:text-muted-foreground"> · {t('platform.collections.recurring', { total: recurring })}</span> : null}
                </p>
                {settings}
            </div>

            {data.review.length > 0 ? (
                <Card className="igr:border-warning/50">
                    <CardHeader>
                        <CardTitle>{t('platform.collections.review.title')}</CardTitle>
                        <CardDescription>{t('platform.collections.review.help')}</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <ul className="igr:divide-y">
                            {data.review.map((p) => (
                                <li key={p.id} className="igr:flex igr:flex-wrap igr:items-center igr:gap-3 igr:py-3 igr:first:pt-0 igr:last:pb-0">
                                    <div className="igr:min-w-0 igr:flex-1 igr:basis-64 igr:text-sm">
                                        <p className="igr:font-medium">
                                            {formatMoney(p.amount, p.currency, workspace.locale)} · {p.account ?? '—'}
                                            {p.invoice ? <span className="igr:font-normal igr:text-muted-foreground"> · {p.invoice}</span> : null}
                                        </p>
                                        <p className="igr:text-muted-foreground">{p.review ? t(`platform.collections.review.${p.review}`, { refunded: formatMoney(p.refunded ?? 0, p.currency, workspace.locale) }) : null}</p>
                                        <p className="igr:text-xs igr:break-all igr:text-muted-foreground">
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

            <Card>
                <CardHeader>
                    <CardTitle>{t('platform.collections.subscriptions')}</CardTitle>
                    <CardDescription>{t('platform.collections.subscriptionsHelp')}</CardDescription>
                </CardHeader>
                <CardContent className="igr:overflow-x-auto">
                    {data.subscriptions.length === 0 ? (
                        <p className="igr:text-sm igr:text-muted-foreground">{t('platform.collections.none')}</p>
                    ) : (
                        <Table>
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
                                    <SubscriptionRow
                                        key={s.id}
                                        s={s}
                                        locale={workspace.locale}
                                        syncing={act.isPending && act.variables.id === s.id && act.variables.action === 'sync'}
                                        onSync={() => act.mutate({ id: s.id, action: 'sync' }, { onSuccess: () => toast.success(t('platform.collections.synced')), onError: fail })}
                                        onCancel={() => setStopping(s)}
                                    />
                                ))}
                            </TBody>
                        </Table>
                    )}
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>{t('platform.collections.payments')}</CardTitle>
                    <CardDescription>{t('platform.collections.paymentsHelp')}</CardDescription>
                </CardHeader>
                <CardContent className="igr:overflow-x-auto">
                    {data.payments.length === 0 ? (
                        <p className="igr:text-sm igr:text-muted-foreground">{t('platform.collections.noPayments')}</p>
                    ) : (
                        <Table>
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
                                        <TD className="igr:text-right igr:tabular-nums">
                                            {formatMoney(p.amount, p.currency, workspace.locale)}
                                            {p.refunded && p.status === 'approved' ? (
                                                <div className="igr:text-xs igr:text-muted-foreground">{t('platform.collections.refunded', { amount: formatMoney(p.refunded, p.currency, workspace.locale) })}</div>
                                            ) : null}
                                        </TD>
                                        <TD>
                                            {t(`billing.gateway.${p.provider}`)}
                                            {p.kind === 'charge' ? <span className="igr:text-muted-foreground"> · {t('platform.collections.auto')}</span> : null}
                                        </TD>
                                        <TD>
                                            <Badge variant={PAYMENT_TONE[p.status]}>{t(`platform.collections.paymentStatus.${p.status}`)}</Badge>
                                            {p.test ? <Badge variant="warning" className="igr:ml-1.5">{t('billing.subscribe.test')}</Badge> : null}
                                        </TD>
                                    </TR>
                                ))}
                            </TBody>
                        </Table>
                    )}
                </CardContent>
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

function SubscriptionRow({ s, locale, syncing, onSync, onCancel }: { s: PlatformSubscription; locale: string; syncing: boolean; onSync: () => void; onCancel: () => void }) {
    const { t } = useTranslation();
    const live = subscriptionLive(s);
    const view = subscriptionView(s);
    const status = view === 'off' ? 'to_invoices' : view === 'offer' ? 'pending' : view;
    return (
        <TR>
            <TD className="igr:font-medium">{s.account ?? '—'}</TD>
            <TD>
                {s.plan}
                {s.businesses > 1 ? <span className="igr:text-muted-foreground"> × {s.businesses}</span> : null}
                <div className="igr:text-xs igr:text-muted-foreground">{t(`billing.gateway.${s.provider}`)}</div>
            </TD>
            <TD className="igr:text-right igr:tabular-nums">
                {formatMoney(s.amount, s.currency, locale)}
                <div className="igr:text-xs igr:text-muted-foreground">{t(`billing.subscribe.each_${s.cycle}`)}</div>
            </TD>
            <TD>
                <Badge variant={view === 'failed' ? 'destructive' : view === 'retrying' || view === 'pending' ? 'warning' : live ? 'success' : 'outline'}>{t(`billing.auto.badge.${status}`)}</Badge>
                {s.test ? <Badge variant="warning" className="igr:ml-1.5">{t('billing.subscribe.test')}</Badge> : null}
                {s.stopping ? <div className="igr:mt-0.5 igr:text-xs igr:text-warning">{t('platform.collections.stopping')}</div> : null}
                {s.missing_since ? <div className="igr:mt-0.5 igr:text-xs igr:text-destructive">{t('platform.collections.missing', { date: formatDate(s.missing_since, locale) })}</div> : null}
                {s.failed_at && live && s.status === 'past_due' ? <div className="igr:mt-0.5 igr:text-xs igr:text-muted-foreground">{t('platform.collections.failedAt', { date: formatDate(s.failed_at, locale) })}{s.failed_reason ? `: ${s.failed_reason}` : ''}</div> : null}
            </TD>
            <TD className="igr:whitespace-nowrap">{live ? formatDate(s.next_charge_at, locale) : s.status === 'cancelled' && s.ends_at ? t('platform.collections.paidUntil', { date: formatDate(s.ends_at, locale) }) : '—'}</TD>
            <TD>
                <div className="igr:flex igr:justify-end igr:gap-1.5">
                    <Button size="sm" variant="outline" loading={syncing} onClick={onSync}>
                        <RefreshCw />
                        {t('platform.collections.sync')}
                    </Button>
                    {live || s.status === 'pending' ? (
                        <Button size="sm" variant="ghost" onClick={onCancel}>
                            {t('common.cancel')}
                        </Button>
                    ) : null}
                </div>
            </TD>
        </TR>
    );
}
