import { Ban, Download, FilePlus2, Send, Undo2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { Input, Select } from '@/components/ui/input';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { MoreMenu } from '@/components/ui/more-menu';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import type { InvoiceStatus } from '@/features/billing/api';
import { invoiceTone } from '@/features/billing/model';
import { useDebounced } from '@/hooks/useDebounced';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatDate, formatMoney, formatPeriod } from '@/lib/format';
import { toast } from '@/stores/toast';
import { platformInvoicePdfUrl } from './api';
import { INVOICE_STATUSES, type PlatformInvoice, SETTLE_METHODS, type SettleMethod, invoiceOpen, today, useInvoiceAction, usePlatformInvoices } from './invoices';
import { MonthBillingButton } from './MonthBilling';

/** A cuántos correos salió una factura (0.81.0): sin ninguno no se envió y queda en borrador para intentarlo otra vez. */
export function useSentToast() {
    const { t } = useTranslation();
    return (sentTo: number | null | undefined) => {
        if (sentTo === 0) toast.error(t('platform.invoices.notSent'), t('platform.invoices.notSentHelp'));
        else toast.success(t('platform.invoices.sentTo', { count: sentTo ?? 1 }));
    };
}

/** Plataforma → Facturas: todas, con las vencidas primero. */
export function InvoicesTab() {
    return (
        <div className="igr:space-y-3">
            <div className="igr:flex igr:justify-end">
                <MonthBillingButton />
            </div>
            <Card>
                <CardContent className="igr:pt-4">
                    <InvoiceList />
                </CardContent>
            </Card>
        </div>
    );
}

type Pending = { invoice: PlatformInvoice; action: 'paid' | 'void' | 'undo' };

/**
 * La lista de facturas con buscador, estado y «Ver más» (0.81.0). Con `account`, las de un solo cliente (su ficha): sin
 * buscador ni la columna del cliente. Marcarla pagada, anularla o deshacerlo se confirma diciendo cuál, de quién y cuánto.
 */
export function InvoiceList({ account }: { account?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [q, setQ] = useState('');
    const [status, setStatus] = useState<InvoiceStatus | ''>('');
    const search = useDebounced(q.trim());
    const query = usePlatformInvoices({ q: search, status, account });
    const action = useInvoiceAction();
    const sent = useSentToast();
    const [pending, setPending] = useState<Pending | null>(null);
    const rows = query.data?.pages.flatMap((p) => p.data) ?? [];
    const filtered = search !== '' || status !== '';
    const send = (inv: PlatformInvoice) =>
        action.mutate(
            { invoice: inv.id, action: 'send' },
            { onSuccess: (r) => sent(r.sent_to), onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined) },
        );
    const sending = (inv: PlatformInvoice) => action.isPending && action.variables.action === 'send' && action.variables.invoice === inv.id;

    return (
        <div className="igr:space-y-3">
            <div className="igr:flex igr:flex-wrap igr:gap-2">
                {account ? null : (
                    <Input
                        type="search"
                        value={q}
                        onChange={(e) => setQ(e.target.value)}
                        aria-label={t('platform.invoices.search')}
                        placeholder={t('platform.invoices.search')}
                        className="igr:min-w-0 igr:flex-1 igr:basis-56"
                    />
                )}
                <Select value={status} onChange={(e) => setStatus(e.target.value as InvoiceStatus | '')} aria-label={t('billing.invoices.status')} className="igr:w-auto">
                    <option value="">{t('platform.invoices.allStatuses')}</option>
                    {INVOICE_STATUSES.map((s) => (
                        <option key={s} value={s}>
                            {t(`billing.invoiceStatus.${s}`)}
                        </option>
                    ))}
                </Select>
            </div>
            {query.isError ? (
                <ErrorState error={query.error} onRetry={() => void query.refetch()} />
            ) : query.isPending ? (
                <Skeleton className="igr:h-24" />
            ) : rows.length === 0 ? (
                account || filtered ? (
                    <p className="igr:py-4 igr:text-center igr:text-sm igr:text-muted-foreground">{t(filtered ? 'platform.invoices.noMatches' : 'platform.invoices.empty')}</p>
                ) : (
                    <EmptyState icon={FilePlus2} title={t('platform.invoices.empty')} description={t('platform.invoices.emptyHelp')} />
                )
            ) : (
                <div className="igr:overflow-x-auto">
                    <Table>
                        <THead>
                            <TR>
                                <TH>{t('billing.invoices.number')}</TH>
                                {account ? null : <TH>{t('platform.accounts.account')}</TH>}
                                <TH>{t('billing.invoices.period')}</TH>
                                <TH className="igr:text-right">{t('billing.invoices.total')}</TH>
                                <TH>{t('billing.invoices.status')}</TH>
                                <TH>
                                    <span className="igr:sr-only">{t('platform.accounts.actions')}</span>
                                </TH>
                            </TR>
                        </THead>
                        <TBody>
                            {rows.map((inv) => (
                                <TR key={inv.id}>
                                    <TD className="igr:font-medium igr:whitespace-nowrap">{inv.number}</TD>
                                    {account ? null : <TD>{inv.account ?? '—'}</TD>}
                                    <TD className="igr:whitespace-nowrap">
                                        {(inv.months ?? 1) > 1 && inv.period_end
                                            ? t('billing.invoices.range', { from: formatPeriod(inv.period, workspace.locale), to: formatPeriod(inv.period_end, workspace.locale) })
                                            : formatPeriod(inv.period, workspace.locale)}
                                    </TD>
                                    <TD className="igr:text-right igr:tabular-nums">{formatMoney(inv.total, inv.currency, workspace.locale)}</TD>
                                    <TD>
                                        <Badge variant={invoiceTone(inv.status)}>{t(`billing.invoiceStatus.${inv.status}`)}</Badge>
                                        <InvoiceNote invoice={inv} locale={workspace.locale} />
                                    </TD>
                                    <TD>
                                        <div className="igr:flex igr:justify-end igr:gap-1.5">
                                            {invoiceOpen(inv.status) ? (
                                                <Button size="sm" variant="outline" aria-label={t('platform.invoices.markPaidFor', { number: inv.number })} onClick={() => setPending({ invoice: inv, action: 'paid' })}>
                                                    {t('platform.invoices.markPaid')}
                                                </Button>
                                            ) : null}
                                            {inv.can_undo ? (
                                                <Button size="sm" variant="outline" aria-label={t('platform.invoices.undoFor', { number: inv.number })} onClick={() => setPending({ invoice: inv, action: 'undo' })}>
                                                    <Undo2 />
                                                    {t('platform.invoices.undo')}
                                                </Button>
                                            ) : null}
                                            {invoiceOpen(inv.status) || inv.has_pdf ? (
                                                <MoreMenu size="sm" label={t('platform.invoices.moreFor', { number: inv.number })}>
                                                    {invoiceOpen(inv.status) ? (
                                                        <DropdownMenuItem disabled={sending(inv)} onSelect={() => send(inv)}>
                                                            <Send />
                                                            {t(inv.status === 'draft' ? 'platform.invoices.send' : 'platform.invoices.resend')}
                                                        </DropdownMenuItem>
                                                    ) : null}
                                                    {inv.has_pdf ? (
                                                        <DropdownMenuItem asChild>
                                                            <a href={platformInvoicePdfUrl(inv.id)} download>
                                                                <Download />
                                                                {t('platform.invoices.pdf')}
                                                            </a>
                                                        </DropdownMenuItem>
                                                    ) : null}
                                                    {invoiceOpen(inv.status) ? (
                                                        <DropdownMenuItem onSelect={() => setPending({ invoice: inv, action: 'void' })}>
                                                            <Ban />
                                                            {t('platform.invoices.void')}
                                                        </DropdownMenuItem>
                                                    ) : null}
                                                </MoreMenu>
                                            ) : null}
                                        </div>
                                    </TD>
                                </TR>
                            ))}
                        </TBody>
                    </Table>
                </div>
            )}
            {query.hasNextPage ? (
                <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-center igr:gap-3">
                    <span className="igr:text-xs igr:text-muted-foreground">{t('platform.invoices.showing', { shown: rows.length, total: query.data?.pages[0]?.total ?? rows.length })}</span>
                    <Button size="sm" variant="outline" loading={query.isFetchingNextPage} onClick={() => void query.fetchNextPage()}>
                        {t('platform.invoices.more')}
                    </Button>
                </div>
            ) : null}
            {pending ? <InvoiceConfirm key={`${pending.invoice.id}-${pending.action}`} pending={pending} onClose={() => setPending(null)} /> : null}
        </div>
    );
}

/** Lo que falta por decir del estado: cuándo vence o venció, y cómo y quién la cerró a mano. */
function InvoiceNote({ invoice: inv, locale }: { invoice: PlatformInvoice; locale: string }) {
    const { t } = useTranslation();
    const parts =
        inv.status === 'overdue' || inv.status === 'sent'
            ? [inv.due_at ? t(inv.status === 'overdue' ? 'platform.invoices.dueWas' : 'platform.invoices.due', { date: formatDate(inv.due_at, locale) }) : null]
            : inv.status === 'paid'
              ? [formatDate(inv.paid_at, locale), inv.paid_method ? t(`platform.invoices.method.${inv.paid_method}`) : null, inv.settled_by]
              : [inv.settled_by];
    const text = parts.filter((p) => p !== null && p !== '').join(' · ');
    return text === '' ? null : <div className="igr:pt-1 igr:text-xs igr:whitespace-nowrap igr:text-muted-foreground">{text}</div>;
}

/** Confirmar lo que toca dinero (0.81.0): número, cliente y valor a la vista; al pagar, además, la fecha y el medio. */
function InvoiceConfirm({ pending, onClose }: { pending: Pending; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const act = useInvoiceAction();
    const { invoice, action } = pending;
    const [paidAt, setPaidAt] = useState(today());
    const [method, setMethod] = useState<SettleMethod>('transfer');
    const confirm = () =>
        act.mutate(action === 'paid' ? { invoice: invoice.id, action, paid_at: paidAt, method } : { invoice: invoice.id, action }, {
            onSuccess: () => {
                toast.success(t(`platform.invoices.confirm.${action}.done`, { number: invoice.number }));
                onClose();
            },
            onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
        });

    return (
        <ConfirmDialog
            open
            onOpenChange={(o) => (!o ? onClose() : undefined)}
            title={t(`platform.invoices.confirm.${action}.title`, { number: invoice.number })}
            description={t(`platform.invoices.confirm.${action}.body`)}
            confirmLabel={t(`platform.invoices.confirm.${action}.yes`)}
            tone={action === 'void' ? 'danger' : 'default'}
            loading={act.isPending}
            confirmDisabled={action === 'paid' && paidAt === ''}
            onConfirm={confirm}
        >
            <dl className="igr:grid igr:grid-cols-[auto_1fr] igr:gap-x-4 igr:gap-y-1 igr:rounded-lg igr:bg-muted/60 igr:px-3.5 igr:py-3 igr:text-sm">
                <dt className="igr:text-muted-foreground">{t('platform.accounts.account')}</dt>
                <dd className="igr:font-medium">{invoice.account ?? '—'}</dd>
                <dt className="igr:text-muted-foreground">{t('billing.invoices.period')}</dt>
                <dd>{formatPeriod(invoice.period, workspace.locale)}</dd>
                <dt className="igr:text-muted-foreground">{t('billing.invoices.total')}</dt>
                <dd className="igr:font-medium igr:tabular-nums">{formatMoney(invoice.total, invoice.currency, workspace.locale)}</dd>
            </dl>
            {action === 'paid' ? (
                <div className="igr:grid igr:gap-3 igr:text-sm igr:sm:grid-cols-2">
                    <label className="igr:space-y-1">
                        <span className="igr:font-medium">{t('platform.invoices.paidOn')}</span>
                        <Input type="date" value={paidAt} max={today()} onChange={(e) => setPaidAt(e.target.value)} />
                    </label>
                    <label className="igr:space-y-1">
                        <span className="igr:font-medium">{t('platform.invoices.paidWith')}</span>
                        <Select value={method} onChange={(e) => setMethod(e.target.value as SettleMethod)}>
                            {SETTLE_METHODS.map((m) => (
                                <option key={m} value={m}>
                                    {t(`platform.invoices.method.${m}`)}
                                </option>
                            ))}
                        </Select>
                    </label>
                </div>
            ) : null}
            {action === 'paid' && invoice.source === 'subscription' ? <p className="igr:text-sm igr:text-muted-foreground">{t('platform.invoices.autoNoUndo')}</p> : null}
        </ConfirmDialog>
    );
}
