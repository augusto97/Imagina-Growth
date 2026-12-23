import { CheckCheck, ChevronLeft, ChevronRight, CircleCheck, Download, HandCoins, Hourglass, Receipt, ShoppingBag, Wallet } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Avatar } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { StatCard, StatCardSkeleton, StatGrid } from '@/components/ui/stat-card';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatMoney, formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { payoutsCsvUrl, useAffiliates, useConversions, useDecideConversion, useMarkPaid, usePayouts } from './api';
import { ApproveHeldButton } from './ApproveHeldButton';
import { ConversionsTable } from './ConversionsTable';
import { commissionTotals } from './preview';
import type { Conversion, ConversionStatus, Payout } from './types';

/** Comisiones de afiliados: pagos por hacer (exportar y marcar pagadas) y el historial. */
export function ConversionsTab() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canPay = useCan('viewPaymentData');
    const canManage = useCan('manageMarketing');
    const [status, setStatus] = useState<ConversionStatus | ''>('');
    const [page, setPage] = useState(1);
    // Las de pedidos anteriores que esperan aprobación (0.78.0); el aviso del programa abre la lista ya filtrada.
    const [params] = useSearchParams();
    const [heldOnly, setHeldOnly] = useState(params.get('revision') === 'anteriores');
    const conversions = useConversions(workspace.id, status, page, heldOnly);
    const held = conversions.data?.held ?? 0;
    const decide = useDecideConversion(workspace.id);
    const affiliates = useAffiliates(workspace.id);
    const totals = commissionTotals(affiliates.data ?? []);
    const money = (v: number) => formatMoney(v, workspace.currency, workspace.locale);
    const pick = (s: ConversionStatus | '', onlyHeld = false) => {
        setStatus(s);
        setHeldOnly(onlyHeld);
        setPage(1);
    };
    const onDecide = (c: Conversion, decision: 'approve' | 'reject') =>
        decide.mutate(
            { id: c.id, decision },
            {
                onSuccess: () => toast.success(t(decision === 'approve' ? 'referrals.held.approved.one' : 'referrals.held.rejected')),
                onError: (error) => toast.error(t('referrals.review.failed'), isApiError(error) ? error.message : undefined),
            },
        );

    return (
        <div className="igr:space-y-4">
            {affiliates.isPending ? (
                <StatGrid>
                    {[0, 1, 2, 3].map((i) => (
                        <StatCardSkeleton key={i} />
                    ))}
                </StatGrid>
            ) : (
                <StatGrid>
                    <StatCard label={t('referrals.affiliates.toApprove')} value={money(totals.pending)} icon={Hourglass} help={t('referrals.affiliates.kpi.toApproveHelp')} hint={t('referrals.affiliates.kpi.toApproveHint')} />
                    <StatCard label={t('referrals.affiliates.toPay')} value={money(totals.approved)} icon={Wallet} help={t('referrals.affiliates.kpi.toPayHelp')} hint={t('referrals.conversions.toPayHint')} />
                    <StatCard label={t('referrals.conversions.paidTotal')} value={money(totals.paid)} icon={CircleCheck} hint={t('referrals.conversions.paidHint')} />
                    <StatCard
                        label={t('referrals.affiliates.revenue')}
                        value={money(totals.revenue)}
                        icon={ShoppingBag}
                        hint={t('referrals.affiliates.kpi.orders', { count: totals.orders, n: formatNumber(totals.orders, workspace.locale) })}
                    />
                </StatGrid>
            )}
            {canPay ? <Payouts /> : null}
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                <h2 className="igr:flex igr:items-center igr:gap-1.5 igr:text-heading igr:font-semibold">
                    <HandCoins className="igr:size-4 igr:text-muted-foreground" aria-hidden />
                    {t('referrals.conversions.title')}
                </h2>
                <ChipGroup label={t('referrals.conversions.statusLabel')} scroll>
                    <Chip pressed={status === '' && !heldOnly} onClick={() => pick('')}>
                        {t('referrals.list.all')}
                    </Chip>
                    {(['pending', 'approved', 'paid', 'void'] as const).map((s) => (
                        <Chip key={s} pressed={status === s} onClick={() => pick(s)}>
                            {t(`referrals.conversions.status.${s}`)}
                        </Chip>
                    ))}
                    {held > 0 || heldOnly ? (
                        <Chip pressed={heldOnly} onClick={() => pick('', true)} count={formatNumber(held, workspace.locale)}>
                            <Hourglass className="igr:size-3.5 igr:text-warning-icon" aria-hidden />
                            {t('referrals.held.filter')}
                        </Chip>
                    ) : null}
                </ChipGroup>
            </div>
            {held > 0 ? (
                <Callout tone="info" action={canManage ? <ApproveHeldButton kind="affiliate-conversions" count={held} /> : undefined}>
                    {t('referrals.held.conversionsHelp')}
                </Callout>
            ) : null}
            <StaleLine query={conversions} />
            {conversions.isPending ? (
                <Skeleton className="igr:h-64 igr:rounded-xl" />
            ) : blockedByError(conversions) ? (
                <ErrorState error={conversions.error} onRetry={() => void conversions.refetch()} />
            ) : conversions.data.data.length === 0 ? (
                <EmptyState icon={Receipt} title={heldOnly ? t('referrals.held.empty') : status === '' ? t('referrals.conversions.emptyTitle') : t('referrals.conversions.emptyStatus')} description={status === '' && !heldOnly ? t('referrals.conversions.emptyDescription') : undefined} />
            ) : (
                <Card className="igr:overflow-hidden">
                    <ConversionsTable rows={conversions.data.data} onDecide={canManage ? onDecide : undefined} deciding={decide.isPending} />
                </Card>
            )}
            {conversions.data && conversions.data.meta.last_page > 1 ? (
                <div className="igr:flex igr:items-center igr:justify-end igr:gap-2 igr:text-caption igr:text-muted-foreground">
                    {t('referrals.list.page', { page: conversions.data.meta.page, last: conversions.data.meta.last_page })}
                    <Button size="icon" variant="outline" aria-label={t('referrals.list.prev')} disabled={page <= 1} onClick={() => setPage(page - 1)}>
                        <ChevronLeft />
                    </Button>
                    <Button size="icon" variant="outline" aria-label={t('referrals.list.next')} disabled={page >= conversions.data.meta.last_page} onClick={() => setPage(page + 1)}>
                        <ChevronRight />
                    </Button>
                </div>
            ) : null}
        </div>
    );
}

function Payouts() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const payouts = usePayouts(workspace.id, true);
    const markPaid = useMarkPaid(workspace.id);
    const [confirm, setConfirm] = useState<Payout[] | null>(null);
    const money = (v: string) => formatMoney(v, workspace.currency, workspace.locale);
    const rows = payouts.data ?? [];
    const total = rows.reduce((sum, r) => sum + Number(r.commission), 0);

    return (
        <Card>
            <CardHeader className="igr:flex igr:flex-row igr:items-start igr:justify-between igr:gap-3 igr:space-y-0">
                <div>
                    <CardTitle className="igr:flex igr:items-center igr:gap-1.5">
                        <Wallet className="igr:size-4" aria-hidden />
                        {t('referrals.payouts.title')}
                    </CardTitle>
                    <CardDescription>{t('referrals.payouts.description')}</CardDescription>
                </div>
                {rows.length > 0 ? (
                    <div className="igr:flex igr:shrink-0 igr:gap-2">
                        <Button variant="outline" size="sm" asChild>
                            <a href={payoutsCsvUrl(workspace.id)} download>
                                <Download />
                                {t('referrals.payouts.export')}
                            </a>
                        </Button>
                        <Button size="sm" onClick={() => setConfirm(rows)}>
                            <CheckCheck />
                            {t('referrals.payouts.markAll')}
                        </Button>
                    </div>
                ) : null}
            </CardHeader>
            <CardContent className={rows.length > 0 ? 'igr:px-0 igr:pb-0' : undefined}>
                {payouts.isPending ? (
                    <Skeleton className="igr:h-20" />
                ) : rows.length === 0 ? (
                    <p className="igr:text-support igr:text-muted-foreground">{t('referrals.payouts.empty')}</p>
                ) : (
                    <Table>
                        <THead>
                            <TR>
                                <TH>{t('referrals.conversions.affiliate')}</TH>
                                <TH>{t('referrals.payouts.payoutInfo')}</TH>
                                <TH className="igr:text-right">{t('referrals.affiliates.orders')}</TH>
                                <TH className="igr:text-right">{t('referrals.payouts.amount')}</TH>
                                <TH className="igr:text-right">{t('referrals.affiliates.actions')}</TH>
                            </TR>
                        </THead>
                        <TBody>
                            {rows.map((r) => (
                                <TR key={r.affiliate_id}>
                                    <TD>
                                        <span className="igr:flex igr:items-center igr:gap-2.5">
                                            <Avatar name={r.name} seed={r.affiliate_id} size="sm" />
                                            <span className="igr:min-w-0">
                                                <span className="igr:block igr:font-medium">{r.name}</span>
                                                <span className="igr:text-caption igr:text-muted-foreground">{r.email ?? '—'}</span>
                                            </span>
                                        </span>
                                    </TD>
                                    <TD className="igr:max-w-64 igr:text-caption igr:whitespace-pre-wrap">{r.payout_info ?? <span className="igr:text-muted-foreground">{t('referrals.payouts.noPayoutInfo')}</span>}</TD>
                                    <TD className="igr:text-right igr:tabular-nums">{r.orders}</TD>
                                    <TD className="igr:text-right igr:font-medium igr:tabular-nums">{money(r.commission)}</TD>
                                    <TD className="igr:text-right">
                                        <Button size="sm" variant="outline" onClick={() => setConfirm([r])}>
                                            {t('referrals.payouts.markPaid')}
                                        </Button>
                                    </TD>
                                </TR>
                            ))}
                            <TR>
                                <TD colSpan={3} className="igr:text-right igr:text-caption igr:text-muted-foreground">
                                    {t('referrals.payouts.total')}
                                </TD>
                                <TD className="igr:text-right igr:font-semibold igr:tabular-nums">{money(String(total))}</TD>
                                <TD />
                            </TR>
                        </TBody>
                    </Table>
                )}
            </CardContent>
            <Dialog open={confirm !== null} onOpenChange={(open) => (!open ? setConfirm(null) : undefined)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('referrals.payouts.confirmTitle')}</DialogTitle>
                        <DialogDescription>
                            {t('referrals.payouts.confirmDescription', {
                                count: confirm?.reduce((n, r) => n + r.conversion_ids.length, 0) ?? 0,
                                amount: money(String(confirm?.reduce((sum, r) => sum + Number(r.commission), 0) ?? 0)),
                            })}
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setConfirm(null)}>
                            {t('referrals.cancel')}
                        </Button>
                        <Button
                            loading={markPaid.isPending}
                            onClick={() =>
                                confirm &&
                                markPaid.mutate(
                                    confirm.flatMap((r) => r.conversion_ids),
                                    {
                                        onSuccess: (r) => {
                                            toast.success(t('referrals.payouts.marked', { count: r.updated }));
                                            setConfirm(null);
                                        },
                                    },
                                )
                            }
                        >
                            {t('referrals.payouts.markPaid')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </Card>
    );
}
