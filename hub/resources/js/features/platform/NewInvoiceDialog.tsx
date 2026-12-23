import { Plus, X } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Input, Select } from '@/components/ui/input';
import { ErrorState } from '@/components/ui/misc';
import { MoneyInput } from '@/components/ui/money-input';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatMoney, formatPeriod } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { draftTotal, type InvoiceDraft, useCreateInvoice, useInvoiceDraft } from './api';
import { useSentToast } from './InvoiceList';

const CURRENCIES = ['COP', 'USD', 'MXN'];
const BLANK: InvoiceDraft['lines'][number] = { concept: '', quantity: 1, unit_price: '0' };

/** Una factura para un cliente: viene llena con lo de su plan y se puede cambiar antes de emitirla. */
export function NewInvoiceDialog({ account, onClose }: { account: { id: string; name: string }; onClose: () => void }) {
    const { t } = useTranslation();
    const draft = useInvoiceDraft(account.id);
    return (
        <Dialog open onOpenChange={(o) => (!o ? onClose() : undefined)}>
            <DialogContent className="igr:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>{t('platform.invoices.createFor', { account: account.name })}</DialogTitle>
                    <DialogDescription>{t('platform.invoices.createHelp')}</DialogDescription>
                </DialogHeader>
                <StaleLine query={draft} />
                {blockedByError(draft) ? (
                    <ErrorState error={draft.error} onRetry={() => void draft.refetch()} />
                ) : draft.data === undefined ? (
                    <Skeleton className="igr:h-40" />
                ) : (
                    <InvoiceForm account={account.id} initial={draft.data} onDone={onClose} />
                )}
            </DialogContent>
        </Dialog>
    );
}

function InvoiceForm({ account, initial, onDone }: { account: string; initial: InvoiceDraft; onDone: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const create = useCreateInvoice();
    const sent = useSentToast();
    const [draft, setDraft] = useState<InvoiceDraft>(initial.lines.length > 0 ? initial : { ...initial, lines: [BLANK] });
    const setLine = (i: number, patch: Partial<InvoiceDraft['lines'][number]>) => setDraft((d) => ({ ...d, lines: d.lines.map((l, j) => (j === i ? { ...l, ...patch } : l)) }));
    const submit = (send: boolean) =>
        create.mutate(
            { account, period: draft.period, currency: draft.currency, lines: draft.lines, months: draft.months, businesses: draft.businesses, send },
            {
                onSuccess: (r) => {
                    if (send) sent(r.sent_to);
                    else toast.success(t('platform.invoices.created'));
                    onDone();
                },
                onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
            },
        );

    return (
        <>
            <div className="igr:space-y-5 igr:pt-1 igr:text-support">
                <div className="igr:space-y-1.5">
                    <div className="igr:grid igr:grid-cols-2 igr:gap-3 igr:sm:grid-cols-3">
                        <Field label={t('platform.invoices.period')} className="igr:max-sm:col-span-2">{(field) => <Input {...field} type="month" required value={draft.period} onChange={(e) => setDraft({ ...draft, period: e.target.value })} />}</Field>
                        <Field label={t('platform.invoices.currency')}>
                            {(field) => (
                                <Select {...field} value={draft.currency} onChange={(e) => setDraft({ ...draft, currency: e.target.value })}>
                                    {CURRENCIES.map((c) => (
                                        <option key={c}>{c}</option>
                                    ))}
                                </Select>
                            )}
                        </Field>
                        <Field label={t('platform.invoices.covers')}>
                            {(field) => (
                                <Select {...field} value={String(draft.months)} onChange={(e) => setDraft({ ...draft, months: Number(e.target.value) })}>
                                    <option value="1">{t('platform.invoices.covers_1')}</option>
                                    <option value="12">{t('platform.invoices.covers_12')}</option>
                                </Select>
                            )}
                        </Field>
                    </div>
                    {initial.paid_until ? <p className="igr:text-caption igr:text-muted-foreground">{t('platform.invoices.paidUntil', { month: formatPeriod(initial.paid_until, workspace.locale) })}</p> : null}
                </div>
                <div className="igr:space-y-2">
                    <div aria-hidden className="igr:hidden igr:gap-2 igr:text-caption igr:text-muted-foreground igr:sm:grid igr:sm:grid-cols-[1fr_5rem_8rem_2.25rem]">
                        <span>{t('platform.invoices.concept')}</span>
                        <span>{t('platform.invoices.quantity')}</span>
                        <span>{t('platform.invoices.unitPrice')}</span>
                    </div>
                    {draft.lines.map((l, i) => (
                        <div key={i} className="igr:grid igr:grid-cols-[4.5rem_1fr_2.5rem] igr:items-start igr:gap-2 igr:max-sm:pb-2 igr:sm:grid-cols-[1fr_5rem_8rem_2.25rem]">
                            <Input
                                aria-label={t('platform.invoices.concept')}
                                placeholder={t('platform.invoices.concept')}
                                value={l.concept}
                                onChange={(e) => setLine(i, { concept: e.target.value })}
                                className="igr:max-sm:col-span-3"
                            />
                            <Input aria-label={t('platform.invoices.quantity')} type="number" min={1} value={l.quantity} onChange={(e) => setLine(i, { quantity: Number(e.target.value) })} />
                            <MoneyInput aria-label={t('platform.invoices.unitPrice')} currency={draft.currency} locale={workspace.locale} value={l.unit_price} onValueChange={(v) => setLine(i, { unit_price: v })} />
                            {draft.lines.length > 1 ? (
                                <Button size="icon" variant="ghost" aria-label={t('platform.invoices.removeLine', { n: i + 1 })} onClick={() => setDraft((d) => ({ ...d, lines: d.lines.filter((_, j) => j !== i) }))}>
                                    <X aria-hidden />
                                </Button>
                            ) : null}
                        </div>
                    ))}
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2 igr:pt-1">
                        <Button size="sm" variant="ghost" className="igr:-ml-2" onClick={() => setDraft({ ...draft, lines: [...draft.lines, BLANK] })}>
                            <Plus aria-hidden />
                            {t('platform.invoices.addLine')}
                        </Button>
                        <span className="igr:text-body igr:font-semibold igr:tabular-nums">{t('platform.invoices.totalIs', { total: formatMoney(draftTotal(draft.lines), draft.currency, workspace.locale) })}</span>
                    </div>
                </div>
            </div>
            <DialogFooter>
                <Button variant="outline" loading={create.isPending && !create.variables.send} onClick={() => submit(false)}>
                    {t('platform.invoices.saveDraft')}
                </Button>
                <Button loading={create.isPending && create.variables.send} onClick={() => submit(true)}>
                    {t('platform.invoices.issueAndSend')}
                </Button>
            </DialogFooter>
        </>
    );
}
