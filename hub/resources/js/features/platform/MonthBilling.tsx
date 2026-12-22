import { CalendarCheck } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Checkbox, Select } from '@/components/ui/input';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { isApiError } from '@/lib/api';
import { formatMoney, formatPeriod } from '@/lib/format';
import { toast } from '@/stores/toast';
import { billingPeriods, skippedReasons, useIssueMonthBilling, useMonthBillingPreview } from './monthBilling';
import { moneyLine } from './summary';

/**
 * «Facturar el mes» de la pestaña Facturas (0.34.0, revisión de módulos A14, modulos.md M21): muestra a quién se le
 * factura, cuánto y a quién no y por qué, y con la confirmación emite una factura por cuenta (en borrador o enviada).
 */
export function MonthBillingButton() {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);

    return (
        <>
            <Button variant="outline" onClick={() => setOpen(true)}>
                <CalendarCheck className="igr:size-4" aria-hidden />
                {t('platform.monthBilling.open')}
            </Button>
            {open ? <MonthBillingDialog onClose={() => setOpen(false)} /> : null}
        </>
    );
}

export function MonthBillingDialog({ onClose, now }: { onClose: () => void; now?: Date }) {
    const { t } = useTranslation();
    const periods = billingPeriods(now);
    const [period, setPeriod] = useState(periods[0] ?? '');
    const [send, setSend] = useState(false);
    const preview = useMonthBillingPreview(period, period !== '');
    const issue = useIssueMonthBilling();
    const accounts = preview.data?.accounts ?? [];

    const submit = () =>
        issue.mutate(
            { period, send },
            {
                onSuccess: (r) => {
                    const unsent = r.unsent ?? [];
                    if (r.created === 0) {
                        toast.success(t('platform.monthBilling.nothingNew'));
                    } else if (unsent.length > 0) {
                        toast.error(t('platform.monthBilling.unsent', { count: unsent.length }), t('platform.monthBilling.unsentHelp', { numbers: unsent.join(', ') }));
                    } else {
                        toast.success(t(send ? 'platform.monthBilling.doneSent' : 'platform.monthBilling.done', { count: r.created }));
                    }
                    onClose();
                },
                onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
            },
        );

    return (
        <Dialog open onOpenChange={(o) => (!o ? onClose() : undefined)}>
            <DialogContent className="igr:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>{t('platform.monthBilling.title')}</DialogTitle>
                    <DialogDescription>{t('platform.monthBilling.help')}</DialogDescription>
                </DialogHeader>
                <div className="igr:space-y-3 igr:text-sm">
                    <label className="igr:flex igr:items-center igr:gap-2">
                        <span className="igr:text-muted-foreground">{t('platform.monthBilling.month')}</span>
                        <Select value={period} onChange={(e) => setPeriod(e.target.value)} className="igr:w-48">
                            {periods.map((p) => (
                                <option key={p} value={p}>
                                    {formatPeriod(p)}
                                </option>
                            ))}
                        </Select>
                    </label>
                    {preview.isError ? (
                        <ErrorState error={preview.error} onRetry={() => void preview.refetch()} />
                    ) : preview.data === undefined ? (
                        <Skeleton className="igr:h-24" />
                    ) : (
                        <>
                            {accounts.length === 0 ? (
                                <p className="igr:rounded-md igr:border igr:p-3 igr:text-muted-foreground">{t('platform.monthBilling.none')}</p>
                            ) : (
                                <div className="igr:max-h-72 igr:overflow-y-auto igr:rounded-md igr:border">
                                    <Table>
                                        <THead>
                                            <TR>
                                                <TH>{t('platform.accounts.account')}</TH>
                                                <TH>{t('platform.monthBilling.plan')}</TH>
                                                <TH className="igr:text-right">{t('billing.invoices.total')}</TH>
                                            </TR>
                                        </THead>
                                        <TBody>
                                            {accounts.map((a) => (
                                                <TR key={a.id}>
                                                    <TD className="igr:font-medium">{a.name}</TD>
                                                    <TD>
                                                        {a.quantity > 1 ? t('platform.monthBilling.planLine', { plan: a.plan, count: a.quantity }) : a.plan}
                                                        {a.extra_lines && a.extra_lines.length > 0 ? (
                                                            <span className="igr:block igr:text-xs igr:text-muted-foreground">{t('platform.monthBilling.extraLines', { lines: a.extra_lines.join(', ') })}</span>
                                                        ) : null}
                                                    </TD>
                                                    <TD className="igr:text-right igr:tabular-nums">{formatMoney(a.total, a.currency)}</TD>
                                                </TR>
                                            ))}
                                        </TBody>
                                    </Table>
                                </div>
                            )}
                            {accounts.length > 0 ? (
                                <p className="igr:font-medium">
                                    {t('platform.monthBilling.total', { count: accounts.length, total: moneyLine(preview.data.totals) ?? '—' })}
                                </p>
                            ) : null}
                            {skippedReasons(preview.data.skipped).length > 0 ? (
                                <ul className="igr:space-y-0.5 igr:text-xs igr:text-muted-foreground">
                                    {skippedReasons(preview.data.skipped).map((s) => (
                                        <li key={s.reason}>{t(`platform.monthBilling.skipped.${s.reason}`, { count: s.count })}</li>
                                    ))}
                                </ul>
                            ) : null}
                            {accounts.length > 0 ? (
                                <label className="igr:flex igr:items-center igr:gap-2">
                                    <Checkbox checked={send} onChange={(e) => setSend(e.target.checked)} />
                                    <span>{t('platform.monthBilling.send')}</span>
                                </label>
                            ) : null}
                        </>
                    )}
                </div>
                <DialogFooter>
                    <Button variant="ghost" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button onClick={submit} disabled={accounts.length === 0 || issue.isPending}>
                        {t(send ? 'platform.monthBilling.confirmSend' : 'platform.monthBilling.confirm', { count: accounts.length })}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
