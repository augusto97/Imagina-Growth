import { useQueryClient } from '@tanstack/react-query';
import { CalendarCheck } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Checkbox, Select } from '@/components/ui/input';
import { ErrorState } from '@/components/ui/misc';
import { Progress } from '@/components/ui/progress';
import { Skeleton } from '@/components/ui/skeleton';
import { useNow } from '@/hooks/useNow';
import { isApiError } from '@/lib/api';
import { formatMoney, formatPeriod } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { billingPeriods, runIsSlow, skippedReasons, useInvoiceRun, useIssueMonthBilling, useMonthBillingPreview, useRetryInvoiceRun } from './monthBilling';
import { moneyLine } from './summary';

/**
 * «Facturar el mes» de la pestaña Facturas (0.34.0, revisión de módulos A14, modulos.md M21): muestra a quién se le
 * factura, cuánto y a quién no y por qué, y con la confirmación crea una factura por cuenta (en borrador, o para enviar por la cola).
 */
export function MonthBillingButton({ className }: { className?: string }) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);

    return (
        <>
            <Button className={className} onClick={() => setOpen(true)}>
                <CalendarCheck aria-hidden />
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
    const skipped = skippedReasons(preview.data?.skipped ?? {});

    const submit = () =>
        issue.mutate(
            { period, send },
            {
                onSuccess: (r) => {
                    const failed = r.failed ?? [];
                    if (failed.length > 0) {
                        toast.error(t('platform.monthBilling.failed', { count: failed.length }), t('platform.monthBilling.failedHelp', { clients: failed.join(', ') }));
                    } else if (r.created === 0) {
                        toast.success(t('platform.monthBilling.nothingNew'));
                    } else {
                        toast.success(t((r.sending ?? 0) > 0 ? 'platform.monthBilling.doneSending' : 'platform.monthBilling.done', { count: r.created }));
                    }
                    onClose();
                },
                onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
            },
        );

    return (
        <Dialog open onOpenChange={(o) => (!o ? onClose() : undefined)}>
            <DialogContent className="igr:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('platform.monthBilling.title')}</DialogTitle>
                    <DialogDescription>{t('platform.monthBilling.help')}</DialogDescription>
                </DialogHeader>
                <div className="igr:space-y-4 igr:text-support">
                    <Field label={t('platform.monthBilling.month')}>
                        {(field) => (
                            <Select {...field} value={period} onChange={(e) => setPeriod(e.target.value)} className="igr:sm:w-56">
                                {periods.map((p) => (
                                    <option key={p} value={p}>
                                        {formatPeriod(p)}
                                    </option>
                                ))}
                            </Select>
                        )}
                    </Field>
                    <StaleLine query={preview} />
                    {blockedByError(preview) ? (
                        <ErrorState error={preview.error} onRetry={() => void preview.refetch()} />
                    ) : preview.data === undefined ? (
                        <Skeleton className="igr:h-32" />
                    ) : (
                        <>
                            <div className="igr:space-y-1">
                                <p className="igr:text-body igr:font-semibold">
                                    {accounts.length === 0 ? t('platform.monthBilling.none') : t('platform.monthBilling.total', { count: accounts.length, total: moneyLine(preview.data.totals) ?? '—' })}
                                </p>
                                {skipped.length > 0 ? (
                                    <ul className="igr:text-muted-foreground">
                                        {skipped.map((s) => (
                                            <li key={s.reason}>{t(`platform.monthBilling.skipped.${s.reason}`, { count: s.count })}</li>
                                        ))}
                                    </ul>
                                ) : null}
                            </div>
                            {accounts.length > 0 ? (
                                <>
                                    <ul className="igr:max-h-72 igr:divide-y igr:overflow-y-auto igr:border-y">
                                        {accounts.map((a) => (
                                            <li key={a.id} className="igr:flex igr:items-start igr:justify-between igr:gap-4 igr:py-2.5 igr:pr-1">
                                                <div className="igr:min-w-0">
                                                    <p className="igr:font-medium igr:break-words">{a.name}</p>
                                                    <p className="igr:text-muted-foreground">{a.quantity > 1 ? t('platform.monthBilling.planLine', { plan: a.plan, count: a.quantity }) : a.plan}</p>
                                                    {a.extra_lines && a.extra_lines.length > 0 ? <p className="igr:text-muted-foreground">{t('platform.monthBilling.extraLines', { lines: a.extra_lines.join(', ') })}</p> : null}
                                                </div>
                                                <span className="igr:shrink-0 igr:font-medium igr:tabular-nums">{formatMoney(a.total, a.currency)}</span>
                                            </li>
                                        ))}
                                    </ul>
                                    <label className="igr:flex igr:items-center igr:gap-2.5">
                                        <Checkbox checked={send} onChange={(e) => setSend(e.target.checked)} />
                                        <span>{t('platform.monthBilling.send')}</span>
                                    </label>
                                </>
                            ) : null}
                        </>
                    )}
                </div>
                <DialogFooter>
                    <Button variant="ghost" onClick={onClose}>
                        {t(accounts.length > 0 ? 'common.cancel' : 'common.close')}
                    </Button>
                    {accounts.length > 0 ? (
                        <Button onClick={submit} loading={issue.isPending}>
                            {t(send ? 'platform.monthBilling.confirmSend' : 'platform.monthBilling.confirm', { count: accounts.length })}
                        </Button>
                    ) : null}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/**
 * En qué va el envío de las facturas del mes (0.84.0): cuántas han salido mientras la cola trabaja y, al final, cuáles no salieron y
 * por qué, con «Enviar otra vez». Si todo salió no ocupa espacio.
 */
export function InvoiceRunNotice() {
    const { t } = useTranslation();
    const qc = useQueryClient();
    const run = useInvoiceRun().data?.run ?? null;
    const retry = useRetryInvoiceRun();
    const now = useNow();
    const seen = useRef(run);
    useEffect(() => {
        const before = seen.current;
        seen.current = run;
        if (before === null || run === null || before.sending === 0) return;
        if (before.sent !== run.sent || before.failed.length !== run.failed.length) void qc.invalidateQueries({ queryKey: ['platform', 'invoices'] });
        if (run.sending === 0 && run.failed.length === 0) toast.success(t('platform.monthBilling.run.finished', { count: run.sent }));
    }, [run, qc, t]);

    if (run === null || (run.sending === 0 && run.failed.length === 0)) return null;
    if (run.sending > 0) {
        const title = t('platform.monthBilling.run.sending', { sent: run.sent, total: run.total });
        const slow = runIsSlow(run, now);
        return (
            <Callout
                tone={slow ? 'warning' : 'info'}
                title={title}
                action={
                    slow ? (
                        <Button asChild size="sm" variant="outline">
                            <Link to="?pestana=doctor">{t('platform.monthBilling.run.slowAction')}</Link>
                        </Button>
                    ) : undefined
                }
            >
                {t(slow ? 'platform.monthBilling.run.slow' : 'platform.monthBilling.run.sendingHelp')}
                <Progress value={run.sent / run.total} label={title} className="igr:mt-2" />
            </Callout>
        );
    }
    return (
        <Callout
            tone="warning"
            title={t('platform.monthBilling.run.failed', { count: run.failed.length })}
            action={
                <Button size="sm" variant="outline" loading={retry.isPending} onClick={() => retry.mutate(undefined, { onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined) })}>
                    {t('platform.monthBilling.run.retry')}
                </Button>
            }
        >
            <p>{t('platform.monthBilling.run.failedHelp')}</p>
            <ul className="igr:mt-1.5 igr:space-y-0.5">
                {run.failed.map((f) => (
                    <li key={f.id}>{t(`platform.monthBilling.run.reason.${f.reason}`, { invoice: [f.number, f.account].filter(Boolean).join(' · ') })}</li>
                ))}
            </ul>
        </Callout>
    );
}
