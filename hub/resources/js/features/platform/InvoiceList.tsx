import type { TFunction } from 'i18next';
import { Ban, CircleCheck, Download, FilePlus2, Search, Send, Undo2 } from 'lucide-react';
import { type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { Field } from '@/components/ui/field';
import { Input, Select } from '@/components/ui/input';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { MoreMenu } from '@/components/ui/more-menu';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import type { InvoiceStatus } from '@/features/billing/api';
import { invoiceTone } from '@/features/billing/model';
import { useDebounced } from '@/hooks/useDebounced';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatDate, formatMoney, formatPeriod } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { platformInvoicePdfUrl } from './api';
import { INVOICE_STATUSES, type PlatformInvoice, SETTLE_METHODS, type SettleMethod, invoiceOpen, today, useInvoiceAction, usePlatformInvoices } from './invoices';
import { InvoiceRunNotice, MonthBillingButton } from './MonthBilling';

/** A cuántos correos salió una factura (0.81.0): sin ninguno no se envió y queda en borrador para intentarlo otra vez. */
export function useSentToast() {
    const { t } = useTranslation();
    return (sentTo: number | null | undefined) => {
        if (sentTo === 0) toast.error(t('platform.invoices.notSent'), t('platform.invoices.notSentHelp'));
        else toast.success(t('platform.invoices.sentTo', { count: sentTo ?? 1 }));
    };
}

/** Plataforma → Facturas: en qué va el envío del mes y todas las facturas, con las vencidas primero. */
export function InvoicesTab() {
    return (
        <div className="igr:space-y-4">
            <InvoiceRunNotice />
            <InvoiceList />
        </div>
    );
}

/** Desde cuántas facturas ayuda elegir el estado en la ficha de un cliente. */
const MANY = 8;

type Pending = { invoice: PlatformInvoice; action: 'paid' | 'void' | 'undo' };

/**
 * La lista de facturas con buscador, estado y «Ver más» (0.81.0). Con `account`, las de un solo cliente (su ficha): una debajo de
 * otra, sin buscador ni tarjeta, y el estado solo cuando son muchas. Marcarla pagada, anularla o deshacerlo se confirma diciendo cuál,
 * de quién y cuánto.
 */
export function InvoiceList({ account }: { account?: string }) {
    const { t } = useTranslation();
    const phone = useMedia(PHONE_QUERY);
    const [q, setQ] = useState('');
    const [status, setStatus] = useState<InvoiceStatus | ''>('');
    const search = useDebounced(q.trim());
    const query = usePlatformInvoices({ q: search, status, account });
    const [pending, setPending] = useState<Pending | null>(null);
    const rows = query.data?.pages.flatMap((p) => p.data) ?? [];
    const filtered = search !== '' || status !== '';
    const list = { rows, showAccount: !account, onAsk: setPending };
    const total = query.data?.pages[0]?.total ?? rows.length;
    const bar = !account || status !== '' || total > MANY;

    return (
        <div className={account ? 'igr:space-y-2' : 'igr:space-y-4'}>
            {bar ? (
                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                    {account ? null : (
                        <div className="igr:relative igr:min-w-0 igr:flex-1 igr:basis-full igr:sm:max-w-72 igr:sm:basis-40">
                            <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-3 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
                            <Input
                                type="search"
                                value={q}
                                onChange={(e) => setQ(e.target.value)}
                                aria-label={t('platform.invoices.search')}
                                placeholder={t('platform.invoices.search')}
                                className="igr:pl-9"
                            />
                        </div>
                    )}
                    <Select value={status} onChange={(e) => setStatus(e.target.value as InvoiceStatus | '')} aria-label={t('billing.invoices.status')} className="igr:max-sm:min-w-0 igr:max-sm:flex-1 igr:sm:w-auto">
                        <option value="">{t('platform.invoices.allStatuses')}</option>
                        {INVOICE_STATUSES.map((s) => (
                            <option key={s} value={s}>
                                {t(`billing.invoiceStatus.${s}`)}
                            </option>
                        ))}
                    </Select>
                    {account ? null : <MonthBillingButton className="igr:sm:ml-auto" />}
                </div>
            ) : null}
            <StaleLine query={query} />
            {blockedByError(query) ? (
                <ErrorState error={query.error} onRetry={() => void query.refetch()} />
            ) : query.isPending ? (
                <Skeleton className="igr:h-40" />
            ) : rows.length === 0 ? (
                filtered ? (
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-center igr:gap-2 igr:py-8 igr:text-support igr:text-muted-foreground">
                        {t('platform.invoices.noMatches')}
                        <Button
                            size="sm"
                            variant="ghost"
                            onClick={() => {
                                setQ('');
                                setStatus('');
                            }}
                        >
                            {t('platform.invoices.clearFilters')}
                        </Button>
                    </div>
                ) : account ? (
                    <p className="igr:text-support igr:text-muted-foreground">{t('platform.invoices.empty')}</p>
                ) : (
                    <EmptyState icon={FilePlus2} title={t('platform.invoices.empty')} description={t('platform.invoices.emptyHelp')} />
                )
            ) : (
                <InvoiceFrame plain={account !== undefined}>{phone || account ? <InvoiceRows {...list} /> : <InvoiceTable {...list} />}</InvoiceFrame>
            )}
            {query.hasNextPage ? (
                <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-center igr:gap-3">
                    <span className="igr:text-caption igr:text-muted-foreground">{t('platform.invoices.showing', { shown: rows.length, total })}</span>
                    <Button size="sm" variant="outline" loading={query.isFetchingNextPage} onClick={() => void query.fetchNextPage()}>
                        {t('platform.invoices.more')}
                    </Button>
                </div>
            ) : null}
            {pending ? <InvoiceConfirm key={`${pending.invoice.id}-${pending.action}`} pending={pending} onClose={() => setPending(null)} /> : null}
        </div>
    );
}

/** En la ficha de un cliente va de borde a borde de su apartado (que lleva 20 px a los lados), sin otra tarjeta alrededor. */
function InvoiceFrame({ plain, children }: { plain: boolean; children: ReactNode }) {
    return plain ? <div className="igr:-mx-1">{children}</div> : <Card className="igr:overflow-hidden">{children}</Card>;
}

interface RowsProps {
    rows: PlatformInvoice[];
    showAccount: boolean;
    onAsk: (pending: Pending) => void;
}

function InvoiceTable({ rows, showAccount, onAsk }: RowsProps) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <Table aria-label={t('platform.invoices.label')}>
            <THead>
                <TR>
                    <TH>{t('billing.invoices.number')}</TH>
                    {showAccount ? <TH>{t('platform.accounts.account')}</TH> : null}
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
                        {showAccount ? <TD>{inv.account ?? '—'}</TD> : null}
                        <TD className="igr:text-muted-foreground">
                            <InvoicePeriod invoice={inv} />
                        </TD>
                        <TD className="igr:text-right igr:font-medium igr:tabular-nums">{formatMoney(inv.total, inv.currency, workspace.locale)}</TD>
                        <TD>
                            <InvoiceState invoice={inv} />
                            <InvoiceNote invoice={inv} />
                        </TD>
                        <TD>
                            <InvoiceButtons invoice={inv} onAsk={onAsk} className="igr:justify-end" />
                        </TD>
                    </TR>
                ))}
            </TBody>
        </Table>
    );
}

/** En el celular y en la ficha de un cliente, una factura debajo de otra: número y valor arriba, de quién y de qué mes, y cómo va. */
function InvoiceRows({ rows, showAccount, onAsk }: RowsProps) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <ul aria-label={t('platform.invoices.label')} className="igr:divide-y">
            {rows.map((inv) => (
                <li key={inv.id} className="igr:space-y-3 igr:p-4">
                    <div className="igr:flex igr:items-start igr:justify-between igr:gap-3">
                        <div className="igr:min-w-0 igr:text-support">
                            <p className="igr:font-semibold">{inv.number}</p>
                            <p className="igr:text-muted-foreground">{[showAccount ? inv.account : null, periodText(inv, workspace.locale, t)].filter(Boolean).join(' · ')}</p>
                            <InvoiceNote invoice={inv} />
                        </div>
                        <div className="igr:flex igr:shrink-0 igr:flex-col igr:items-end igr:gap-1">
                            <span className="igr:text-body igr:font-semibold igr:tabular-nums">{formatMoney(inv.total, inv.currency, workspace.locale)}</span>
                            <InvoiceState invoice={inv} />
                        </div>
                    </div>
                    <InvoiceButtons invoice={inv} onAsk={onAsk} className="igr:justify-between" />
                </li>
            ))}
        </ul>
    );
}

/** El mes que cobra, o los que cubre una anual. */
function periodText(inv: PlatformInvoice, locale: string, t: TFunction): string {
    const from = formatPeriod(inv.period, locale);
    return (inv.months ?? 1) > 1 && inv.period_end ? t('billing.invoices.range', { from, to: formatPeriod(inv.period_end, locale) }) : from;
}

function InvoicePeriod({ invoice }: { invoice: PlatformInvoice }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return <>{periodText(invoice, workspace.locale, t)}</>;
}

/** Lo normal es que esté pagada: el color queda para la que falta o se venció. */
function InvoiceState({ invoice: inv }: { invoice: PlatformInvoice }) {
    const { t } = useTranslation();
    const label = t(`billing.invoiceStatus.${inv.status}`);
    return inv.status === 'paid' ? <span className="igr:text-support igr:text-muted-foreground">{label}</span> : <Badge variant={invoiceTone(inv.status)}>{label}</Badge>;
}

/** Lo que sigue con cada factura a la vista: un borrador se envía, una enviada se marca pagada y lo marcado se deshace. Lo demás, en «Más». */
function InvoiceButtons({ invoice: inv, onAsk, className }: { invoice: PlatformInvoice; onAsk: (pending: Pending) => void; className?: string }) {
    const { t } = useTranslation();
    const action = useInvoiceAction();
    const sent = useSentToast();
    const open = invoiceOpen(inv.status);
    const draft = inv.status === 'draft';
    const send = () =>
        action.mutate({ invoice: inv.id, action: 'send' }, { onSuccess: (r) => sent(r.sent_to), onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined) });
    const paid = () => onAsk({ invoice: inv, action: 'paid' });
    return (
        <div className={cn('igr:flex igr:items-center igr:gap-1.5', className)}>
            {draft ? (
                <Button size="sm" variant="soft" loading={action.isPending} aria-label={t('platform.invoices.sendFor', { number: inv.number })} onClick={send}>
                    {t('platform.invoices.send')}
                </Button>
            ) : open ? (
                <Button size="sm" variant="soft" aria-label={t('platform.invoices.markPaidFor', { number: inv.number })} onClick={paid}>
                    {t('platform.invoices.markPaid')}
                </Button>
            ) : null}
            {inv.can_undo ? (
                <Button size="sm" variant="ghost" aria-label={t('platform.invoices.undoFor', { number: inv.number })} onClick={() => onAsk({ invoice: inv, action: 'undo' })}>
                    <Undo2 aria-hidden />
                    {t('platform.invoices.undo')}
                </Button>
            ) : null}
            {open || inv.has_pdf ? (
                <MoreMenu size="sm" label={t('platform.invoices.moreFor', { number: inv.number })}>
                    {draft ? (
                        <DropdownMenuItem onSelect={paid}>
                            <CircleCheck />
                            {t('platform.invoices.markPaid')}
                        </DropdownMenuItem>
                    ) : open ? (
                        <DropdownMenuItem disabled={action.isPending} onSelect={send}>
                            <Send />
                            {t('platform.invoices.resend')}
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
                    {open ? (
                        <DropdownMenuItem onSelect={() => onAsk({ invoice: inv, action: 'void' })}>
                            <Ban />
                            {t('platform.invoices.void')}
                        </DropdownMenuItem>
                    ) : null}
                </MoreMenu>
            ) : null}
        </div>
    );
}

/** Lo que falta por decir del estado: cuándo vence o venció, y cómo y quién la cerró a mano. */
function InvoiceNote({ invoice: inv }: { invoice: PlatformInvoice }) {
    const { t } = useTranslation();
    const { locale } = useWorkspace().workspace;
    const parts =
        inv.status === 'overdue' || inv.status === 'sent'
            ? [inv.due_at ? t(inv.status === 'overdue' ? 'platform.invoices.dueWas' : 'platform.invoices.due', { date: formatDate(inv.due_at, locale) }) : null]
            : inv.status === 'paid'
              ? [formatDate(inv.paid_at, locale), inv.paid_method ? t(`platform.invoices.method.${inv.paid_method}`) : null, inv.settled_by]
              : [inv.settled_by];
    const text = parts.filter((p) => p !== null && p !== '').join(' · ');
    return text === '' ? null : <div className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground">{text}</div>;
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
            <dl className="igr:grid igr:grid-cols-[auto_1fr] igr:gap-x-4 igr:gap-y-1 igr:rounded-lg igr:bg-muted/60 igr:px-3.5 igr:py-3 igr:text-support">
                <dt className="igr:text-muted-foreground">{t('platform.accounts.account')}</dt>
                <dd className="igr:font-medium">{invoice.account ?? '—'}</dd>
                <dt className="igr:text-muted-foreground">{t('billing.invoices.period')}</dt>
                <dd>{formatPeriod(invoice.period, workspace.locale)}</dd>
                <dt className="igr:text-muted-foreground">{t('billing.invoices.total')}</dt>
                <dd className="igr:font-medium igr:tabular-nums">{formatMoney(invoice.total, invoice.currency, workspace.locale)}</dd>
            </dl>
            {action === 'paid' ? (
                <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                    <Field label={t('platform.invoices.paidOn')}>{(field) => <Input {...field} type="date" value={paidAt} max={today()} onChange={(e) => setPaidAt(e.target.value)} />}</Field>
                    <Field label={t('platform.invoices.paidWith')}>
                        {(field) => (
                            <Select {...field} value={method} onChange={(e) => setMethod(e.target.value as SettleMethod)}>
                                {SETTLE_METHODS.map((m) => (
                                    <option key={m} value={m}>
                                        {t(`platform.invoices.method.${m}`)}
                                    </option>
                                ))}
                            </Select>
                        )}
                    </Field>
                </div>
            ) : null}
            {action === 'paid' && invoice.source === 'subscription' ? <p className="igr:text-support igr:text-muted-foreground">{t('platform.invoices.autoNoUndo')}</p> : null}
        </ConfirmDialog>
    );
}
